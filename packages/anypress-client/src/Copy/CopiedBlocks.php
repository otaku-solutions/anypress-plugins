<?php

namespace AnyPressClient\Copy;

/**
 * A copied page's blocks as the copied website draws them: each piece's own tag, aria and data attributes (kept in the
 * block's `anypressAttrs`), and its controls on WordPress's Interactivity API (tabs, switches and "show more", answers
 * that open and close, rotating words, motion, and windows a link opens). A block without `anypressAttrs` is left as
 * it is, so other pages pay one array lookup per block.
 */
class CopiedBlocks
{
    /** The controls a piece can have, each wired by wire(). */
    private const CONTROLS = ['state', 'pick', 'expand', 'panel', 'icon', 'reveal', 'frames', 'pin', 'dialog', 'opens'];
    /** Plain attributes a piece may carry over from the copied site. */
    private const ATTRIBUTES = '/^(aria-[a-z-]+|role|data-[a-z0-9-]+|style|hidden|lang|dir|tabindex|title|target|rel|type|method|loading|decoding|datetime|for|preload)$/';
    /** Data attributes only this plugin writes (Interactivity API directives and its own): never taken from a block. */
    private const OWN_DATA = '/^data-(wp|anypress)-/i';
    /** The tags a copied block may take: page structure, text, lists, tables, forms and frames. */
    private const TAGS = ['a', 'abbr', 'address', 'article', 'aside', 'b', 'blockquote', 'button', 'caption', 'cite', 'code', 'dd', 'details', 'dialog', 'div', 'dl', 'dt', 'em', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'i', 'iframe', 'label', 'legend', 'li', 'main', 'mark', 'nav', 'ol', 'optgroup', 'option', 'p', 'pre', 'q', 's', 'section', 'select', 'small', 'span', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'u', 'ul'];

    public function __construct()
    {
        add_filter('render_block', [$this, 'render'], 10, 2);
    }

    public function render(string $content, array $block): string
    {
        $name = (string) ($block['blockName'] ?? '');
        $attrs = $block['attrs']['anypressAttrs'] ?? null;
        if ('core/group' === $name && !isset($attrs['tag']) && CopiedSite::here()) {
            // A group keeps its own tag; only WordPress's own class goes.
            $content = self::drop_group_class($content);
        }
        if (!is_array($attrs) || '' === $content || str_starts_with($name, 'core/navigation') || !self::in_copy()) {
            return $content;
        }
        if (isset($attrs['tag']) && is_string($attrs['tag'])) {
            $content = self::retag($content, $name, $attrs['tag'], (array) $block['attrs']);
            if ('' === $attrs['tag'] && !isset($attrs['opens'])) {
                return $content;
            }
        }
        if (isset($attrs['rotate']['words']) && is_array($attrs['rotate']['words'])) {
            $content = self::rotate($content, (array) $attrs['rotate']);
        }
        $tags = new \WP_HTML_Tag_Processor($content);
        if (array_intersect_key($attrs, array_flip(self::CONTROLS)) && $tags->next_tag()) {
            self::wire($tags, $attrs);
            $tags = new \WP_HTML_Tag_Processor($tags->get_updated_html());
        }
        if ($tags->next_tag()) {
            self::carry($tags, $attrs);
        }
        return $tags->get_updated_html();
    }

    /**
     * Whether blocks are drawn for a copied page: the page itself (or its preview), or a copied page's blocks rendered
     * through the REST API. A page moved to another template keeps its blocks' `anypressAttrs`; they do nothing there.
     */
    public static function in_copy(): bool
    {
        if (CopiedSite::here()) {
            return true;
        }
        return function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request() && CopiedSite::is_copied(get_the_ID());
    }

    /** A group's markup without WordPress's own `wp-block-group` class on its outer tag. */
    public static function drop_group_class(string $content): string
    {
        $content = (string) preg_replace('/^(\s*<[a-z0-9]+\b[^>]*class="[^"]*?)\bwp-block-group\s?/', '$1', $content, 1);
        return (string) preg_replace('/^(\s*<[a-z0-9]+\b[^>]*?)\sclass=""/', '$1', $content, 1);
    }

