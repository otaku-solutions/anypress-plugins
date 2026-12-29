// Every email WordPress sends during a test, kept instead of sent: the same fields Playground's Email tool
// (Dev Tools > Email, playground_list_emails) shows, for tests that run on the Node CLI, which has no inbox.
// Add captureEmails to a blueprint's steps, then read the inbox with listEmails(php) and empty it with clearEmails(php).
// It hooks pre_wp_mail, so a plugin that replaces wp_mail() itself (FluentSMTP) bypasses it.

const INBOX = '/tmp/anypress-test-emails.jsonl';

export const captureEmails = {
    step: 'writeFile',
    path: '/wordpress/wp-content/mu-plugins/anypress-test-emails.php',
    data: `<?php
// Test only: keeps every email in ${INBOX} instead of sending it.
add_filter('pre_wp_mail', function ($short, $atts) {
    if (null !== $short) {
        return $short;
    }
    $headers = $atts['headers'] ?? [];
    $headers = is_array($headers) ? $headers : preg_split('/\\r?\\n/', (string) $headers);
    $from = '';
    $cc = [];
    $html = false;
    foreach ($headers as $line) {
        if (!str_contains((string) $line, ':')) {
            continue;
        }
        [$name, $value] = array_map('trim', explode(':', (string) $line, 2));
        $name = strtolower($name);
        if ('from' === $name) {
            $from = $value;
        } elseif ('cc' === $name) {
            $cc = array_merge($cc, array_map('trim', explode(',', $value)));
        } elseif ('content-type' === $name && str_contains(strtolower($value), 'text/html')) {
            $html = true;
        }
    }
    $html = $html || 'text/html' === apply_filters('wp_mail_content_type', 'text/plain');
    $attachments = [];
    foreach ((array) ($atts['attachments'] ?? []) as $key => $path) {
        $bytes = is_readable($path) ? (string) file_get_contents($path) : '';
        $attachments[] = ['filename' => is_string($key) ? $key : basename((string) $path), 'size' => strlen($bytes), 'pdf' => str_starts_with($bytes, '%PDF')];
    }
    $to = $atts['to'] ?? [];
    $message = (string) ($atts['message'] ?? '');
    file_put_contents('${INBOX}', wp_json_encode([
        'from' => $from ?: (string) apply_filters('wp_mail_from_name', 'WordPress') . ' <' . apply_filters('wp_mail_from', 'wordpress@localhost') . '>',
        'to' => array_values(array_map('trim', is_array($to) ? $to : explode(',', (string) $to))),
        'cc' => $cc,
        'subject' => (string) ($atts['subject'] ?? ''),
        'text' => $html ? trim(html_entity_decode(wp_strip_all_tags($message))) : $message,
        'html' => $html ? $message : '',
        'attachments' => $attachments,
    ]) . "\\n", FILE_APPEND);
    return true;
}, PHP_INT_MAX, 2);
`,
};

/**
 * The emails sent so far, oldest first. php runs PHP code in the site and returns its output, as text or already
 * parsed from JSON (each test has its own helper).
 */
export async function listEmails(php) {
    // After clearEmails, Playground can still say the inbox is readable while file() finds nothing: an empty inbox either way.
    const out = await php(`$lines = (is_readable('${INBOX}') ? file('${INBOX}', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []) ?: [];
        echo wp_json_encode(array_map(fn ($line) => json_decode($line, true), $lines));`);
    return typeof out === 'string' ? JSON.parse(out) : out;
}

export async function clearEmails(php) {
    await php(`@unlink('${INBOX}'); echo '[]';`);
}
