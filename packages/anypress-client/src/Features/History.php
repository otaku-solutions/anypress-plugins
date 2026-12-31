<?php

namespace AnyPressClient\Features;

/**
 * History and Undo, on stores whose database is Dolt (the store's compose sets ANYPRESS_HISTORY when it turns History on).
 *
 * - Every edit made in wp-admin, the editor or the Customizer saves a point at the end of its request, named after
 *   what changed and who changed it. A save point holds only the content and settings tables (pages, posts, menus,
 *   terms, comments, options), so undoing one never touches orders, bookings, contacts or form entries written
 *   in between: those are saved every hour on their own.
 * - Tools > History lists the save points; Undo puts back what one change did, as a new save point, so an undo can be
 *   undone too. When a later change touched the same things, or the change edited a FluentCart product (its prices
 *   and stock live in FluentCart's own tables, outside the save points), the undo is refused and nothing changes.
 * - Every night Dolt's clean-up keeps the history small.
 * - Dolt doesn't support MariaDB's non-strict inserts yet (dolthub/dolt#2172): every NOT NULL column without a default
 *   gets the value MariaDB would fill in, after each template move, plugin update and plugin activation.
 */
class History
{
    public const CONSTANT = 'ANYPRESS_HISTORY';
    public const PAGE = 'anypress-history';
    public const UNDO = 'anypress_history_undo';
    public const HOURLY = 'anypress_history_hourly';
    public const NIGHTLY = 'anypress_history_nightly';
    public const DEFAULTS_DONE = 'anypress_history_defaults';
    /** The save point made of unsaved changes just before an undo; not offered for undo, like the hourly save. */
    public const BEFORE_UNDO = 'Saved before an undo';
    /** Tables a save point holds, without the table prefix. */
    public const CONTENT_TABLES = ['posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'options', 'comments', 'commentmeta'];
    /** FluentCart's product post type: an undo never touches products (see edited_a_product()). */
    public const PRODUCT_POST_TYPE = 'fluent-products';
    /** How many save points Tools > History lists. */
    public const LISTED = 100;

    /** @var string[] What this request changed, in plain words; saved as one point at its end. */
    private array $changes = [];
    private bool $defaults_due = false;

    /** @param \wpdb|object $db */
    public function __construct(private ?object $db = null)
    {
        if (!self::is_on()) {
            return;
        }
        add_action('save_post', [$this, 'post_saved'], 10, 2);
        add_action('before_delete_post', [$this, 'post_deleted'], 10, 2);
        add_action('wp_trash_post', [$this, 'post_trashed']);
        add_action('wp_update_nav_menu', [$this, 'menu_saved']);
        add_action('saved_term', [$this, 'term_saved'], 10, 4);
        add_action('pre_delete_term', [$this, 'term_deleting'], 10, 2);
        add_action('edit_comment', [$this, 'comment_changed']);
        add_action('wp_set_comment_status', [$this, 'comment_changed']);
        add_action('customize_save_after', fn () => $this->note(__('Saved changes in the Customizer', 'anypress-client')));
        add_action('switch_theme', fn ($name) => $this->note(sprintf(/* translators: %s: theme name */ __('Switched the theme to %s', 'anypress-client'), $name)));
        add_action('activated_plugin', [$this, 'plugin_switched']);
        add_action('deactivated_plugin', [$this, 'plugin_switched']);
        add_action('upgrader_process_complete', [$this, 'updated']);
        add_action('updated_option', [$this, 'option_saved']);
        add_action('shutdown', [$this, 'save_point']);
        add_action(self::HOURLY, [$this, 'hourly']);
        add_action(self::NIGHTLY, [$this, 'nightly']);
        add_action('init', [$this, 'schedule']);
        add_action('admin_menu', [$this, 'add_page']);
        add_action('admin_post_' . self::UNDO, [$this, 'undo_request']);
    }

    /** On when the store's compose sets ANYPRESS_HISTORY (a store whose database is Dolt), or the constant of that name. */
    public static function is_on(): bool
    {
        return getenv(self::CONSTANT) === 'true' || in_array(PluginBootstrap::constant(self::CONSTANT), [true, 'true', '1', 1], true);
    }

    /** @return \wpdb|object */
    private function db(): object
    {
        return $this->db ?? $GLOBALS['wpdb'];
    }

    public function note(string $change): void
    {
        if (!in_array($change, $this->changes, true)) {
            $this->changes[] = $change;
        }
    }

    /** @return string[] */
    public function changes(): array
    {
        return $this->changes;
    }

    public function post_saved(int $id, $post): void
    {
        if (wp_is_post_revision($id) || wp_is_post_autosave($id) || !is_object($post) || in_array($post->post_status, ['auto-draft', 'inherit', 'trash'], true)) {
            return;
        }
        if (in_array($post->post_type, ['nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request'], true) || str_starts_with($post->post_type, 'shop_order')) {
            return;
        }
        $this->note(sprintf(/* translators: 1: kind of item, such as page, 2: its title */ __('Edited the %1$s “%2$s”', 'anypress-client'), self::kind($post->post_type), self::title($post)));
    }

    public function post_trashed(int $id): void
    {
        $post = get_post($id);
        if ($post) {
            $this->note(sprintf(/* translators: 1: kind of item, such as page, 2: its title */ __('Moved the %1$s “%2$s” to the Trash', 'anypress-client'), self::kind($post->post_type), self::title($post)));
        }
    }

    public function post_deleted(int $id, $post = null): void
    {
        $post = is_object($post) ? $post : get_post($id);
        if ($post && !in_array($post->post_type, ['revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache'], true)) {
            $this->note(sprintf(/* translators: 1: kind of item, such as page, 2: its title */ __('Deleted the %1$s “%2$s”', 'anypress-client'), self::kind($post->post_type), self::title($post)));
        }
    }

    public function menu_saved(int $menu_id): void
    {
        $menu = wp_get_nav_menu_object($menu_id);
        $this->note(sprintf(/* translators: %s: menu name */ __('Edited the menu “%s”', 'anypress-client'), $menu ? $menu->name : (string) $menu_id));
    }

    public function term_saved(int $term_id, int $tt_id, string $taxonomy, bool $update = true): void
    {
        if ($taxonomy === 'nav_menu') {
            return;
        }
        $term = get_term($term_id, $taxonomy);
        $name = $term && !is_wp_error($term) ? $term->name : (string) $term_id;
        $this->note(sprintf(/* translators: %s: category or tag name */ __('Edited “%s” in categories and tags', 'anypress-client'), $name));
    }

    /** Before the term is gone, while its name can still be read. */
    public function term_deleting(int $term_id, string $taxonomy): void
    {
        if ($taxonomy === 'nav_menu') {
            return;
        }
        $term = get_term($term_id, $taxonomy);
        $name = $term && !is_wp_error($term) ? $term->name : (string) $term_id;
        $this->note(sprintf(/* translators: %s: category or tag name */ __('Deleted “%s” from categories and tags', 'anypress-client'), $name));
    }

    /** A comment edited, approved, held, marked as spam or trashed in wp-admin. */
    public function comment_changed(): void
    {
        $this->note(__('Edited or moderated comments', 'anypress-client'));
    }

    public function plugin_switched(string $plugin): void
    {
        $this->defaults_due = true;
        $name = dirname($plugin) === '.' ? basename($plugin, '.php') : dirname($plugin);
        $this->note(doing_action('activated_plugin')
            ? sprintf(/* translators: %s: plugin folder name */ __('Turned on the plugin %s', 'anypress-client'), $name)
            : sprintf(/* translators: %s: plugin folder name */ __('Turned off the plugin %s', 'anypress-client'), $name));
    }

    public function updated(): void
    {
        $this->defaults_due = true;
        $this->note(__('Updated plugins or themes', 'anypress-client'));
    }

    /** Only settings saved from a Settings screen (options.php); options plugins keep for themselves are left out. */
    public function option_saved(string $option): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- reads which screen was saved; options.php checks the nonce.
        $page = isset($_POST['option_page']) ? sanitize_key(wp_unslash($_POST['option_page'])) : '';
        if ($page !== '' && did_action('load-options.php')) {
            $this->note(sprintf(/* translators: %s: settings screen, such as general */ __('Changed the %s settings', 'anypress-client'), $page));
        }
    }

