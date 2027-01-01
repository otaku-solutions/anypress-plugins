<?php

namespace AnyPressClient\Copy;

/**
 * "A copy of my website", step 3 of 3, after the pages are built: each copied page takes the copied site's address
 * (a sample page in the way goes to the bin, so it can be restored), links between copied pages go to the copies,
 * each page gets its own search title, description and sharing picture (Rank Math), and the copied home page becomes
 * the home page, with the site's name and icon. On a demo, the sample business's pages that nothing replaced go to the
 * bin too, so the copy shows only the copied site's pages.
 */
class CopyFinish
{
    public function run(): array
    {
        $read = CopyImport::saved();
        $state = (array) get_option(CopyImport::STATE, []);
        $ids = (array) ($state['pages'] ?? []);
        $media = (array) ($state['media'] ?? []);
        $log = [];
        $links = [];
        $origin = '';
        foreach ($ids as $key => $id) {
            $page = $read['pages'][$key] ?? null;
            $post = get_post((int) $id);
            if (!is_array($page) || !$post) {
                continue; // A parent page the copied site has no page of its own for.
            }
            $origin = $origin ?: (string) preg_replace('#^(https?://[^/]+).*$#', '$1', (string) $page['url']);
            $path = 'home' === $key ? [] : explode('__', (string) $key);
            if ($path) {
                $log = array_merge($log, self::take_address($post, (string) end($path), '/' . implode('/', $path)));
            }
            if ('home' === $key) {
                self::home((int) $id, (array) ($page['head'] ?? []), $media); // First: the front page's address is the site's.
            }
            $links[rtrim((string) wp_parse_url((string) $page['url'], PHP_URL_PATH), '/')] = (string) get_permalink((int) $id);
            self::search_details((int) $id, $page, $media);
        }
        $log = array_merge($log, self::retire_sample(array_map('intval', array_values($ids))));
        $replaced = self::links($links, $origin, array_merge(array_values($ids), ...array_map('array_values', array_values((array) ($state['menuLooks'] ?? [])))));
        $addresses = [];
        foreach ($ids as $key => $id) {
            if (isset($read['pages'][$key])) {
                $addresses[$key] = (string) get_permalink((int) $id);
            }
        }
        return ['pages' => count($links), 'linksReplaced' => $replaced, 'links' => $addresses, 'log' => $log];
    }

    /** The page takes its address; a sample page holding it goes to the bin, a picture's own page is renamed. */
    private static function take_address(\WP_Post $page, string $want, string $path): array
    {
        if ($page->post_name === $want) {
            return [];
        }
        $log = [];
        $in = get_posts(['post_type' => ['page', 'attachment'], 'name' => $want, 'post_parent' => (int) $page->post_parent, 'post_status' => 'any', 'numberposts' => -1]);
        foreach ($in as $other) {
            if ($other->ID === $page->ID) {
                continue;
            }
            if ('attachment' === $other->post_type) {
                wp_update_post(['ID' => $other->ID, 'post_name' => $want . '-picture']);
            } elseif (self::is_sample($other) || self::is_starter($other)) {
                wp_trash_post($other->ID);
                $log[] = 'Page nobody changed moved to the bin: ' . $other->post_title . ' (' . $path . ')';
            } else {
                // Someone's own page keeps the address; WordPress gives the copy the next free one.
                $log[] = 'Your page ' . $other->post_title . ' keeps ' . $path . '; the copied page gets an address of its own.';
            }
        }
        wp_update_post(['ID' => $page->ID, 'post_name' => $want]);
        return $log;
    }