    /** A block's markup with its outer tag back as the copied site has it ('' leaves a paragraph's words bare). */
    public static function retag(string $content, string $block, string $tag, array $attrs = []): string
    {
        if (('core/image' === $block && 'img' === $tag) || ('core/video' === $block && 'video' === $tag)) {
            return self::media($content, $block, $attrs);
        }
        $from = ['core/paragraph' => 'p', 'core/group' => '[a-z0-9]+'][$block] ?? null;
        if (null === $from || !preg_match('#^(\s*)<(' . $from . ')\b([^>]*)>(.*)</\2>(\s*)$#s', $content, $m)) {
            return $content;
        }
        if ('' === $tag) {
            return 'core/paragraph' === $block ? $m[1] . $m[4] . $m[5] : $content;
        }
        if (!in_array($tag, self::TAGS, true) || ('iframe' === $tag && !self::frame_source($attrs))) {
            return $content;
        }
        $outer = 'core/group' === $block ? (string) preg_replace('/(class="[^"]*?)\bwp-block-group\s?/', '$1', $m[3]) : $m[3];
        return $m[1] . '<' . $tag . $outer . '>' . $m[4] . '</' . $tag . '>' . $m[5];
    }

    /**
     * The page a copied frame shows (a booking calendar, a map), as the copied site embeds it: only a secure web address.
     */
    public static function frame_source(array $attrs): string
    {
        $src = (string) ($attrs['anypressAttrs']['src'] ?? '');
        return str_starts_with($src, 'https://') ? $src : '';
    }

    /** A picture or video without the block's <figure>, with the copied site's classes and its other cuts. */
    private static function media(string $content, string $block, array $attrs): string
    {
        if (!preg_match('#^\s*<figure\b[^>]*>\s*(<(?:img|video)\b.*?(?:/?>|</video>))\s*(?:<figcaption.*</figcaption>)?\s*</figure>\s*$#s', $content, $m)) {
            return $content;
        }
        $el = new \WP_HTML_Tag_Processor($m[1]);
        $el->next_tag();
        $class = trim((string) ($attrs['className'] ?? ''));
        if ('core/image' === $block && !empty($attrs['id'])) {
            // WordPress's own picture class, so it adds the sizes, lazy loading and screen-size versions.
            $class = trim($class . ' wp-image-' . (int) $attrs['id']);
        }
        '' !== $class ? $el->set_attribute('class', $class) : $el->remove_attribute('class');
        $html = $el->get_updated_html();
        $sources = (array) ($attrs['anypressAttrs']['sources'] ?? []);
        if (!$sources) {
            return $html;
        }
        $list = '';
        foreach ($sources as $s) {
            $media = !empty($s['media']) ? ' media="' . esc_attr((string) $s['media']) . '"' : '';
            $list .= 'core/video' === $block
                ? '<source src="' . esc_url((string) ($s['url'] ?? '')) . '"' . (!empty($s['type']) ? ' type="' . esc_attr((string) $s['type']) . '"' : '') . $media . '>'
                : '<source srcset="' . esc_url((string) ($s['url'] ?? '')) . '"' . $media . '>';
        }
        if ('core/video' === $block) {
            // The video's own sources (a phone cut and a desktop cut), in place of the one address.
            $html = (string) preg_replace('#\ssrc="[^"]*"#', '', $html, 1);
            return (string) preg_replace('#(<video\b[^>]*>)#', '$1' . $list, $html, 1);
        }
        // The picture's other cuts (one for phones, one for wider screens), as the copied site serves them.
        return '<picture>' . $list . $html . '</picture>';
    }

