<?php

namespace AnyPressClient\Copy;

use WP_CLI;

/**
 * "A copy of my website": brings in a read of another website, then finishes the copy once its pages are built in the
 * page editor (the build link the import prints).
 */
class CopyCommand
{
    /**
     * Brings in a website read: stylesheets, pictures, videos, drawings and animations, forms and menus.
     *
     * Run it as an administrator (--user=<admin login>). Then open the build link it prints to make the pages.
     *
     * ## OPTIONS
     *
     * <file>
     * : The read, as JSON ({"url": ..., "pages": {"home": {...}, ...}}).
     *
     * [--build-token=<token>]
     * : The token in the build link (16 to 64 letters and digits), for a caller that opens the link itself. A new one otherwise.
     *
     * @subcommand import
     */
    public function import(array $args, array $assoc = []): void
    {
        $read = json_decode((string) file_get_contents($args[0]), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file named on the command line.
        if (!is_array($read)) {
            WP_CLI::error('The file is not a website read.');
        }
        $result = (new CopyImport())->run($read, (string) ($assoc['build-token'] ?? ''));
        WP_CLI::line((string) wp_json_encode($result, JSON_PRETTY_PRINT));
        $result['ok'] ? WP_CLI::success('Imported. Build the pages next.') : WP_CLI::error('The copy is missing stylesheets or pictures.');
    }

    /**
     * Gives the built pages their addresses, links, search details, and makes the copied home page the home page.
     *
     * @subcommand finish
     */
    public function finish(): void
    {
        // As the page build's own finish: only a complete import, all of whose pages are built, and only once.
        $done = CopyBuild::finish_once(null);
        if (200 !== $done->get_status()) {
            WP_CLI::error((string) ($done->get_data()['message'] ?? 'Nothing to finish.'));
        }
        WP_CLI::line((string) wp_json_encode($done->get_data(), JSON_PRETTY_PRINT));
        WP_CLI::success('Finished.');
    }
}
