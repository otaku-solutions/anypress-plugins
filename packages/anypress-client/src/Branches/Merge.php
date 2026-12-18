<?php

namespace AnyPressClient\Branches;

/**
 * Merges one branch of a store's Dolt database into another with the store's own rules, and reviews a merge first.
 *
 * Dolt merges three ways (the two branches and the last point they share). Every row is then held to what it means
 * (RowKinds): structure follows the branch the work comes from, content follows live, bookkeeping stays as it is on
 * each side, and editorial rows (pages, posts, products) are merged field by field (FieldMerge). That covers rows Dolt
 * settled by itself too: a test order made in a preview never reaches live, and live's cache never reaches a preview.
 * A field both sides changed differently on an editorial row is left for a person, as a decision with a stable key.
 * The same unique key made on both sides blocks the merge until one branch changes it.
 *
 * review() runs the merge for real inside a transaction and rolls it back, so nothing moves. apply() runs it again
 * with the answers, refuses when either branch moved since the review, and saves the result as one point.
 */
final class Merge
{
    public const CHOICES = ['ours', 'theirs', 'merged', 'delete'];

    /** Who History shows as having made a merge. */
    private const AUTHOR = 'AnyPress <publish@anypress.site>';

    /** @var callable(string): object */
    private $connect;

    /**
     * @param callable(string): object $connect Opens a wpdb-like connection on a branch (query, get_results, get_var, prepare, last_error).
     */
    public function __construct(callable $connect, private string $prefix = 'wp_', private string $live = 'main')
    {
        $this->connect = $connect;
    }

    /**
     * What merging $from into $into would do. Saves unsaved changes on both branches first, so the review starts from
     * fixed points; those points are in the result, and apply() is pinned to them.
     *
     * @return array<string, mixed>
     */
    public function review(string $into, string $from): array
    {
        return $this->run($into, $from, [], null, null);
    }

    /**
     * Merges $from into $into. $answers answer the review's decisions by key; $pinned is the review's ['into' => hash,
     * 'from' => hash]. Returns the plan with 'applied' => true and the new point's 'hash', or 'applied' => false with
     * 'refused' saying why (the plan is then a fresh review).
     *
     * @param array<string, string> $answers
     * @param array{into: string, from: string}|null $pinned
     * @return array<string, mixed>
     */
    public function apply(string $into, string $from, array $answers, ?array $pinned, string $message): array
    {
        return $this->run($into, $from, $answers, $pinned, $message);
    }

