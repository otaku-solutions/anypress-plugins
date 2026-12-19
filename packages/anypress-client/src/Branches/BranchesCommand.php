<?php

namespace AnyPressClient\Branches;

use AnyPressClient\Features\History;
use WP_CLI;

/**
 * Reviews and merges branches of a store on History (its database on Dolt): a preview into live, live into a preview,
 * one preview into another. Prints JSON for agents and pipelines.
 */
class BranchesCommand
{
    /**
     * Shows what merging one branch into another would do, and changes nothing.
     *
     * ## OPTIONS
     *
     * --from=<branch>
     * : The branch whose changes come in.
     *
     * [--into=<branch>]
     * : The branch receiving them. Default: live (main).
     *
     * ## EXAMPLES
     *
     *     wp anypress branches review --from=spring
     *
     * @when after_wp_load
     */
    public function review($args, $assoc_args): void
    {
        $plan = self::engine()->review((string) ($assoc_args['into'] ?? 'main'), (string) $assoc_args['from']);
        WP_CLI::line((string) wp_json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Merges one branch into another with the store's rules. Every decision in the review must be answered.
     *
     * ## OPTIONS
     *
     * --from=<branch>
     * : The branch whose changes come in.
     *
     * [--into=<branch>]
     * : The branch receiving them. Default: live (main).
     *
     * [--resolve=<answers>]
     * : Answers to the review's decisions, as key=choice with commas between them. A choice is ours, theirs, merged or delete.
     *
     * [--pin=<points>]
     * : The points the review showed, as into-hash:from-hash; refuses if either branch moved since.
     *
     * [--message=<message>]
     * : What this merge is, for History.
     *
     * ## EXAMPLES
     *
     *     wp anypress branches merge --from=spring --resolve=wp_posts:3f2a9c1d7e5b4a6f=merged,wp_options:0b1c2d3e4f5a6b7c=theirs --message="Spring pages"
     *
     * @when after_wp_load
     */
    public function merge($args, $assoc_args): void
    {
        $answers = [];
        foreach (array_filter(explode(',', (string) ($assoc_args['resolve'] ?? ''))) as $resolve) {
            [$key, $choice] = array_pad(explode('=', (string) $resolve, 2), 2, '');
            if (!in_array($choice, Merge::CHOICES, true)) {
                WP_CLI::error(sprintf('Answer %s with one of: %s.', $key, implode(', ', Merge::CHOICES)));
            }
            $answers[$key] = $choice;
        }
        $pinned = null;
        if (isset($assoc_args['pin'])) {
            [$into_hash, $from_hash] = array_pad(explode(':', (string) $assoc_args['pin'], 2), 2, '');
            $pinned = ['into' => $into_hash, 'from' => $from_hash];
        }
        $from = (string) $assoc_args['from'];
        $plan = self::engine()->apply((string) ($assoc_args['into'] ?? 'main'), $from, $answers, $pinned, (string) ($assoc_args['message'] ?? 'Merged ' . $from));
        WP_CLI::line((string) wp_json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (isset($plan['refused']) || (!$plan['applied'] && !$plan['up_to_date'])) {
            WP_CLI::error((string) ($plan['refused'] ?? 'Not merged.'));
        }
        WP_CLI::success($plan['up_to_date'] ? 'Nothing to merge.' : 'Merged as ' . $plan['hash'] . '.');
    }

    private static function engine(): Merge
    {
        if (!History::is_on()) {
            WP_CLI::error('This store is not on History, so it has no branches.');
        }
        global $wpdb;
        $database = explode('/', (string) DB_NAME, 2)[0];
        return new Merge(function (string $branch) use ($database) {
            $db = new \wpdb(DB_USER, DB_PASSWORD, $database . '/' . $branch, DB_HOST);
            $db->suppress_errors(true);
            return $db;
        }, $wpdb->prefix);
    }
}
