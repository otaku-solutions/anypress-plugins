<?php

namespace AnyPressClient\Branches;

/**
 * Three-way merge inside one row, for a row both sides changed.
 *
 * - A column only one side changed takes that side's value.
 * - Modified dates take the newest, counters the larger.
 * - Serialized PHP and JSON values are merged key by key, all the way down, so a setting where live changed one key and
 *   a preview changed another keeps both. Lists whose items all carry an id (page builder elements, FluentCRM funnel
 *   steps, form fields) are merged item by item by that id, so an item moved on one side and edited on the other keeps
 *   both changes; other lists are merged by position.
 * - What is left is a clash: both sides changed the same column (or the same key inside it) to different values.
 *   The caller decides a clash by the row's kind (RowKinds).
 */
final class FieldMerge
{
    /** Columns that take the newest value when both sides changed them. */
    public const NEWEST = ['post_modified', 'post_modified_gmt', 'updated_at', 'modified_at', 'last_activity', 'date_modified', 'date_modified_gmt'];

    /** Columns that take the larger value when both sides changed them. */
    public const LARGER = ['comment_count', 'count', 'views', 'total_views', 'view_count', 'sales_count', 'total_sales', 'reactions_count', 'comments_count', 'menu_order_count'];

    /** Keys an item of a list can be matched by. */
    public const ITEM_IDS = ['id', 'uuid', 'clientId', 'key', 'uniqElKey', '_id'];

    /**
     * @param ?array<string, mixed> $base The row at the last point both sides share; null when both sides added it.
     * @param array<string, mixed> $ours The row on the branch receiving the merge.
     * @param array<string, mixed> $theirs The row on the branch being merged in.
     * @return array{row: array<string, mixed>, clashes: string[]} The merged row; clashing columns keep our value.
     */
    public static function row(?array $base, array $ours, array $theirs): array
    {
        $row = $ours;
        $clashes = [];
        foreach (array_unique([...array_keys($ours), ...array_keys($theirs)]) as $column) {
            $o = $ours[$column] ?? null;
            $t = $theirs[$column] ?? null;
            $b = $base === null ? null : ($base[$column] ?? null);
            if (self::same($o, $t)) {
                continue;
            }
            if ($base !== null && self::same($o, $b)) {
                $row[$column] = $t;
                continue;
            }
            if ($base !== null && self::same($t, $b)) {
                continue;
            }
            $merged = self::column((string) $column, $b, $o, $t);
            if ($merged === null) {
                $clashes[] = (string) $column;
                continue;
            }
            $row[$column] = $merged;
        }
        return ['row' => $row, 'clashes' => $clashes];
    }

    /**
     * Both sides changed one column differently: newest date, larger counter, or key by key. Null when it is a clash.
     *
     * @param mixed $base
     * @param mixed $ours
     * @param mixed $theirs
     * @return mixed
     */
    public static function column(string $column, $base, $ours, $theirs)
    {
        if (in_array($column, self::NEWEST, true) && is_string($ours) && is_string($theirs)) {
            return strcmp($ours, $theirs) >= 0 ? $ours : $theirs;
        }
        if (in_array($column, self::LARGER, true) && is_numeric($ours) && is_numeric($theirs)) {
            return $ours + 0 >= $theirs + 0 ? $ours : $theirs;
        }
        if (is_string($ours) && is_string($theirs) && ($base === null || is_string($base))) {
            return self::value($base, $ours, $theirs);
        }
        return null;
    }

