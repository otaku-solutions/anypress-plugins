<?php

namespace AnyPressClient\Copy;

/**
 * A copied website's menus, built as WordPress menus (core/navigation) and drawn as the copied site draws them: on a
 * wide screen its row of items and dropdown panels, on a phone its menu button and the panel it opens. Only menus
 * whose block carries `anypressAttrs` change.
 */
class CopiedMenus
{
    public function __construct()
    {
        add_filter('render_block_core/navigation-link', [$this, 'link'], 10, 2);
        add_filter('render_block_core/navigation-submenu', [$this, 'submenu'], 10, 2);
        add_filter('render_block_core/navigation', [$this, 'menu'], 10, 2);
        // WordPress's own menu adds its directives to every dropdown button after the dropdowns are drawn; the copied
        // phone menu's buttons get the copied menu's own back (one dropdown open at a time, all shut as the menu opens).
        add_filter('render_block_core/navigation', [$this, 'own_buttons'], 20);
    }

    /** A copied menu's link: the copied site's classes on the link, its words and its description. */
    public function link(string $html, array $block): string
    {
        $a = $block['attrs']['anypressAttrs'] ?? null;
        if (!is_array($a)) {
            return $html;
        }
        $html = self::add_class($html, 'wp-block-navigation-item__content', (string) ($a['aClass'] ?? ''));
        $html = self::add_class($html, 'wp-block-navigation-item__label', (string) ($a['labelClass'] ?? ''));
        return self::add_class($html, 'wp-block-navigation-item__description', (string) ($a['descClass'] ?? ''));
    }

    /**
     * A copied menu's dropdown. On a wide screen: its own button (its words and mark, such as "▾") opens a panel with
     * the copied site's box, heading and links. In the phone menu: the button with its arrow picture, and its list.
     */
    public function submenu(string $html, array $block): string
    {
        $a = $block['attrs']['anypressAttrs'] ?? null;
        if (!is_array($a)) {
            return $html;
        }
        $own = trim((string) ($block['attrs']['className'] ?? ''));
        if ('' !== $own) {
            // The dropdown's classes belong on its item, not on its list too.
            $html = (string) preg_replace_callback('#(<ul\b[^>]*class=")([^"]*wp-block-navigation__submenu-container[^"]*)"#', static fn ($m) => $m[1] . trim(str_replace(' ' . $own . ' ', ' ', ' ' . $m[2] . ' ')) . '"', $html, 1);
        }
        return !empty($a['chevron']) ? self::phone_submenu($html, $a, (string) ($block['attrs']['label'] ?? '')) : self::wide_submenu($html, $a, (string) ($block['attrs']['label'] ?? ''));
    }

    private static function phone_submenu(string $html, array $a, string $label): string
    {
        $c = (array) $a['chevron'];
        $img = self::picture($c);
        $html = (string) preg_replace('#(<button\b[^>]*wp-block-navigation-submenu__toggle[^>]*>\s*<span class="wp-block-navigation-item__label">[^<]*</span>)#', '$1' . $img, $html, 1);
        $html = (string) preg_replace('#<span class="wp-block-navigation__submenu-icon">.*?</span>#s', '', $html, 1);
        $html = self::add_class($html, 'wp-block-navigation-submenu__toggle', (string) ($a['buttonClass'] ?? ''));
        // Its button opens and closes it through the copied menu's own script (one dropdown open at a time).
        $p = new \WP_HTML_Tag_Processor($html);
        while ($p->next_tag(['tag_name' => 'button'])) {
            if ($p->has_class('wp-block-navigation-submenu__toggle')) {
                $p->set_attribute('data-wp-context', 'anypress/copy-nav::' . wp_json_encode(['id' => sanitize_title($label)]));
                self::own_button($p);
                $p->set_attribute('data-anypress-nav', '1');
                $p->remove_attribute('aria-label');
                break;
            }
        }
        wp_enqueue_script_module('anypress-copied-site');
        return self::add_class($p->get_updated_html(), 'wp-block-navigation__submenu-container', (string) ($a['outerClass'] ?? ''));
    }

