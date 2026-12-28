<?php

namespace HeadlessFluentCart;

/**
 * Settings, Headless FluentCart: which outside sites may call it from a browser, and where order webhooks go.
 */
final class Settings
{
    public const OPTION = 'headless_fluentcart';
    private const PAGE = 'headless-fluentcart';
    private const GROUP = 'headless_fluentcart';

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'registerSetting']);
        add_action('admin_menu', [self::class, 'addPage']);
    }

    /**
     * @return array{allowed_origins: list<string>, webhook_url: string, webhook_secret: string}
     */
    public static function get(): array
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $origins = isset($saved['allowed_origins']) && is_array($saved['allowed_origins'])
            ? array_values(array_filter($saved['allowed_origins'], 'is_string'))
            : [];
        return [
            'allowed_origins' => $origins,
            'webhook_url'     => isset($saved['webhook_url']) && is_string($saved['webhook_url']) ? $saved['webhook_url'] : '',
            'webhook_secret'  => isset($saved['webhook_secret']) && is_string($saved['webhook_secret']) ? $saved['webhook_secret'] : '',
        ];
    }

    /**
     * @return list<string>
     */
    public static function allowedOrigins(): array
    {
        return self::get()['allowed_origins'];
    }

    public static function registerSetting(): void
    {
        register_setting(self::GROUP, self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'default'           => [],
            'show_in_rest'      => false,
        ]);
    }

    /**
     * @param mixed $input
     * @return array{allowed_origins: list<string>, webhook_url: string, webhook_secret: string}
     */
    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $current = self::get();

        // The form sends a text box; WordPress sanitizes a first save twice, so the second pass gets the list back.
        $origins = $current['allowed_origins'];
        if (isset($input['allowed_origins']) && is_string($input['allowed_origins'])) {
            $origins = Origins::parse(sanitize_textarea_field(wp_unslash($input['allowed_origins'])));
        } elseif (isset($input['allowed_origins']) && is_array($input['allowed_origins'])) {
            $origins = Origins::parse(implode("\n", array_filter($input['allowed_origins'], 'is_string')));
        }

        $url = isset($input['webhook_url']) && is_string($input['webhook_url'])
            ? esc_url_raw(trim(wp_unslash($input['webhook_url'])), ['https'])
            : $current['webhook_url'];

        $secret = $current['webhook_secret'];
        if ($secret === '' || !empty($input['new_secret'])) {
            $secret = wp_generate_password(48, false);
        }

        return [
            'allowed_origins' => $origins,
            'webhook_url'     => $url,
            'webhook_secret'  => $secret,
        ];
    }

    public static function addPage(): void
    {
        add_options_page(
            __('Headless FluentCart', 'headless-fluentcart'),
            __('Headless FluentCart', 'headless-fluentcart'),
            'manage_options',
            self::PAGE,
            [self::class, 'renderPage']
        );
    }

    public static function renderPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = self::get();
        $name = self::OPTION;
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Headless FluentCart', 'headless-fluentcart'); ?></h1>
            <p>
                <?php esc_html_e('Your shop\'s routes start at:', 'headless-fluentcart'); ?>
                <code><?php echo esc_html(rest_url(Plugin::REST_NAMESPACE)); ?></code>
            </p>
            <form method="post" action="options.php">
                <?php settings_fields(self::GROUP); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="store-api-origins"><?php esc_html_e('Allowed Sites', 'headless-fluentcart'); ?></label></th>
                        <td>
                            <textarea id="store-api-origins" class="large-text code" rows="4" name="<?php echo esc_attr($name); ?>[allowed_origins]"><?php echo esc_textarea(implode("\n", $settings['allowed_origins'])); ?></textarea>
                            <p class="description"><?php esc_html_e('One address per line, like https://shop.example.com. Browsers on other sites are turned away. Only https, apart from localhost.', 'headless-fluentcart'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="store-api-webhook"><?php esc_html_e('Order Webhook Address', 'headless-fluentcart'); ?></label></th>
                        <td>
                            <input id="store-api-webhook" type="url" class="regular-text code" name="<?php echo esc_attr($name); ?>[webhook_url]" value="<?php echo esc_attr($settings['webhook_url']); ?>" placeholder="https://shop.example.com/api/fluentcart">
                            <p class="description"><?php esc_html_e('Where to tell your site about new, paid, refunded and cancelled orders and subscription changes, as signed JSON. Leave it empty to send nothing.', 'headless-fluentcart'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Webhook Secret', 'headless-fluentcart'); ?></th>
                        <td>
                            <code><?php echo esc_html($settings['webhook_secret'] !== '' ? $settings['webhook_secret'] : __('Made when you save', 'headless-fluentcart')); ?></code>
                            <p>
                                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[new_secret]" value="1"> <?php esc_html_e('Make a new secret when I save', 'headless-fluentcart'); ?></label>
                            </p>
                            <p class="description"><?php esc_html_e('Your site uses this to check that each webhook really came from this shop.', 'headless-fluentcart'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
