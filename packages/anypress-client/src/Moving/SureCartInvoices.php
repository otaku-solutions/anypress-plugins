<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Order;

/**
 * SureCart's original invoices on the FluentCart orders the SureCart switch made: the PDF SureCart made for each paid
 * order (its pdf_url, as SureCart's own customer dashboard links it) is saved in a private uploads folder under a random
 * name and kept on the order (order meta), and the customer downloads it from that order in FluentCart's customer
 * portal, through a link only that customer (or an administrator) can open. SureCartImport saves what fits in the
 * switch and leaves the rest to a background job.
 */
class SureCartInvoices
{
    public const META = 'surecart_invoice';
    private const FOLDER = 'surecart-invoices';
    private const TRIES = 3;

    /**
     * Downloads the PDFs still to save in $state['invoices'] for up to $seconds, saving $state after each, and books
     * $hook to carry on in a minute when some are left.
     *
     * @return array{saved: int, left: int, failed: string[]}
     */
    public static function save(array &$state, callable $save, int $seconds, string $hook = ''): array
    {
        $until = microtime(true) + $seconds;
        foreach ((array) ($state['invoices'] ?? []) as $order => $invoice) {
            $budget = (int) floor($until - microtime(true));
            if ($invoice['file'] !== '' || ($invoice['tries'] ?? 0) >= self::TRIES || $budget < 1) {
                continue;
            }
            $file = self::download((string) $invoice['url'], (string) $invoice['number'], min(30, $budget));
            if ($file !== '' && Order::find((int) $order)) {
                $state['invoices'][$order]['file'] = $file;
                Order::find((int) $order)->updateMeta(self::META, ['file' => $file, 'number' => (string) $invoice['number']]);
            } else {
                $state['invoices'][$order]['tries'] = ($invoice['tries'] ?? 0) + 1;
            }
            $save();
        }
        $saved = 0;
        $left = 0;
        $failed = [];
        foreach ((array) ($state['invoices'] ?? []) as $invoice) {
            if ($invoice['file'] !== '') {
                $saved++;
            } elseif (($invoice['tries'] ?? 0) >= self::TRIES) {
                $failed[] = (string) $invoice['number'];
            } else {
                $left++;
            }
        }
        if ($left && $hook !== '' && !wp_next_scheduled($hook)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, $hook);
        }

        return ['saved' => $saved, 'left' => $left, 'failed' => $failed];
    }

    /** Deletes the PDFs the switch saved (their order meta goes with the orders); returns how many. */
    public static function remove(array $state, bool $dry_run, string $hook = ''): int
    {
        $files = array_filter(array_column((array) ($state['invoices'] ?? []), 'file'));
        if ($dry_run) {
            return count($files);
        }
        if ($hook !== '') {
            wp_clear_scheduled_hook($hook);
        }
        foreach ($files as $file) {
            wp_delete_file(self::folder() . '/' . basename((string) $file));
        }

        return count($files);
    }

    /** The saved PDF of a FluentCart order, as [path, SureCart's invoice number], or null. */
    public static function of(int $order): ?array
    {
        $found = Order::find($order);
        $meta = $found ? $found->getMeta(self::META, []) : [];
        $path = is_array($meta) && !empty($meta['file']) ? self::folder() . '/' . basename((string) $meta['file']) : '';

        return $path !== '' && is_readable($path) ? [$path, (string) ($meta['number'] ?? '')] : null;
    }

    /** May the signed-in user open this order's invoice: its customer, or an administrator. */
    public static function allowed(int $order): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }
        $found = Order::with('customer')->find($order);
        $user = wp_get_current_user();
        $customer = $found ? $found->customer : null;

        return $customer && $user->exists() && ((int) $customer->user_id === (int) $user->ID || ($customer->email && strtolower((string) $customer->email) === strtolower((string) $user->user_email)));
    }

    /** One PDF from SureCart, saved under a random name; '' when it isn't a PDF or can't be fetched. */
    private static function download(string $url, string $number, int $timeout = 30): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || $path === '') {
            return '';
        }
        // SureCart's pdf_url opens its statement page; the same address with .pdf is the PDF.
        $pdf = substr($path, -4) === '.pdf' ? $url : str_replace($path, $path . '.pdf', $url);
        $response = wp_safe_remote_get($pdf, ['timeout' => $timeout, 'redirection' => 5]);
        $body = is_wp_error($response) ? '' : (string) wp_remote_retrieve_body($response);
        if (wp_remote_retrieve_response_code($response) !== 200 || strpos($body, '%PDF') !== 0) {
            return '';
        }
        $folder = self::folder();
        global $wp_filesystem;
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!WP_Filesystem() || !wp_mkdir_p($folder)) {
            return '';
        }
        // Not listed or opened from the web: only the download link sends a file.
        if (!$wp_filesystem->exists($folder . '/index.php')) {
            $wp_filesystem->put_contents($folder . '/index.php', "<?php\n// Silence is golden.\n");
            $wp_filesystem->put_contents($folder . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        $name = sanitize_file_name(($number !== '' ? $number : 'invoice') . '-' . wp_generate_password(20, false, false) . '.pdf');

        return $wp_filesystem->put_contents($folder . '/' . $name, $body) ? $name : '';
    }

    private static function folder(): string
    {
        return wp_upload_dir(null, false)['basedir'] . '/' . self::FOLDER;
    }
}