    /** The end of a request that changed something: one save point with what changed and who changed it. */
    public function save_point(): void
    {
        if ($this->defaults_due || get_option(self::DEFAULTS_DONE) !== ANYPRESS_CLIENT_VERSION) {
            // Marked done only when every column took its default, so a pass that failed part way runs again.
            delete_option(self::DEFAULTS_DONE);
            if ($this->mariadb_defaults() !== false) {
                update_option(self::DEFAULTS_DONE, ANYPRESS_CLIENT_VERSION, true);
            }
        }
        if (!$this->changes) {
            return;
        }
        $db = $this->db();
        $tables = array_map(fn ($t) => $db->prefix . $t, self::CONTENT_TABLES);
        $this->call('DOLT_ADD', $tables);
        $this->call('DOLT_COMMIT', ['-m', self::message($this->changes), '--author', self::author(), '--skip-empty']);
        $this->changes = [];
    }

    /** Everything else (orders, bookings, contacts, entries) is saved once an hour. */
    public function hourly(): void
    {
        $this->call('DOLT_COMMIT', ['-Am', __('Hourly save', 'anypress-client'), '--skip-empty']);
    }

    public function nightly(): void
    {
        $this->hourly();
        $this->call('DOLT_GC', []);
    }

    public function schedule(): void
    {
        if (!wp_next_scheduled(self::HOURLY)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOURLY);
        }
        if (!wp_next_scheduled(self::NIGHTLY)) {
            $three_am = (new \DateTimeImmutable('tomorrow 03:00', wp_timezone()))->getTimestamp();
            wp_schedule_event($three_am, 'daily', self::NIGHTLY);
        }
    }

    /**
     * Puts back what one save point changed, as a new save point. Returns null when done, or why it couldn't be.
     */
    public function undo(string $hash): ?string
    {
        $message = preg_match('/^[0-9a-v]{32}$/', $hash) ? $this->message_of($hash) : null;
        if ($message === null) {
            return __('That change is not in this website’s history.', 'anypress-client');
        }
        if (!self::undoable($message)) {
            return __('Hourly saves hold orders, bookings and contacts, so they are not undone.', 'anypress-client');
        }
        if ($this->edited_a_product($hash)) {
            return __('That change edited a shop product. A product’s prices and stock are kept in the shop’s own tables, which an undo doesn’t touch, so undoing it would leave the product half changed. Change the product in the shop instead.', 'anypress-client');
        }
        // Dolt refuses a revert while a table it touches has unsaved changes (an editor's lock on another page, say):
        // save them first, as a point that isn't offered for undo.
        $this->call('DOLT_COMMIT', ['-Am', self::BEFORE_UNDO, '--skip-empty']);
        if ($this->call('DOLT_REVERT', ['--author', self::author(), $hash]) === false) {
            $error = (string) ($this->db()->last_error ?? '');
            return stripos($error, 'nothing to commit') !== false
                ? __('That change was already undone.', 'anypress-client')
                : __('That change could not be undone on its own, because a later change touched the same things. Undo the later changes first, newest first.', 'anypress-client');
        }
        wp_cache_flush();
        if (function_exists('waas_cache_clear')) {
            waas_cache_clear();
        }
        return null;
    }

    /** @return array<int, array{hash: string, who: string, when: string, what: string}> */
    public function points(int $limit = self::LISTED): array
    {
        $rows = $this->db()->get_results($this->db()->prepare('SELECT commit_hash, author, date, message FROM dolt_log ORDER BY commit_order DESC LIMIT %d', $limit), ARRAY_A);
        return array_map(fn ($r) => ['hash' => (string) $r['commit_hash'], 'who' => (string) $r['author'], 'when' => (string) $r['date'], 'what' => (string) $r['message']], is_array($rows) ? $rows : []);
    }

    /**
     * Whether a save point changed a FluentCart product (its post or post meta). Its prices, variations and stock live
     * in FluentCart's own tables, outside the save points, so undoing only the post would split the product. When
     * Dolt can't say, the answer is yes: refusing an undo is safe, a half-undone product isn't. Meta is matched to its
     * post as the post was at the save point, so a product deleted since still counts.
     */
    private function edited_a_product(string $hash): bool
    {
        $db = $this->db();
        $type = self::PRODUCT_POST_TYPE;
        $posts = $db->get_var($db->prepare(
            "SELECT COUNT(*) FROM dolt_diff_{$db->prefix}posts WHERE to_commit = %s AND (to_post_type = %s OR from_post_type = %s)",
            $hash,
            $type,
            $type
        ));
        $meta = $db->get_var($db->prepare(
            "SELECT COUNT(*) FROM dolt_diff_{$db->prefix}postmeta d JOIN {$db->prefix}posts AS OF %s p ON p.ID = COALESCE(d.to_post_id, d.from_post_id) WHERE d.to_commit = %s AND p.post_type = %s",
            $hash,
            $hash,
            $type
        ));
        return $posts === null || $meta === null || (int) $posts > 0 || (int) $meta > 0;
    }

    private function message_of(string $hash): ?string
    {
        $message = $this->db()->get_var($this->db()->prepare('SELECT message FROM dolt_log WHERE commit_hash = %s', $hash));
        return $message === null ? null : (string) $message;
    }

    /**
     * Calls a Dolt procedure; false when it failed (the error is in $wpdb->last_error). Errors aren't shown: a save
     * point that can't be made now (another request committing at the same moment) is made by the hourly save.
     *
     * @param string[] $args
     * @return mixed
     */
    private function call(string $procedure, array $args)
    {
        $db = $this->db();
        $quiet = $db->suppress_errors(true);
        $placeholders = implode(', ', array_fill(0, count($args), '%s'));
        $result = $db->query($args ? $db->prepare("CALL $procedure($placeholders)", ...$args) : "CALL $procedure()");
        $db->suppress_errors($quiet);
        return $result;
    }

    /**
     * Gives every NOT NULL column without a default the value MariaDB fills in when an insert leaves it out, as
     * WordPress and plugins expect with strict mode off. Dates and JSON are left: MariaDB's zero value has no Dolt
     * equivalent. Returns how many columns it changed, or false when it couldn't read the columns or change one.
     *
     * @return int|false
     */
    public function mariadb_defaults()
    {
        $db = $this->db();
        $columns = $db->get_results($db->prepare(
            "SELECT table_name AS t, column_name AS c, column_type AS type, data_type AS data, collation_name AS coll FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name LIKE %s AND is_nullable = 'NO' AND column_default IS NULL AND extra NOT LIKE %s",
            $db->esc_like($db->prefix) . '%',
            '%auto_increment%'
        ));
        if (!is_array($columns)) {
            return false;
        }
        $changed = 0;
        $failed = false;
        foreach ($columns as $col) {
            $default = self::mariadb_default((string) $col->data, (string) $col->type);
            if ($default === null || !preg_match('/^\w+$/', (string) $col->t . (string) $col->c)) {
                continue;
            }
            $collate = $col->coll ? ' COLLATE ' . preg_replace('/\W/', '', (string) $col->coll) : '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- names and type come from information_schema and are checked above.
            if ($db->query("ALTER TABLE `{$col->t}` MODIFY `{$col->c}` {$col->type}{$collate} NOT NULL DEFAULT {$default}") !== false) {
                $changed++;
            } else {
                $failed = true;
            }
        }
        return $failed ? false : $changed;
    }

    /** The SQL default MariaDB uses for a NOT NULL column left out of an insert; null for types left alone. */
    public static function mariadb_default(string $data, string $type): ?string
    {
        $data = strtolower($data);
        if (str_contains($data, 'text')) {
            return "('')";
        }
        if (in_array($data, ['varchar', 'char'], true)) {
            return "''";
        }
        if (in_array($data, ['int', 'bigint', 'tinyint', 'smallint', 'mediumint', 'decimal', 'float', 'double'], true)) {
            return '0';
        }
        if ($data === 'enum' && preg_match("/^enum\\('((?:[^'\\\\]|\\\\.)*)'/i", $type, $m)) {
            return "'" . $m[1] . "'";
        }
        return null;
    }

    /** @param string[] $changes */
    public static function message(array $changes): string
    {
        $first = $changes[0] ?? '';
        $more = count($changes) - 1;
        return $more > 0
            ? sprintf(/* translators: 1: the first change, 2: how many more */ _n('%1$s, and %2$d more change', '%1$s, and %2$d more changes', $more, 'anypress-client'), $first, $more)
            : $first;
    }

    /** "Name <email>" of whoever made the change; the website itself for changes without a signed-in person. */
    public static function author(): string
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        $clean = fn (string $s) => trim(str_replace(['<', '>', "\n", "\r"], '', $s));
        if ($user && $user->exists()) {
            return $clean($user->display_name ?: $user->user_login) . ' <' . $clean($user->user_email) . '>';
        }
        return $clean(get_bloginfo('name') ?: 'Website') . ' <' . $clean((string) get_option('admin_email')) . '>';
    }

    private static function kind(string $post_type): string
    {
        $object = get_post_type_object($post_type);
        return $object ? strtolower((string) $object->labels->singular_name) : $post_type;
    }

    private static function title($post): string
    {
        $title = trim(wp_strip_all_tags((string) $post->post_title));
        return $title !== '' ? $title : __('(no title)', 'anypress-client');
    }

    public function add_page(): void
    {
        add_management_page(__('History', 'anypress-client'), __('History', 'anypress-client'), 'manage_options', self::PAGE, [$this, 'render']);
    }

    public function undo_request(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'anypress-client'), 403);
        }
        check_admin_referer(self::UNDO);
        $hash = isset($_POST['hash']) ? sanitize_key(wp_unslash($_POST['hash'])) : '';
        $problem = $this->undo($hash);
        set_transient('anypress_history_notice_' . get_current_user_id(), $problem ?? 'done', 60);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE], admin_url('tools.php')));
        exit;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $notice = get_transient('anypress_history_notice_' . get_current_user_id());
        delete_transient('anypress_history_notice_' . get_current_user_id());
        $points = $this->points();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('History', 'anypress-client'); ?></h1>
            <p style="max-width:48em"><?php esc_html_e('Every change to your pages, posts, menus, design and settings is saved here, with who made it. Undo puts back what one change did. Orders, bookings, contacts and form entries are never touched by an undo.', 'anypress-client'); ?></p>
            <?php if ($notice === 'done') : ?>
                <div class="notice notice-success inline"><p><?php esc_html_e('Undone. The undo is in the list too, so you can undo it as well.', 'anypress-client'); ?></p></div>
            <?php elseif (is_string($notice) && $notice !== '') : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>
            <?php if (!$points) : ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e('History could not be read just now. Try again in a minute.', 'anypress-client'); ?></p></div>
            <?php else : ?>
                <table class="widefat striped" style="max-width:64em">
                    <thead><tr><th><?php esc_html_e('Change', 'anypress-client'); ?></th><th><?php esc_html_e('Who', 'anypress-client'); ?></th><th><?php esc_html_e('When', 'anypress-client'); ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($points as $point) : ?>
                        <tr>
                            <td><?php echo esc_html($point['what']); ?></td>
                            <td><?php echo esc_html($point['who']); ?></td>
                            <td><?php echo esc_html(sprintf(/* translators: %s: time, such as 5 mins */ __('%s ago', 'anypress-client'), human_time_diff((int) strtotime($point['when'] . ' UTC')))); ?></td>
                            <td>
                                <?php if (self::undoable($point['what'])) : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0">
                                        <input type="hidden" name="action" value="<?php echo esc_attr(self::UNDO); ?>">
                                        <input type="hidden" name="hash" value="<?php echo esc_attr($point['hash']); ?>">
                                        <?php wp_nonce_field(self::UNDO); ?>
                                        <button type="submit" class="button button-small"><?php esc_html_e('Undo', 'anypress-client'); ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /** Hourly saves and the store's starting point hold orders and the like: those aren't offered for undo. */
    public static function undoable(string $message): bool
    {
        return !in_array($message, [__('Hourly save', 'anypress-client'), self::BEFORE_UNDO, 'Initialize data repository'], true)
            && !str_starts_with($message, 'Store ');
    }
}