    /**
     * @param array<string, string> $answers
     * @param array{into: string, from: string}|null $pinned
     * @return array<string, mixed>
     */
    private function run(string $into, string $from, array $answers, ?array $pinned, ?string $message): array
    {
        foreach ([$into, $from] as $branch) {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}$/', $branch)) {
                throw new \InvalidArgumentException(sprintf('Not a branch name: %s', esc_html($branch)));
            }
        }
        $this->save_unsaved($from);
        $db = ($this->connect)($into);
        $this->must($db, $this->call($db, 'DOLT_COMMIT', ['-Am', 'Saved before merging ' . $from, '--skip-empty']));

        $plan = [
            'into' => $into,
            'from' => $from,
            'pinned' => ['into' => (string) $db->get_var($db->prepare('SELECT HASHOF(%s)', $into)), 'from' => (string) $db->get_var($db->prepare('SELECT HASHOF(%s)', $from))],
            'up_to_date' => false,
            'fast_forward' => false,
            'coming_in' => [],
            'resolved' => [],
            'decisions' => [],
            'applied' => false,
        ];
        $base = (string) $db->get_var($db->prepare('SELECT DOLT_MERGE_BASE(%s, %s)', $into, $from));
        if ($base === $plan['pinned']['from']) {
            $plan['up_to_date'] = true;
            // Someone else's merge brought it in: that isn't the merge this review's answers were for.
            if ($message !== null && $pinned !== null && $pinned !== $plan['pinned']) {
                $plan['refused'] = 'A branch changed since the review. Review again before applying.';
            }
            return $plan;
        }
        $plan['fast_forward'] = $base === $plan['pinned']['into'];
        $plan['held_back'] = [];
        $plan['blocked'] = [];

        $applying = $message !== null;
        if ($applying && $pinned !== null && $pinned !== $plan['pinned']) {
            $fresh = $this->run($into, $from, [], null, null);
            return ['refused' => 'A branch changed since the review. Review again before applying.'] + $fresh;
        }

        $db->query('SET @@autocommit = 0');
        $db->query('SET @@dolt_allow_commit_conflicts = 1');
        try {
            // --no-commit: a merge with nothing to settle would otherwise save itself, even inside a review's transaction.
            // The reviewed point, not the branch name: work saved on it since then waits for the next merge.
            $args = ['--no-ff', '--no-commit', $plan['pinned']['from']];
            $merge = $db->get_results($db->prepare('CALL DOLT_MERGE(' . implode(', ', array_fill(0, count($args), '%s')) . ')', ...$args), ARRAY_A);
            if (!is_array($merge) || !isset($merge[0])) {
                throw new \RuntimeException('Dolt could not start the merge: ' . (string) ($db->last_error ?? ''));
            }
            $tables = $db->get_results('SELECT `table` AS t FROM dolt_conflicts', ARRAY_A) ?: [];
            foreach ($tables as $table) {
                $this->settle($db, (string) $table['t'], $into, $from, $answers, $plan);
            }
            $this->hold_back($db, $into, $plan);
            $violations = $db->get_results('SELECT `table` AS t, num_violations AS n FROM dolt_constraint_violations', ARRAY_A) ?: [];
            foreach ($violations as $violation) {
                $this->violations($db, (string) $violation['t'], $plan);
            }
            $plan['coming_in'] = $this->coming_in($db);
            $open = array_filter($plan['decisions'], fn ($decision) => !isset($answers[$decision['key']]));
            $refused = null;
            if ($applying && $plan['blocked']) {
                $refused = sprintf('Both branches made a row with the same %s in %s. Change it on one branch, then review again.', (string) $plan['blocked'][0]['key_name'], (string) $plan['blocked'][0]['table']);
            } elseif ($applying && $open) {
                $refused = sprintf('Needs a decision: %s', (string) array_values($open)[0]['key']);
            } elseif ($applying && (string) ($this->connect)($into)->get_var($db->prepare('SELECT HASHOF(%s)', $into)) !== $plan['pinned']['into']) {
                $refused = 'A branch changed since the review. Review again before applying.';
            }
            if (!$applying || $refused !== null) {
                $db->query('ROLLBACK');
                if ($refused !== null) {
                    $plan['refused'] = $refused;
                }
                return $plan;
            }
            $hash = $this->call($db, 'DOLT_COMMIT', ['-Am', $message, '--author', self::AUTHOR]) === false ? null : (string) $db->get_var("SELECT HASHOF('HEAD')");
            $db->query('COMMIT');
            $plan['applied'] = $hash !== null;
            $plan['hash'] = $hash;
            if ($hash === null) {
                $plan['refused'] = (string) ($db->last_error ?? 'The merge could not be saved.');
            }
            return $plan;
        } catch (\Throwable $e) {
            $db->query('ROLLBACK');
            throw $e;
        } finally {
            $db->query('SET @@autocommit = 1');
        }
    }

    /**
     * Settles every conflict in one table, or records a decision.
     *
     * @param array<string, string> $answers
     * @param array<string, mixed> $plan
     */
    private function settle(object $db, string $table, string $into, string $from, array $answers, array &$plan): void
    {
        $name = RowKinds::unprefixed($table, $this->prefix);
        $key = $this->primary_key($db, $table);
        $from_live = $from === $this->live;
        $find = $this->finder($db);
        foreach ($db->get_results('SELECT * FROM `dolt_conflicts_' . self::ident($table) . '`', ARRAY_A) ?: [] as $conflict) {
            [$base, $ours, $theirs] = self::sides($conflict);
            $kind = RowKinds::of($name, $theirs ?? $ours ?? $base ?? [], $find);
            $pk = self::pick($ours ?? $theirs ?? $base ?? [], $key);
            $id = substr(sha1($table . '|' . json_encode($pk)), 0, 16);
            $merged = null;
            // Content and bookkeeping are never mixed field by field: live's order or cache row is kept whole.
            $field = $ours !== null && $theirs !== null && in_array($kind, [RowKinds::STRUCTURE, RowKinds::EDITORIAL], true) ? FieldMerge::row($base, $ours, $theirs) : null;
            $why = '';
            $winner = match ($kind) {
                RowKinds::CONTENT => $from_live ? 'theirs' : 'ours',
                RowKinds::STRUCTURE => $from_live ? 'ours' : 'theirs',
                default => null,
            };
            if ($kind === RowKinds::BOOKKEEPING) {
                $result = $ours;
                $why = 'Bookkeeping: each side keeps its own.';
            } elseif ($field !== null && $field['clashes'] === []) {
                $result = $field['row'];
                $why = 'Changed on both sides in different places: both kept.';
            } elseif ($winner !== null) {
                // A true clash, or deleted on one side: content follows live, structure follows the work coming in.
                $side = $winner === 'ours' ? $ours : $theirs;
                $result = $side;
                if ($field !== null && $side !== null) {
                    $result = $field['row'];
                    foreach ($field['clashes'] as $column) {
                        $result[$column] = $side[$column];
                    }
                }
                $why = $kind === RowKinds::CONTENT ? 'Content follows live.' : 'Settings and structure follow the work being merged in.';
            } else {
                if ($field !== null) {
                    // The suggested version: everything merged, live winning the clashing fields.
                    $merged = $field['row'];
                    foreach ($field['clashes'] as $column) {
                        $merged[$column] = ($from_live ? $theirs : $ours)[$column];
                    }
                }
                $plan['decisions'][] = [
                    'key' => $table . ':' . $id,
                    'table' => $name,
                    'row' => $pk,
                    'reason' => $ours === null || $theirs === null ? 'Deleted on one side and edited on the other.' : 'Both sides changed the same field.',
                    'clashes' => $field['clashes'] ?? [],
                    'ours' => $ours,
                    'theirs' => $theirs,
                    'merged' => $merged,
                ];
                $answer = $answers[$table . ':' . $id] ?? null;
                if ($answer === null) {
                    continue;
                }
                $result = match ($answer) {
                    'theirs' => $theirs,
                    'merged' => $merged ?? $ours,
                    'delete' => null,
                    default => $ours,
                };
                $why = 'Decided by a person.';
            }
            $this->write($db, $table, $key, $pk, $ours, $result);
            $this->must($db, $db->query($db->prepare('DELETE FROM `dolt_conflicts_' . self::ident($table) . '` WHERE dolt_conflict_id = %s', (string) $conflict['dolt_conflict_id'])));
            $plan['resolved'][] = ['table' => $name, 'row' => $pk, 'kind' => $kind, 'why' => $why];
        }
    }

    /**
     * The same unique key made on both sides (two settings with one name, two users with one email). There is no
     * right row to pick, so the merge is blocked until one branch changes it. A clash a held-back row took away (both
     * sides added a user, and users follow live) no longer counts. Dolt's list is then cleared, so a merge that goes
     * through saves none of it. (Checked by hand rather than with DOLT_VERIFY_CONSTRAINTS, which inside a rolled-back
     * merge leaves the other branch unable to write on Dolt 2.8.4.)
     *
     * @param array<string, mixed> $plan
     */
    private function violations(object $db, string $table, array &$plan): void
    {
        $name = RowKinds::unprefixed($table, $this->prefix);
        $key = $this->primary_key($db, $table);
        $t = '`' . self::ident($table) . '`';
        $still = [];
        foreach ($db->get_results('SELECT * FROM `dolt_constraint_violations_' . self::ident($table) . '`', ARRAY_A) ?: [] as $row) {
            $info = json_decode((string) ($row['violation_info'] ?? ''), true);
            $type = (string) ($row['violation_type'] ?? '');
            unset($row['from_root_ish'], $row['violation_type'], $row['violation_info']);
            [$where, $params] = self::where_any($key, [self::pick($row, $key)]);
            $now = $db->get_results($db->prepare("SELECT * FROM $t WHERE $where", ...$params), ARRAY_A);
            if (!is_array($now) || !isset($now[0]) || array_map('strval', array_filter($now[0], fn ($v) => $v !== null)) !== array_map('strval', array_filter($row, fn ($v) => $v !== null))) {
                continue;
            }
            $key_name = is_array($info) ? (string) ($info['Name'] ?? 'key') : 'key';
            $columns = is_array($info) ? array_values(array_map('strval', (array) ($info['Columns'] ?? []))) : [];
            if ($type === 'unique index' && $columns !== [] && !$this->shared($db, $t, $columns, $row)) {
                continue;
            }
            $still[] = ['table' => $name, 'key_name' => $key_name, 'row' => $row];
        }
        array_push($plan['blocked'], ...$still);
        $this->must($db, $db->query('DELETE FROM `dolt_constraint_violations_' . self::ident($table) . '`'));
    }

    /**
     * Whether another row still has this row's values in a unique key. The database compares them, so its collation
     * counts: "Name" and "name" clash on a case-insensitive key. A NULL in the key never clashes.
     *
     * @param list<string> $columns
     * @param array<string, mixed> $row
     */
    private function shared(object $db, string $t, array $columns, array $row): bool
    {
        $params = [];
        foreach ($columns as $c) {
            if (!isset($row[$c])) {
                return false;
            }
            $params[] = (string) $row[$c];
        }
        $where = implode(' AND ', array_map(fn ($c) => '`' . self::ident($c) . '` = %s', $columns));
        return (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM $t WHERE $where", ...$params)) > 1;
    }

    /**
     * Holds every row to its kind after Dolt's merge, including rows only one side changed, which Dolt took without a
     * conflict: bookkeeping goes back to how this branch had it, and so does content when merging into live.
     *
     * @param array<string, mixed> $plan
     */
    private function hold_back(object $db, string $into, array &$plan): void
    {
        $to_live = $into === $this->live;
        $per_row = function_exists('has_filter') && has_filter('anypress_branches_row_kind');
        $find = $this->finder($db, true);
        foreach ($db->get_results("SELECT table_name AS t FROM DOLT_DIFF_STAT('HEAD', 'WORKING')", ARRAY_A) ?: [] as $stat) {
            $table = (string) $stat['t'];
            $name = RowKinds::unprefixed($table, $this->prefix);
            $rule = $per_row ? null : RowKinds::table_kind($name);
            if ($rule !== null && $rule !== RowKinds::BOOKKEEPING && !($rule === RowKinds::CONTENT && $to_live)) {
                continue;
            }
            $key = $this->primary_key($db, $table);
            $columns = array_column($db->get_results('SHOW COLUMNS FROM `' . self::ident($table) . '`', ARRAY_A) ?: [], 'Field');
            $diff = $db->get_results($db->prepare('SELECT * FROM DOLT_DIFF(%s, %s, %s)', 'HEAD', 'WORKING', $table), ARRAY_A) ?: [];
            $drop = [];
            $restore = [];
            $counts = [];
            foreach ($diff as $change) {
                $was = self::side($change, 'from_', $columns);
                $now = self::side($change, 'to_', $columns);
                $kind = $rule ?? RowKinds::of($name, $now ?? $was ?? [], $find);
                if ($kind !== RowKinds::BOOKKEEPING && !($kind === RowKinds::CONTENT && $to_live)) {
                    continue;
                }
                if ($now !== null) {
                    $drop[] = self::pick($now, $key);
                }
                if ($was !== null) {
                    $restore[] = self::pick($was, $key);
                }
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }
            $t = '`' . self::ident($table) . '`';
            $list = implode(', ', array_map(fn ($c) => '`' . self::ident((string) $c) . '`', $columns));
            foreach (array_chunk($drop, 200) as $chunk) {
                [$where, $params] = self::where_any($key, $chunk);
                $this->must($db, $db->query($db->prepare("DELETE FROM $t WHERE $where", ...$params)));
            }
            foreach (array_chunk($restore, 200) as $chunk) {
                [$where, $params] = self::where_any($key, $chunk);
                $this->must($db, $db->query($db->prepare("INSERT INTO $t ($list) SELECT $list FROM $t AS OF 'HEAD' WHERE $where", ...$params)));
            }
            foreach ($counts as $kind => $rows) {
                $plan['held_back'][] = ['table' => $name, 'kind' => $kind, 'rows' => $rows, 'why' => $kind === RowKinds::BOOKKEEPING ? 'Bookkeeping: each side keeps its own.' : 'Content follows live.'];
            }
        }
    }

    /**
     * What the merge brings in, as it will be saved: rows each table gains, loses or changes.
     *
     * @return array<int, array{table: string, added: int, deleted: int, changed: int}>
     */
    private function coming_in(object $db): array
    {
        $rows = $db->get_results("SELECT table_name AS t, rows_added AS a, rows_deleted AS d, rows_modified AS m FROM DOLT_DIFF_STAT('HEAD', 'WORKING')", ARRAY_A) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['table' => RowKinds::unprefixed((string) $row['t'], $this->prefix), 'added' => (int) $row['a'], 'deleted' => (int) $row['d'], 'changed' => (int) $row['m']];
        }
        return $out;
    }

    private function save_unsaved(string $branch): void
    {
        $db = ($this->connect)($branch);
        $this->must($db, $this->call($db, 'DOLT_COMMIT', ['-Am', 'Saved before merging into another branch', '--skip-empty']));
    }

    /**
     * One side of a DOLT_DIFF row, or null when that side has no row.
     *
     * @param array<string, mixed> $change
     * @param string[] $columns
     * @return ?array<string, mixed>
     */
    private static function side(array $change, string $prefix, array $columns): ?array
    {
        if (($change['diff_type'] ?? '') === ($prefix === 'from_' ? 'added' : 'removed')) {
            return null;
        }
        $row = [];
        foreach ($columns as $column) {
            $row[$column] = $change[$prefix . $column] ?? null;
        }
        return $row;
    }

    /**
     * A WHERE matching any of the given primary keys, with its parameters.
     *
     * @param string[] $key
     * @param array<int, array<string, mixed>> $pks
     * @return array{0: string, 1: array<int, mixed>}
     */
    private static function where_any(array $key, array $pks): array
    {
        $one = '(' . implode(' AND ', array_map(fn ($c) => '`' . self::ident($c) . '` = %s', $key)) . ')';
        $params = [];
        foreach ($pks as $pk) {
            foreach ($key as $column) {
                $params[] = $pk[$column];
            }
        }
        return [implode(' OR ', array_fill(0, count($pks), $one)), $params];
    }

    /**
     * Stops the merge when a write failed, so nothing is marked settled that wasn't written.
     *
     * @param mixed $result
     */
    private function must(object $db, $result): void
    {
        if ($result === false) {
            throw new \RuntimeException('The merge could not write to the database: ' . esc_html((string) ($db->last_error ?? '')));
        }
    }

    /**
     * Puts the settled row in the working table: updates it, adds it back, or deletes it.
     *
     * @param string[] $key
     * @param array<string, mixed> $pk
     * @param ?array<string, mixed> $ours
     * @param ?array<string, mixed> $result
     */
    private function write(object $db, string $table, array $key, array $pk, ?array $ours, ?array $result): void
    {
        $t = '`' . self::ident($table) . '`';
        $where = implode(' AND ', array_map(fn ($c) => '`' . self::ident($c) . '` = %s', $key));
        if ($result === null) {
            $this->must($db, $db->query($db->prepare("DELETE FROM $t WHERE $where", ...array_values($pk))));
            return;
        }
        if ($ours === $result) {
            return;
        }
        $columns = array_keys($result);
        $list = implode(', ', array_map(fn ($c) => '`' . self::ident((string) $c) . '`', $columns));
        $values = implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : '%s', $result));
        $params = array_values(array_filter($result, fn ($v) => $v !== null));
        $this->must($db, $db->query($db->prepare("REPLACE INTO $t ($list) VALUES ($values)", ...$params)));
    }

    /**
     * The base, ours and theirs rows of one conflict, each null when that side has no row.
     *
     * @param array<string, mixed> $conflict
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>, 2: ?array<string, mixed>}
     */
    public static function sides(array $conflict): array
    {
        $sides = ['base' => [], 'our' => [], 'their' => []];
        foreach ($conflict as $column => $value) {
            foreach (array_keys($sides) as $side) {
                if (str_starts_with((string) $column, $side . '_') && !in_array($column, ['our_diff_type', 'their_diff_type'], true)) {
                    $sides[$side][substr((string) $column, strlen($side) + 1)] = $value;
                }
            }
        }
        $present = fn (array $row) => array_filter($row, fn ($v) => $v !== null) !== [] ? $row : null;
        $ours = ($conflict['our_diff_type'] ?? '') === 'removed' ? null : $present($sides['our']);
        $theirs = ($conflict['their_diff_type'] ?? '') === 'removed' ? null : $present($sides['their']);
        return [$present($sides['base']), $ours, $theirs];
    }

    /** @return string[] */
    private function primary_key(object $db, string $table): array
    {
        $create = $db->get_results('SHOW CREATE TABLE `' . self::ident($table) . '`', ARRAY_N);
        $sql = is_array($create) && isset($create[0][1]) ? (string) $create[0][1] : '';
        if (!preg_match('/PRIMARY KEY \(([^)]+)\)/i', $sql, $m)) {
            throw new \RuntimeException(sprintf('Table %s has no primary key.', esc_html($table)));
        }
        return array_map(fn ($c) => trim($c, " `"), explode(',', $m[1]));
    }

    /** @return callable(string, array<string, mixed>): ?array<string, mixed> */
    private function finder(object $db, bool $or_head = false): callable
    {
        return function (string $table, array $where) use ($db, $or_head): ?array {
            $cond = implode(' AND ', array_map(fn ($c) => '`' . self::ident((string) $c) . '` = %s', array_keys($where)));
            // With $or_head, a row the merge removed is looked up as this branch had it.
            foreach ($or_head ? ['', " AS OF 'HEAD'"] : [''] as $as_of) {
                $row = $db->get_results($db->prepare('SELECT * FROM `' . self::ident($this->prefix . $table) . "`$as_of WHERE $cond LIMIT 1", ...array_values($where)), ARRAY_A);
                if (is_array($row) && isset($row[0])) {
                    return $row[0];
                }
            }
            return null;
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $key
     * @return array<string, mixed>
     */
    private static function pick(array $row, array $key): array
    {
        return array_intersect_key($row, array_flip($key));
    }

    private static function ident(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_$-]+$/', $name)) {
            throw new \InvalidArgumentException(sprintf('Not a table or column name: %s', esc_html($name)));
        }
        return $name;
    }

    /**
     * @param string[] $args
     * @return mixed False when it failed.
     */
    private function call(object $db, string $procedure, array $args)
    {
        $placeholders = implode(', ', array_fill(0, count($args), '%s'));
        return $db->query($db->prepare("CALL $procedure($placeholders)", ...$args));
    }
}
