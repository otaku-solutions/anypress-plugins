<?php
// wp eval-file /check.php <step> [arg]: the steps of history-check.sh. Each prints one line.
use AnyPressClient\Features\History;

$step = $args[0] ?? '';
$history = new History();
$db = $GLOBALS['wpdb'];
$about = fn () => get_page_by_path('about');
$orders = fn (): int => (int) $db->get_var("SELECT COUNT(*) FROM {$db->prefix}check_orders");
$hash = fn (string $like): string => (string) $db->get_var($db->prepare('SELECT commit_hash FROM dolt_log WHERE message LIKE %s ORDER BY commit_order DESC LIMIT 1', $like));
switch ($step) {
    case 'state':
        echo wp_json_encode(['about' => trim(wp_strip_all_tags((string) $about()?->post_content)), 'orders' => $orders()]) . "\n";
        break;
    case 'points':
        echo wp_json_encode(array_map(fn ($p) => $p['what'] . ' / ' . $p['who'], $history->points(10)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        break;
    case 'tables': // the tables a save point changed
        $h = $hash($args[1] . '%');
        echo wp_json_encode($db->get_col($db->prepare('SELECT table_name FROM dolt_diff WHERE commit_hash = %s', $h))) . "\n";
        break;
    case 'undo': // undoes the newest save point whose message starts with the argument
        wp_set_current_user(1);
        echo 'UNDO ' . ($history->undo($hash($args[1] . '%')) ?? 'ok') . "\n";
        break;
    case 'hourly':
        $history->hourly();
        echo 'UNSAVED ' . (int) $db->get_var('SELECT COUNT(*) FROM dolt_status') . "\n";
        break;
    case 'nightly':
        $before = $db->get_var('SELECT COUNT(*) FROM dolt_log');
        $history->nightly();
        $after = $db->get_var('SELECT COUNT(*) FROM dolt_log');
        // The clean-up keeps every save point (one more at most: the hourly save before it).
        echo $before !== null && $after !== null && (int) $after >= (int) $before && (int) $before > 0 ? "KEPT ok\n" : "KEPT failed before=$before after=$after\n";
        break;
    case 'defaults': // a plugin's table with a NOT NULL column and no default, then an insert that leaves it out
        $db->query("CREATE TABLE {$db->prefix}check_customers (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(100) NOT NULL, notes TEXT NOT NULL)");
        $changed = $history->mariadb_defaults();
        $db->suppress_errors(true);
        $ok = $db->query("INSERT INTO {$db->prefix}check_customers (email) VALUES ('guest@anypress.example')");
        echo "DEFAULTS changed=$changed insert=" . ($ok ? 'ok' : $db->last_error) . "\n";
        break;
    case 'page':
        wp_set_current_user(1);
        ob_start();
        $history->render();
        $html = (string) ob_get_clean();
        $rows = substr_count($html, '<tr>');
        $undo = substr_count($html, 'name="hash"');
        echo $rows > 1 && $undo > 0 ? "PAGE ok rows=$rows undo=$undo\n" : "PAGE failed rows=$rows undo=$undo\n";
        break;
}