    /** Words that take turns in one place (a headline's rotating words), in the site's order and timing. */
    private static function rotate(string $content, array $r): string
    {
        $tags = new \WP_HTML_Tag_Processor($content);
        if (!$tags->next_tag()) {
            return $content;
        }
        $tags->set_attribute('data-wp-interactive', 'anypress/copy-rotate');
        $tags->set_attribute('data-wp-context', (string) wp_json_encode(['words' => array_values(array_map('strval', (array) $r['words'])), 'i' => 0, 'ms' => max(1000, (int) ($r['ms'] ?? 3000))]));
        $want = (string) ($r['className'] ?? '');
        while ($tags->next_tag()) {
            if ('' === $want || $want === (string) $tags->get_attribute('class')) {
                $tags->set_attribute('data-wp-text', 'state.word');
                $tags->set_attribute('data-wp-init', 'callbacks.start');
                break;
            }
        }
        wp_enqueue_script_module('anypress-copied-site');
        return $tags->get_updated_html();
    }

    /** Whether an attribute of the copied site is carried onto a block: plain ones, never this plugin's own directives. */
    public static function carried(string $name): bool
    {
        return (bool) preg_match(self::ATTRIBUTES, $name) && !preg_match(self::OWN_DATA, $name);
    }

    /** The copied site's plain attributes on the piece's outer tag. */
    private static function carry(\WP_HTML_Tag_Processor $tags, array $attrs): void
    {
        foreach ($attrs as $name => $value) {
            $name = (string) $name;
            if (is_array($value)) {
                continue;
            }
            if ('href' === $name) {
                $tags->set_attribute('href', esc_url((string) $value));
            } elseif ('src' === $name && 'IFRAME' === $tags->get_tag()) {
                $tags->set_attribute('src', esc_url(self::frame_source(['anypressAttrs' => ['src' => $value]])));
                $tags->set_attribute('loading', 'lazy');
            } elseif (self::carried($name)) {
                $tags->set_attribute($name, is_bool($value) ? $value : (string) $value);
            }
        }
    }

    /**
     * The copied site's controls on the Interactivity API: a part's states (tabs, switches, show more) and the buttons
     * that pick one, answers that open and close with their arrow, motion, and a window a link opens.
     */
    private static function wire(\WP_HTML_Tag_Processor $tags, array $a): void
    {
        self::wire_states($tags, $a);
        foreach (['expand', 'panel'] as $role) {
            if (isset($a[$role]['id'])) {
                self::wire_expand($tags, $role, (array) $a[$role]);
            }
        }
        // Motion as on the site: a piece that fades or slides in as it comes into view, a pinned scene and its moving pieces.
        foreach (['reveal' => 'callbacks.reveal', 'pin' => 'callbacks.pin', 'frames' => ''] as $kind => $init) {
            if (empty($a[$kind]) || !is_array($a[$kind])) {
                continue;
            }
            $tags->set_attribute('data-anypress-' . $kind, self::json($a[$kind]));
            if ('' !== $init) {
                if (null === $tags->get_attribute('data-wp-interactive')) {
                    $tags->set_attribute('data-wp-interactive', 'anypress/copy-motion');
                }
                // Three dashes: a named init beside any other (two would read as a suffix and be ignored).
                $tags->set_attribute('data-wp-init---' . $kind, 'anypress/copy-motion::' . $init);
            }
        }
        // A window the page opens (a course preview), and the link that opens it: the link still goes to its page without
        // scripts; with them it opens the window, as on the site.
        if (isset($a['dialog']['id'])) {
            $tags->set_attribute('id', sanitize_html_class((string) $a['dialog']['id']));
            $tags->set_attribute('data-anypress-window', (string) ($a['dialog']['group'] ?? ''));
        }
        if (isset($a['opens']['group'])) {
            if (null === $tags->get_attribute('data-wp-interactive')) {
                $tags->set_attribute('data-wp-interactive', 'anypress/copy-dialog');
            }
            $tags->set_attribute('data-wp-context---window', 'anypress/copy-dialog::' . self::json(['group' => (string) $a['opens']['group']]));
            $tags->set_attribute('data-wp-on--click', 'anypress/copy-dialog::actions.open');
        }
        if (!empty($a['icon'])) {
            $tags->set_attribute('data-wp-bind--src', 'state.icon');
            $tags->remove_attribute('srcset');
        }
        wp_enqueue_script_module('anypress-copied-site');
    }

