<?php

namespace AnyPressClient\Copy;

/**
 * A copied menu's items as the blocks of a WordPress menu: links (core/navigation-link) and dropdowns
 * (core/navigation-submenu), each with the copied site's classes in `anypressAttrs` for CopiedMenus.
 */
class CopyMenuItems
{
    /** @param array $media old address => ['id', 'url'] (a dropdown's arrow picture moves to its Media Library copy). */
    public static function blocks(array $items, array $media): array
    {
        $out = [];
        foreach ($items as $i) {
            $i = (array) $i;
            if ('submenu' !== ($i['type'] ?? '')) {
                $out[] = self::link($i);
                continue;
            }
            $children = array_map([self::class, 'link'], array_map(static fn ($c) => (array) $c, (array) ($i['children'] ?? [])));
            $chevron = isset($i['chevron']) ? (array) $i['chevron'] : null;
            if ($chevron && isset($chevron['src'])) {
                $chevron['src'] = $media[$chevron['src']]['url'] ?? $chevron['src'];
            }
            $out[] = [
                'blockName' => 'core/navigation-submenu',
                'attrs' => array_filter([
                    'label' => (string) ($i['label'] ?? ''),
                    'url' => '',
                    'kind' => 'custom',
                    'type' => 'custom',
                    'className' => (string) ($i['liClass'] ?? ''),
                    'anypressAttrs' => array_filter(['buttonClass' => $i['buttonClass'] ?? '', 'after' => $i['after'] ?? '', 'outerClass' => $i['outerClass'] ?? '', 'boxClass' => $i['boxClass'] ?? '', 'heading' => $i['heading'] ?? null, 'chevron' => $chevron]),
                ]),
                'innerBlocks' => $children,
                'innerHTML' => '',
                'innerContent' => array_fill(0, count($children), null),
            ];
        }
        return $out;
    }

    private static function link(array $i): array
    {
        $attrs = array_filter([
            'label' => (string) ($i['label'] ?? ''),
            'url' => (string) ($i['url'] ?? ''),
            'kind' => 'custom',
            'type' => 'custom',
            'isTopLevelLink' => true,
            'description' => (string) ($i['description'] ?? ''),
            'opensInNewTab' => !empty($i['newTab']),
            'rel' => (string) ($i['rel'] ?? ''),
            'className' => (string) ($i['liClass'] ?? ''),
            'anypressAttrs' => array_filter(['aClass' => $i['aClass'] ?? '', 'labelClass' => $i['labelClass'] ?? '', 'descClass' => $i['descClass'] ?? '']),
        ]);
        return ['blockName' => 'core/navigation-link', 'attrs' => $attrs, 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
    }
}
