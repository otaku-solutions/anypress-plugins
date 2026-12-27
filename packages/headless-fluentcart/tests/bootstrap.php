<?php

// Unit tests run without WordPress or FluentCart.
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

// WordPress's wrapper, as it behaves on PHP 8.1+.
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        return parse_url($url, $component);
    }
}

// Stand-ins for the WordPress cleaners the unit tests touch.
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($value)
    {
        return (string) $value;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value)
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));
    }
}
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($value)
    {
        return trim(strip_tags((string) $value));
    }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email($value)
    {
        return trim((string) $value);
    }
}

if (!class_exists('WP_REST_Request')) {
    // Just enough of WordPress's request for the route checks.
    class WP_REST_Request
    {
        private string $route;

        public function __construct(string $method = '', string $route = '')
        {
            $this->route = $route;
        }

        public function get_route(): string
        {
            return $this->route;
        }
    }
}

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}
