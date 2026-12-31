<?php

namespace AnyPressClient\Copy;

use WP_CLI;

/**
 * "A copy of my website": brings in a read of another website, then finishes the copy once its pages are built in the
 * page editor (wp-admin/post-new.php?post_type=page&anypress-copy=build).
 */
class CopyCommand
{
    /**
     * Brings in a website read: stylesheets, pictures, videos, drawings and animations, forms and menus.
     *
     * Run it as an administrator (--user=<admin login>). Then open the page editor with ?anypress-copy=build to make
     * the pages.
     *
     * ## OPTIONS
     *
     * <file>
     * : The read, as JSON ({"url": ..., "pages": {"home": {...}, ...}}).
     *
     * @subcommand import
     */
    public function import(array $args): void
    {
        $read = json_decode((string) file_get_contents($args[0]), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file named on the command line.
        if (!is_array($read)) {
            WP_CLI::error('The file is not a website read.');
        }
        $result = (new CopyImport())->run($read);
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
        WP_CLI::line((string) wp_json_encode((new CopyFinish())->run(), JSON_PRETTY_PRINT));
        WP_CLI::success('Finished.');
    }
}