    private static function wide_submenu(string $html, array $a, string $label): string
    {
        // One button with the words, in place of WordPress's link and arrow button.
        $html = (string) preg_replace('#^(\s*<li\b[^>]*>)\s*<a class="wp-block-navigation-item__content"(?![^>]*\shref=)[^>]*>.*?</a>#s', '$1', $html, 1);
        $html = (string) preg_replace_callback('#<button\b([^>]*)>\s*<svg.*?</svg>\s*</button>#s', static function ($m) use ($a, $label) {
            $attrs = preg_replace('#\s(?:class|aria-label)="[^"]*"#', '', $m[1]);
            return '<button' . $attrs . ' class="wp-block-navigation-submenu__toggle ' . esc_attr((string) ($a['buttonClass'] ?? '')) . '">' . esc_html($label) . esc_html((string) ($a['after'] ?? '')) . '</button>';
        }, $html, 1);
        $html = self::add_class($html, 'wp-block-navigation__submenu-container', (string) ($a['outerClass'] ?? ''));
        $h = (array) ($a['heading'] ?? []);
        $tag = preg_match('/^(p|span|div|h[2-6])$/', (string) ($h['tag'] ?? '')) ? (string) $h['tag'] : 'p';
        $open = '<li class="anypress-copy-nav__box"><div class="' . esc_attr((string) ($a['boxClass'] ?? '')) . '">'
            . (!empty($h['text']) ? '<' . $tag . ' class="' . esc_attr((string) ($h['className'] ?? '')) . '">' . esc_html((string) $h['text']) . '</' . $tag . '>' : '')
            . '<ul class="anypress-copy-nav__items">';
        $html = (string) preg_replace('#(<ul\b[^>]*wp-block-navigation__submenu-container[^>]*>)#', '$1' . $open, $html, 1);
        return (string) preg_replace('#</ul>(\s*</li>\s*)$#', '</ul></div></li></ul>$1', $html, 1);
    }

