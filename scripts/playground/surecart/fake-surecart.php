<?php
/**
 * Test only: plays SureCart's API (https://api.surecart.com/v1) and the one Stripe call the SureCart switch makes,
 * inside WordPress, so the SureCart plugin and FluentCart run their own code against known data. fixtures.json holds
 * real SureCart responses (a test store's sample data, trimmed), plus a second subscription; its first subscription's
 * card is saved in Stripe as pm_test_saved_visa, which Stripe answers belongs to cus_test_saved.
 * Lists honour live_mode, status, archived, limit and page as SureCart does. Every call is counted in
 * surecart_test_calls; any request that writes is counted in surecart_test_writes.
 */

const SURECART_TEST_TOKEN = 'surecart-test-token';

function surecart_test_data(): array
{
    static $data = null;
    if ($data === null) {
        $data = json_decode((string) file_get_contents(__DIR__ . '/surecart-fixtures.json'), true);
    }

    return $data;
}

function surecart_test_flag($value): ?bool
{
    if ($value === null || $value === '') {
        return null;
    }

    return in_array(strtolower((string) $value), ['1', 'true'], true);
}

function surecart_test_json(int $status, $body): array
{
    return ['headers' => ['content-type' => 'application/json'], 'body' => (string) wp_json_encode($body), 'response' => ['code' => $status, 'message' => (string) $status], 'cookies' => [], 'filename' => null];
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    $host = (string) wp_parse_url($url, PHP_URL_HOST);
    if (!in_array($host, ['api.surecart.com', 'api.stripe.com'], true)) {
        return $pre;
    }
    update_option('surecart_test_calls', (int) get_option('surecart_test_calls', 0) + 1, false);
    $method = strtoupper((string) ($args['method'] ?? 'GET'));
    if ($method !== 'GET') {
        update_option('surecart_test_writes', (int) get_option('surecart_test_writes', 0) + 1, false);
    }
    $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
    $auth = (string) ($args['headers']['Authorization'] ?? '');

    if ($host === 'api.stripe.com') {
        if ($auth !== 'Bearer sk_test_surecart_switch') {
            return surecart_test_json(401, ['error' => ['message' => 'Invalid API Key provided.']]);
        }
        if ($path === 'v1/payment_methods/pm_test_saved_visa' && $method === 'GET') {
            return surecart_test_json(200, ['id' => 'pm_test_saved_visa', 'object' => 'payment_method', 'customer' => 'cus_test_saved', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2034]]);
        }

        return surecart_test_json(404, ['error' => ['message' => 'No such PaymentMethod.']]);
    }

    if ($auth !== 'Bearer ' . SURECART_TEST_TOKEN) {
        return surecart_test_json(403, ['code' => 'forbidden', 'message' => 'Not allowed.']);
    }
    $lists = ['v1/products' => 'products', 'v1/prices' => 'prices', 'v1/customers' => 'customers', 'v1/orders' => 'orders', 'v1/subscriptions' => 'subscriptions'];
    if ($method !== 'GET' || !isset($lists[$path])) {
        // Anything else the SureCart plugin asks (account, settings) gets an empty answer.
        return surecart_test_json(200, ['object' => 'list', 'pagination' => ['count' => 0, 'limit' => 20, 'page' => 1], 'data' => []]);
    }
    $items = surecart_test_data()[$lists[$path]];
    $live = surecart_test_flag($query['live_mode'] ?? null);
    $archived = surecart_test_flag($query['archived'] ?? null);
    $statuses = isset($query['status']) ? (array) $query['status'] : [];
    $items = array_values(array_filter($items, function ($item) use ($live, $archived, $statuses) {
        $item_live = (bool) ($item['live_mode'] ?? ($item['checkout']['live_mode'] ?? false));
        return ($live === null || $item_live === $live)
            && ($archived === null || (bool) ($item['archived'] ?? false) === $archived)
            && (!$statuses || in_array((string) ($item['status'] ?? ''), $statuses, true));
    }));
    $limit = max(1, (int) ($query['limit'] ?? 20));
    $page = max(1, (int) ($query['page'] ?? 1));

    return surecart_test_json(200, [
        'object' => 'list',
        'pagination' => ['count' => count($items), 'limit' => $limit, 'page' => $page, 'url' => '/' . $path],
        'data' => array_slice($items, ($page - 1) * $limit, $limit),
    ]);
}, 10, 3);