    /**
     * A demo's sample pages (marked _anypress_sample with an md5 of the words the demo wrote) that still hold those
     * words go to the bin. Stores never have the mark, so nothing happens there.
     */
    private static function retire_sample(array $ours): array
    {
        $log = [];
        // Published pages are few, and get_posts loads their meta in one query.
        foreach (get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1]) as $page) {
            if (in_array($page->ID, $ours, true) || !self::is_sample($page)) {
                continue; // The copy's own, not a sample page, or changed by someone: theirs now.
            }
            wp_trash_post($page->ID);
            if ((int) get_option('page_for_posts') === $page->ID) {
                update_option('page_for_posts', 0);
            }
            $log[] = 'Sample page moved to the bin: ' . $page->post_title;
        }
        return $log;
    }

    /** A demo's sample page still holding the words the demo wrote (its _anypress_sample md5). */
    private static function is_sample(\WP_Post $page): bool
    {
        $mark = (string) get_post_meta($page->ID, '_anypress_sample', true);
        return '' !== $mark && md5($page->post_content) === $mark;
    }

    /** The store template's starter pages' addresses (anypress-patterns.php makes them once, on a new store). */
    private const STARTER_SLUGS = ['home', 'services', 'about', 'contact'];

    /**
     * One of the store template's starter pages as the store made it: at a starter page's address, made when the store
     * made its starter pages (the `anypress_starter_pages_made` time), never opened in the page editor (WordPress marks
     * every page it opens with _edit_lock) and with at most the one revision WordPress keeps of a new page. Any other
     * page (written in the editor, or made through the REST API or an agent) is someone's own.
     */
    private static function is_starter(\WP_Post $page): bool
    {
        $made = (int) get_option('anypress_starter_pages_made', 0);
        return $made > 0
            && in_array($page->post_name, self::STARTER_SLUGS, true)
            && abs((int) strtotime($page->post_date_gmt . ' UTC') - $made) <= HOUR_IN_SECONDS
            && '' === (string) get_post_meta($page->ID, '_edit_lock', true)
            && count(wp_get_post_revisions($page->ID, ['fields' => 'ids', 'posts_per_page' => 2])) <= 1;
    }

    private static function search_details(int $id, array $page, array $media): void
    {
        $head = (array) ($page['head'] ?? []);
        update_post_meta($id, 'rank_math_title', (string) ($page['title'] ?? ''));
        if (!empty($head['description'])) {
            update_post_meta($id, 'rank_math_description', (string) $head['description']);
        }
        $og = (string) ($head['ogImage'] ?? '');
        if ('' !== $og && isset($media[$og])) {
            update_post_meta($id, 'rank_math_facebook_image', $media[$og]['url']);
            update_post_meta($id, 'rank_math_facebook_image_id', $media[$og]['id']);
            update_post_meta($id, 'rank_math_twitter_use_facebook', 'on');
        }
    }

    private static function home(int $id, array $head, array $media): void
    {
        update_option('show_on_front', 'page');
        update_option('page_on_front', $id);
        if (!empty($head['siteName'])) {
            update_option('blogname', (string) $head['siteName']);
            $titles = (array) get_option('rank-math-options-titles', []);
            $titles['website_name'] = (string) $head['siteName'];
            $titles['knowledgegraph_name'] = (string) $head['siteName'];
            update_option('rank-math-options-titles', $titles);
        }
        $icon = (string) ($head['icon'] ?? '');
        if ('' !== $icon && isset($media[$icon])) {
            update_option('site_icon', (int) $media[$icon]['id']);
        }
    }

    /**
     * Links to a copied page, anywhere in the copied pages and menus, go to the copy. Longest addresses first, so
     * /book/partnerships is not taken for /book; an address ends at a quote, #, ?, &, < or a backslash.
     */
    private static function links(array $links, string $origin, array $posts): int
    {
        if ('' === $origin) {
            return 0;
        }
        uksort($links, static fn ($a, $b) => strlen((string) $b) - strlen((string) $a));
        $replaced = 0;
        foreach ($posts as $pid) {
            $post = get_post((int) $pid);
            if (!$post) {
                continue;
            }
            $content = self::relink($post->post_content, $links, $origin, $replaced);
            if ($content !== $post->post_content) {
                wp_update_post(wp_slash(['ID' => $post->ID, 'post_content' => $content]));
            }
        }
        return $replaced;
    }

    /** Content with the copied site's links to its own pages pointing at their copies. */
    public static function relink(string $content, array $links, string $origin, int &$replaced = 0): string
    {
        foreach ($links as $path => $to) {
            $content = (string) preg_replace_callback('#' . preg_quote($origin . $path, '#') . '/?(?=["\'\\\\\#?&<]|$)#', static function () use ($to, &$replaced) {
                $replaced++;
                return $to;
            }, $content);
        }
        return $content;
    }
}