    /**
     * A copied menu: on a wide screen the copied site's row of items; on a phone its menu button and the panel it opens
     * (a top row with the site's name and close button, the items, and what follows them).
     */
    public function menu(string $html, array $block): string
    {
        $a = $block['attrs']['anypressAttrs'] ?? null;
        if (!is_array($a)) {
            return $html;
        }
        $which = 'phone' === ($a['menu'] ?? '') ? 'phone' : 'desktop';
        $p = new \WP_HTML_Tag_Processor($html);
        if ($p->next_tag(['tag_name' => 'nav'])) {
            $p->add_class('anypress-copy-nav');
            $p->add_class('anypress-copy-nav--' . $which);
            foreach ('desktop' === $which ? CopiedSite::classes((string) ($a['navClass'] ?? '')) : [] as $c) {
                $p->add_class($c);
            }
            $p->set_attribute('aria-label', (string) ($a['label'] ?? $a['navLabel'] ?? __('Menu', 'anypress-client')));
            $html = $p->get_updated_html();
        }
        if ('desktop' === $which) {
            return self::add_class($html, 'wp-block-navigation__container', (string) ($a['navClass'] ?? ''), 'ul');
        }
        $open = (array) ($a['openButton'] ?? []);
        $html = (string) preg_replace_callback('#(<button\b[^>]*wp-block-navigation__responsive-container-open[^>]*>)\s*<svg.*?</svg>#s', static fn ($m) => $m[1] . wp_kses_post((string) ($open['html'] ?? '')), $html, 1);
        $html = self::add_class($html, 'wp-block-navigation__responsive-container-open', (string) ($open['className'] ?? ''), 'button');
        $html = self::add_class($html, 'wp-block-navigation__responsive-dialog', (string) ($a['dialogClass'] ?? ''), 'div');
        // The close button moves into the copied top row, beside the site's name, with the copied site's picture.
        $close = (array) ($a['close'] ?? []);
        $closeHtml = '';
        if (preg_match('#<button\b[^>]*wp-block-navigation__responsive-container-close[^>]*>.*?</button>#s', $html, $m)) {
            $closeHtml = $m[0];
            $html = str_replace($m[0], '', $html);
            if (!empty($close['img']['src'])) {
                $closeHtml = (string) preg_replace('#<svg.*?</svg>#s', self::picture((array) $close['img']), $closeHtml, 1);
            }
            $closeHtml = self::add_class($closeHtml, 'wp-block-navigation__responsive-container-close', (string) ($close['className'] ?? ''), 'button');
        }
        $row = (array) ($a['row'] ?? []);
        $brand = (array) ($row['brand'] ?? []);
        $top = '<div class="' . esc_attr((string) ($row['className'] ?? '')) . '">'
            . (!empty($brand['text']) ? '<a class="' . esc_attr((string) ($brand['className'] ?? '')) . '" href="' . esc_url((string) ($brand['url'] ?? home_url('/'))) . '">' . esc_html((string) $brand['text']) . '</a>' : '')
            . $closeHtml . '</div>';
        $html = (string) preg_replace('#(<div\b[^>]*wp-block-navigation__responsive-dialog[^>]*>)#', '$1' . $top, $html, 1);
        // The list sits in the copied wrapper, followed by what came after it in the copied panel.
        $html = self::add_class($html, 'wp-block-navigation__container', (string) ($a['ulClass'] ?? ''), 'ul');
        $html = (string) preg_replace('#(<ul\b[^>]*wp-block-navigation__container)#', '<div class="' . esc_attr((string) ($a['navClass'] ?? '')) . '">$1', $html, 1);
        $end = strrpos($html, '</ul>');
        if (false !== $end) {
            $html = substr($html, 0, $end + 5) . '</div>' . wp_kses_post((string) ($a['after'] ?? '')) . substr($html, $end + 5);
        }
        return $html;
    }

    /** The phone menu's dropdown buttons keep the copied menu's own directives (see the constructor). */
    public function own_buttons(string $html): string
    {
        if (!str_contains($html, 'data-anypress-nav')) {
            return $html;
        }
        $p = new \WP_HTML_Tag_Processor($html);
        while ($p->next_tag(['tag_name' => 'button'])) {
            if (null !== $p->get_attribute('data-anypress-nav')) {
                self::own_button($p);
                $p->remove_attribute('data-anypress-nav');
            }
        }
        return $p->get_updated_html();
    }

    private static function own_button(\WP_HTML_Tag_Processor $p): void
    {
        $p->set_attribute('data-wp-on--click', 'anypress/copy-nav::actions.toggle');
        $p->set_attribute('data-wp-bind--aria-expanded', 'anypress/copy-nav::state.isOpen');
        $p->set_attribute('aria-expanded', 'false');
    }

    /** A small picture (an arrow, a close mark) as the copied site draws it. */
    private static function picture(array $i): string
    {
        return '<img alt="" src="' . esc_url((string) ($i['src'] ?? '')) . '" class="' . esc_attr((string) ($i['className'] ?? '')) . '" width="' . (int) ($i['width'] ?? 0) . '" height="' . (int) ($i['height'] ?? 0) . '">';
    }

    /** Adds classes (a space-separated list) to the first tag of a piece of markup that has the given class. */
    public static function add_class(string $html, string $has, string $classes, string $tag = ''): string
    {
        $add = CopiedSite::classes($classes);
        if (!$add) {
            return $html;
        }
        $p = new \WP_HTML_Tag_Processor($html);
        while ($p->next_tag($tag ? ['tag_name' => $tag] : [])) {
            if ('' === $has || $p->has_class($has)) {
                foreach ($add as $c) {
                    $p->add_class($c);
                }
                return $p->get_updated_html();
            }
        }
        return $html;
    }
}