    /** A part's states and the buttons or dropdown that pick one. */
    private static function wire_states(\WP_HTML_Tag_Processor $tags, array $a): void
    {
        if (isset($a['state']['group'])) {
            $st = ['group' => (string) $a['state']['group'], 'k' => (int) ($a['state']['k'] ?? 0), 'first' => (int) ($a['state']['first'] ?? 0)];
            $tags->set_attribute('data-wp-interactive', 'anypress/copy-switch');
            $tags->set_attribute('data-wp-context', self::json($st));
            $tags->set_attribute('data-wp-bind--hidden', '!state.shown');
            $tags->add_class('anypress-copy-state');
            if ($st['k'] !== $st['first']) {
                $tags->set_attribute('hidden', true);
            }
        }
        if (isset($a['pick']['pick'])) {
            $tags->set_attribute('data-wp-on--click', 'actions.pick');
            $ctx = ['pick' => (int) $a['pick']['pick']];
            if (isset($a['pick']['look']['group'])) {
                // A button outside the part it changes: its own look when chosen and when not.
                $l = (array) $a['pick']['look'];
                $ctx += ['group' => (string) $l['group'], 'first' => (int) ($l['first'] ?? 0), 'div' => max(1, (int) ($l['div'] ?? 1)), 'on' => (string) ($l['on'] ?? ''), 'off' => (string) ($l['off'] ?? '')];
                $tags->set_attribute('data-wp-interactive', 'anypress/copy-switch');
                $tags->set_attribute('data-wp-bind--class', 'state.cls');
                if (in_array($l['attr'] ?? '', ['aria-pressed', 'aria-selected'], true)) {
                    $tags->set_attribute('data-wp-bind--' . $l['attr'], 'state.picked');
                }
            }
            $tags->set_attribute('data-wp-context', self::json($ctx));
        }
        if (!empty($a['pick']['choose'])) {
            // A dropdown that picks a state (the course window's lessons on a phone): it shows the state on view and moves
            // to the one chosen.
            $tags->set_attribute('data-wp-on--change', 'actions.choose');
            $tags->set_attribute('data-wp-watch', 'callbacks.follow');
            $tags->set_attribute('data-wp-context', self::json(['div' => max(1, (int) ($a['pick']['div'] ?? 1))]));
        }
    }

    /** An answer's button (expand) or the answer itself (panel), open or shut as on the site. */
    private static function wire_expand(\WP_HTML_Tag_Processor $tags, string $role, array $e): void
    {
        $from = (int) ($e['from'] ?? 0);
        $ctx = ['id' => (string) $e['id'], 'from' => $from, 'first' => !empty($e['first'])];
        if ('expand' === $role) {
            $ctx += ['iconShut' => esc_url_raw((string) ($e['iconShut'] ?? '')), 'iconOpen' => esc_url_raw((string) ($e['iconOpen'] ?? ''))];
            $tags->set_attribute('data-wp-on--click', 'actions.toggle');
            $tags->set_attribute('data-wp-bind--aria-expanded', 'state.isOpen');
        } elseif ($from > 0) {
            // Shut as the page loads below the width it opens from, as on the site.
            $tags->add_class('anypress-copy-below-' . $from);
            $tags->set_attribute('data-wp-class--anypress-copy-below-' . $from, 'state.no');
            wp_add_inline_style('anypress-copied-site', '@media (max-width:' . ($from - 1) . 'px){.anypress-copy-below-' . $from . '{display:none!important}}');
            $tags->set_attribute('data-wp-class--anypress-copy-shut', '!state.isOpen');
        } else {
            $tags->set_attribute('data-wp-class--anypress-copy-shut', '!state.isOpen');
            if (empty($e['first'])) {
                $tags->add_class('anypress-copy-shut');
            }
        }
        $tags->set_attribute('data-wp-interactive', 'anypress/copy-expand');
        $tags->set_attribute('data-wp-context', self::json($ctx));
    }

    private static function json(array $value): string
    {
        return (string) wp_json_encode($value);
    }
}