    /**
     * Merge one serialized PHP or JSON value key by key. Null when it isn't one, or when the same key clashes.
     */
    public static function value(?string $base, string $ours, string $theirs): ?string
    {
        if (self::serialized($ours) && self::serialized($theirs) && ($base === null || self::serialized($base))) {
            $o = self::unserialize($ours);
            $t = self::unserialize($theirs);
            $b = $base === null ? null : self::unserialize($base);
            if ($o === null || $t === null || ($base !== null && $b === null)) {
                return null;
            }
            $merged = self::merge3($b === null ? null : $b['value'], $o['value'], $t['value'], $b !== null);
            return $merged['ok'] ? serialize($merged['value']) : null;
        }
        $o = self::json($ours);
        $t = self::json($theirs);
        if ($o === null || $t === null) {
            return null;
        }
        $b = $base === null ? null : self::json($base);
        if ($base !== null && $b === null) {
            return null;
        }
        $merged = self::merge3($b, $o, $t, $b !== null);
        return $merged['ok'] ? (string) json_encode($merged['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    }

    /**
     * Three-way merge of two decoded values. Inside a decoded value types count: "1" and 1 are different values.
     *
     * @param mixed $base
     * @param mixed $ours
     * @param mixed $theirs
     * @param bool $has_base False when there is no base value (both sides added it), which isn't the same as a null one.
     * @return array{ok: bool, value: mixed}
     */
    public static function merge3($base, $ours, $theirs, bool $has_base = true): array
    {
        if ($ours === $theirs) {
            return ['ok' => true, 'value' => $ours];
        }
        if (!is_array($ours) || !is_array($theirs) || ($has_base && !is_array($base))) {
            if ($has_base && $ours === $base) {
                return ['ok' => true, 'value' => $theirs];
            }
            if ($has_base && $theirs === $base) {
                return ['ok' => true, 'value' => $ours];
            }
            return ['ok' => false, 'value' => null];
        }
        $base = $has_base ? $base : [];
        $id = self::item_id($base, $ours, $theirs);
        if ($id !== null) {
            return self::merge_items($id, $base, $ours, $theirs);
        }
        $out = [];
        foreach (array_unique([...array_keys($ours), ...array_keys($theirs), ...array_keys($base)], SORT_REGULAR) as $key) {
            $in_b = array_key_exists($key, $base);
            $in_o = array_key_exists($key, $ours);
            $in_t = array_key_exists($key, $theirs);
            if ($in_o && $in_t) {
                $merged = self::merge3($in_b ? $base[$key] : null, $ours[$key], $theirs[$key], $in_b);
                if (!$merged['ok']) {
                    return $merged;
                }
                $out[$key] = $merged['value'];
            } elseif ($in_o) {
                // Theirs removed it (or never had it): keep ours only if they never had it; a removal of a key we changed clashes.
                if (!$in_b) {
                    $out[$key] = $ours[$key];
                } elseif ($ours[$key] !== $base[$key]) {
                    return ['ok' => false, 'value' => null];
                }
            } elseif ($in_t) {
                if (!$in_b) {
                    $out[$key] = $theirs[$key];
                } elseif ($theirs[$key] !== $base[$key]) {
                    return ['ok' => false, 'value' => null];
                }
            }
        }
        return ['ok' => true, 'value' => array_is_list($base) && array_is_list($ours) && array_is_list($theirs) ? array_values($out) : $out];
    }

    /**
     * Lists of items that carry an id: merged item by item. The order is the side that reordered the items (ours when
     * neither did); both reordering differently is a clash. Items only the other side added go after the item they
     * follow on that side.
     *
     * @param array<int, array<string, mixed>> $base
     * @param array<int, array<string, mixed>> $ours
     * @param array<int, array<string, mixed>> $theirs
     * @return array{ok: bool, value: mixed}
     */
    private static function merge_items(string $id, array $base, array $ours, array $theirs): array
    {
        $by = fn (array $list) => array_column($list, null, $id);
        [$b, $o, $t] = [$by($base), $by($ours), $by($theirs)];
        $shared = array_keys(array_intersect_key($b, $o, $t));
        $order = fn (array $list) => array_values(array_intersect(array_keys($list), $shared));
        $their_order = $order($t) !== $order($b);
        if ($their_order && $order($o) !== $order($b) && $order($o) !== $order($t)) {
            return ['ok' => false, 'value' => null];
        }
        [$first, $second] = $their_order ? [$t, $o] : [$o, $t];
        $merged = [];
        foreach ($first as $key => $item) {
            if (isset($second[$key])) {
                $one = self::merge3($b[$key] ?? null, $o[$key], $t[$key], isset($b[$key]));
                if (!$one['ok']) {
                    return $one;
                }
                $merged[$key] = $one['value'];
            } elseif (!isset($b[$key])) {
                $merged[$key] = $item;
            } elseif ($item !== $b[$key]) {
                // Changed on one side, removed on the other.
                return ['ok' => false, 'value' => null];
            }
        }
        // Items only the other side added, after the item they follow on that side.
        $previous = null;
        foreach ($second as $key => $item) {
            if (!isset($first[$key]) && !isset($b[$key])) {
                $merged = self::insert_after($merged, $previous, $key, $item);
            } elseif (!isset($first[$key]) && isset($b[$key]) && $item !== $b[$key]) {
                return ['ok' => false, 'value' => null];
            }
            if (isset($merged[$key])) {
                $previous = $key;
            }
        }
        return ['ok' => true, 'value' => array_values($merged)];
    }

    /**
     * @param array<array-key, mixed> $list
     * @param array-key|null $after
     * @param array-key $key
     * @param mixed $item
     * @return array<array-key, mixed>
     */
    private static function insert_after(array $list, $after, $key, $item): array
    {
        $out = $after === null ? [$key => $item] : [];
        foreach ($list as $k => $v) {
            $out[$k] = $v;
            if ($after !== null && $k === $after) {
                $out[$key] = $item;
            }
        }
        return $out;
    }

    /**
     * The id key every item of all three lists carries, if any.
     *
     * @param array<array-key, mixed> ...$lists
     */
    private static function item_id(array ...$lists): ?string
    {
        foreach ($lists as $list) {
            if (!array_is_list($list)) {
                return null;
            }
        }
        $items = array_merge(...$lists);
        if ($items === []) {
            return null;
        }
        foreach (self::ITEM_IDS as $id) {
            $ok = true;
            foreach ($lists as $list) {
                $ids = [];
                foreach ($list as $item) {
                    if (!is_array($item) || !isset($item[$id]) || !is_scalar($item[$id])) {
                        $ok = false;
                        break 2;
                    }
                    $ids[] = $item[$id];
                }
                if (count($ids) !== count(array_unique($ids))) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $id;
            }
        }
        return null;
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private static function same($a, $b): bool
    {
        if (is_scalar($a) && is_scalar($b)) {
            return (string) $a === (string) $b;
        }
        return $a === $b;
    }

    private static function serialized(string $value): bool
    {
        return function_exists('is_serialized') ? is_serialized($value) : (bool) preg_match('/^(?:[aOsibd]:|N;)/', $value);
    }

    /** @return ?array{value: mixed} Null when it can't be read; objects are never built from it. */
    private static function unserialize(string $value): ?array
    {
        $decoded = @unserialize($value, ['allowed_classes' => false]);
        if ($decoded === false && $value !== serialize(false)) {
            return null;
        }
        // Only values that write back exactly as they were read: no objects, nothing lost.
        if (self::has_object($decoded) || serialize($decoded) !== $value) {
            return null;
        }
        return ['value' => $decoded];
    }

    /** @param mixed $value */
    private static function has_object($value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::has_object($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return ?array<array-key, mixed> Only JSON objects and arrays; a JSON number or string is not merged. */
    private static function json(string $value): ?array
    {
        $value = trim($value);
        if ($value === '' || ($value[0] !== '{' && $value[0] !== '[')) {
            return null;
        }
        $decoded = json_decode($value, true, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }
        // A number PHP can't hold exactly would be written back changed: leave those alone.
        if ($decoded !== json_decode($value, true) || self::has_inexact_decimal($value)) {
            return null;
        }
        // Only values that write back the same as they were read: an empty {} would come back as [], so leave those alone.
        $again = json_decode((string) json_encode($decoded), false);
        return $again == json_decode($value, false) ? $decoded : null;
    }

    /**
     * Whether a decimal or exponent number in the JSON has more significant digits than a PHP float keeps (15), or
     * is too large or too small for one: reading it rounds it, so writing it back would change it. Text inside
     * strings is skipped.
     */
    private static function has_inexact_decimal(string $json): bool
    {
        preg_match_all('/"(?:\\\\.|[^"\\\\])*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/', $json, $tokens);
        foreach ($tokens[0] as $token) {
            if ($token[0] === '"' || strpbrk($token, '.eE') === false) {
                continue;
            }
            $number = (float) $token;
            $mantissa = preg_split('/[eE]/', ltrim($token, '-'))[0];
            $digits = trim(str_replace('.', '', $mantissa), '0');
            // Too large, too small to keep its digits (underflow to zero or a subnormal), or too many digits.
            if (!is_finite($number) || ($digits !== '' && abs($number) < PHP_FLOAT_MIN) || strlen($digits) > 15) {
                return true;
            }
        }
        return false;
    }
}
