<?php

namespace AnyPressClient\Api;

use RankMath\Helper as RankMathHelper;
use RankMath\Redirections\DB as RankMathRedirects;
use RankMath\Redirections\Redirection;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Redirects from the addresses of a site's old pages to its rebuilt ones, kept in Rank Math's Redirections (on in
 * every store) through Rank Math's own Redirection class, as its importers do. Each is a 301, so visitors and search
 * engines that follow an old link land on the new page once the domain points here. Used by SiteController.
 */
trait SiteRedirectRoutes
{
    /** The most redirects one request may add. */
    private static int $redirect_batch = 200;

    /** Rank Math's redirects: each old address (a path on this site) and where it sends visitors. */
    public function list_redirects(WP_REST_Request $request)
    {
        unset($request);
        $off = $this->redirects_unavailable();
        if ($off !== null) {
            return $off;
        }
        $found = RankMathRedirects::get_redirections(['limit' => 500, 'status' => 'active']);
        $redirects = [];
        foreach ((array) ($found['redirections'] ?? []) as $row) {
            $sources = maybe_unserialize($row['sources'] ?? '');
            foreach (is_array($sources) ? $sources : [] as $source) {
                $redirects[] = [
                    'id' => (int) $row['id'],
                    'from' => '/' . ltrim((string) ($source['pattern'] ?? ''), '/'),
                    'match' => (string) ($source['comparison'] ?? 'exact'),
                    'to' => (string) ($row['url_to'] ?? ''),
                    'code' => (int) ($row['header_code'] ?? 301),
                    'hits' => (int) ($row['hits'] ?? 0),
                ];
            }
        }

        return new WP_REST_Response(['redirects' => $redirects, 'count' => (int) ($found['count'] ?? 0)]);
    }

    /**
     * { redirects: [{ from, to }] }: `from` is an old page's address (a path, or a full link whose path is used),
     * `to` a published page's id or a path on this site. Adds each as a 301 and answers what was added and what was
     * skipped with the reason: the home page, an address a page here already has, one that already redirects, a
     * page that isn't published, or a redirect to itself.
     */
    public function add_redirects(WP_REST_Request $request)
    {
        $pairs = $request->get_param('redirects');
        if (!is_array($pairs) || $pairs === [] || !array_is_list($pairs)) {
            return $this->bad('Send redirects: a list of { from, to }.');
        }
        if (count($pairs) > self::$redirect_batch) {
            return $this->bad(sprintf('Send at most %d redirects at a time.', self::$redirect_batch));
        }
        $off = $this->redirects_unavailable(true);
        if ($off !== null) {
            return $off;
        }

        $added = [];
        $skipped = [];
        foreach ($pairs as $pair) {
            $from = self::old_path(is_array($pair) ? ($pair['from'] ?? '') : '');
            $to = $this->redirect_target(is_array($pair) ? ($pair['to'] ?? null) : null);
            $reason = $this->redirect_refusal($from, $to);
            if ($reason !== null) {
                $skipped[] = ['from' => $from ?? (is_array($pair) && is_scalar($pair['from'] ?? null) ? (string) $pair['from'] : ''), 'reason' => $reason];
                continue;
            }
            // Any capitals: links and old bookmarks often differ in case from the old site's own address (/About-Us).
            $id = Redirection::from([
                'sources' => [['pattern' => $from, 'comparison' => 'exact', 'ignore' => 'case']],
                'url_to' => $to,
                'header_code' => '301',
                'status' => 'active',
            ])->save();
            if ($id === false) {
                $skipped[] = ['from' => $from, 'reason' => 'Rank Math did not save it.'];
                continue;
            }
            $added[] = ['id' => (int) $id, 'from' => $from, 'to' => $to];
        }

        return new WP_REST_Response(['added' => $added, 'skipped' => $skipped], $added === [] ? 200 : 201);
    }

    /** Why this pair can't be added, or null when it can. */
    private function redirect_refusal(?string $from, $to): ?string
    {
        if ($from === null) {
            return 'from must be an old page\'s address, such as /about-us.';
        }
        if ($from === '/') {
            return 'The home page keeps its address.';
        }
        if (is_wp_error($to)) {
            return $to->get_error_message();
        }
        if (untrailingslashit((string) wp_parse_url($to, PHP_URL_PATH)) === untrailingslashit($from)) {
            return 'It would send the address to itself.';
        }
        $page = url_to_postid(home_url($from));
        if ($page > 0 && get_post_status($page) === 'publish') {
            return 'A page on this site already has that address.';
        }
        $existing = RankMathRedirects::match_redirections(ltrim($from, '/'));
        if (is_array($existing) && !empty($existing['url_to'])) {
            return 'It already redirects to ' . $existing['url_to'] . '.';
        }

        return null;
    }

    /** The path of an old page's address: "/about-us" from "/about-us/", "about-us" or "https://old.example/about-us". */
    private static function old_path($from): ?string
    {
        if (!is_string($from) || trim($from) === '') {
            return null;
        }
        $from = trim(wp_strip_all_tags($from, true));
        $path = preg_match('#^https?://#i', $from) ? (string) wp_parse_url($from, PHP_URL_PATH) : (string) strtok($from, '?#');
        $path = '/' . trim(rawurldecode($path), '/');

        return preg_match('#^/[^\s<>"]*$#u', $path) ? $path : null;
    }

    /** A published page's address on this site, from its id or a path. */
    private function redirect_target($to)
    {
        if (is_int($to) || (is_string($to) && ctype_digit($to))) {
            $post = get_post((int) $to);
            if (!$post || in_array($post->post_type, ['revision', 'nav_menu_item', 'wp_template', 'wp_template_part'], true)) {
                return new WP_Error('anypress_redirect_target', sprintf('No page has the id %d.', (int) $to));
            }
            if ($post->post_status !== 'publish') {
                return new WP_Error('anypress_redirect_target', sprintf('Page %d isn\'t published yet: publish it first.', (int) $to));
            }

            return (string) get_permalink($post);
        }
        if (is_string($to) && str_starts_with($to, '/') && !str_starts_with($to, '//')) {
            return home_url('/' . ltrim((string) wp_parse_url($to, PHP_URL_PATH), '/'));
        }

        return new WP_Error('anypress_redirect_target', 'to must be a page id or a path on this site, such as /about.');
    }

    /** An error when Rank Math isn't on; turns its Redirections module on (as its own importers do) when asked. */
    private function redirects_unavailable(bool $turn_on = false): ?WP_Error
    {
        if (!class_exists(Redirection::class) || !class_exists(RankMathHelper::class)) {
            return new WP_Error('anypress_redirects_off', 'Redirects need Rank Math, which is off on this site.', ['status' => 409]);
        }
        if (!RankMathHelper::is_module_active('redirections', false)) {
            if (!$turn_on) {
                return new WP_Error('anypress_redirects_off', 'Rank Math\'s Redirections is off on this site.', ['status' => 409]);
            }
            RankMathHelper::update_modules(['redirections' => 'on']);
        }

        return null;
    }
}
