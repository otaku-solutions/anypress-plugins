<?php
/**
 * Constants WordPress defines at run time, for PHPStan.
 */
defined('ABSPATH') || define('ABSPATH', '/tmp/wordpress/');
defined('WPINC') || define('WPINC', 'wp-includes');
defined('WP_CONTENT_DIR') || define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
defined('WP_PLUGIN_DIR') || define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
defined('DB_NAME') || define('DB_NAME', 'wordpress');
defined('DB_USER') || define('DB_USER', 'wordpress');
defined('DB_PASSWORD') || define('DB_PASSWORD', '');
defined('DB_HOST') || define('DB_HOST', 'localhost');
