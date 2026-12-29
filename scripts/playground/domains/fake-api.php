<?php
/**
 * Plugin Name: Fake AnyPress API (domains check)
 * Answers the AnyPress API's domain and invite routes for the domains check, and records what the Host plugin sent.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://api.example.test') !== 0) {
        return $pre;
    }
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    $calls = get_option('fake_api_calls', []);
    $calls[] = ['method' => $args['method'] ?? 'GET', 'url' => $url, 'body' => isset($args['body']) ? json_decode((string) $args['body'], true) : null];
    update_option('fake_api_calls', $calls, false);
    $body = new stdClass();
    if ($path === '/v1/tenants/domains/search') {
        $body = ['results' => [
            ['domainName' => 'mybakery.com', 'available' => true, 'priceCents' => 1500, 'renewalPriceCents' => 1700, 'reason' => null],
            ['domainName' => 'mybakery.shop', 'available' => true, 'priceCents' => 900, 'renewalPriceCents' => 4200, 'reason' => null],
            ['domainName' => 'mybakery.net', 'available' => false, 'priceCents' => null, 'renewalPriceCents' => null, 'reason' => 'This domain is taken'],
        ]];
    } elseif ($path === '/v1/tenants/domains/buy') {
        $body = ['domainName' => 'mybakery.com', 'status' => 'registering', 'paidBy' => 'storefront'];
    } elseif ($path === '/v1/tenants/domain-setup') {
        // mybakery.org: DNS at Wix, still pointing at the old site. ready.example: already pointing here.
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $ready = ($query['domainName'] ?? '') === 'ready.example';
        $body = [
            'domainName' => $query['domainName'] ?? '',
            'records' => [['type' => 'A', 'name' => '@', 'host' => $query['domainName'] ?? '', 'value' => '203.0.113.10']],
            'currentAddresses' => $ready ? ['203.0.113.10'] : ['185.230.63.107'],
            'pointsHere' => $ready,
            'connect' => null,
            'dnsHost' => ['name' => 'Wix', 'nameservers' => ['ns1.wix.com', 'ns2.wix.com']],
        ];
    } elseif ($path === '/v1/tenants/invite') {
        // taken@anypress.example already has a login on the website.
        $sent = json_decode((string) ($args['body'] ?? ''), true) ?: [];
        if (($sent['email'] ?? '') === 'taken@anypress.example') {
            return ['headers' => [], 'body' => wp_json_encode(['statusCode' => 409, 'message' => 'That email already has a login on this website.']), 'response' => ['code' => 409, 'message' => 'Conflict'], 'cookies' => [], 'filename' => null];
        }
        // nomail@anypress.example gets a login, but the website could not send the email.
        $body = ['id' => 7, 'login' => 'ana', 'name' => $sent['name'] ?? '', 'email' => $sent['email'] ?? '', 'role' => $sent['role'] ?? '', 'emailed' => ($sent['email'] ?? '') !== 'nomail@anypress.example'];
    } elseif ($path === '/v1/tenants/launch-check') {
        // The launch check of ready.example: run, one form to fix; "Check again" starts it over.
        $again = ($args['method'] ?? 'GET') === 'POST' || get_option('fake_launch_again');
        if (($args['method'] ?? 'GET') === 'POST') {
            update_option('fake_launch_again', 1, false);
        }
        $body = ['launchCheck' => [
            'domainName' => 'ready.example',
            'status' => $again ? 'waiting' : 'done',
            'checkedAt' => $again ? null : '2026-12-29T20:00:00.000Z',
            'items' => $again ? [] : [
                ['id' => 'https', 'title' => 'Secure address', 'status' => 'pass', 'detail' => 'Your website opens securely at https://ready.example/'],
                ['id' => 'http-redirect', 'title' => 'http:// sends visitors to https://', 'status' => 'pass', 'detail' => 'Visitors who type http://ready.example are sent to the secure address.'],
                ['id' => 'old-address', 'title' => 'Old address sends visitors to the new one', 'status' => 'warn', 'detail' => 'bakery.stores.example does not send visitors on to ready.example. Links you shared with the old address may not reach the new one: write to support.'],
                ['id' => 'search', 'title' => 'Search engines can list your pages', 'status' => 'pass', 'detail' => 'Search engines may list your home page and the 4 other published pages.'],
                ['id' => 'form-3', 'title' => 'Form: Contact', 'status' => 'fail', 'detail' => 'The test entry was saved but no FluentCRM contact was made. Check the form\'s FluentCRM feed.'],
                ['id' => 'form-4', 'title' => 'Form: Newsletter', 'status' => 'pass', 'detail' => 'A test entry arrived and reached FluentCRM.'],
                ['id' => 'email', 'title' => 'Email from your website', 'status' => 'pass', 'detail' => 'This email is the test.'],
            ],
            'emailedTo' => $again ? null : 'owner@anypress.example',
        ]];
    } elseif ($path === '/v1/tenants/domains/bought/renew') {
        $body = ['domainName' => 'mybakery.com', 'status' => 'active'];
    }
    return ['headers' => [], 'body' => wp_json_encode($body), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);

// SQLite has no MySQL locks; FluentCart's rate limiter takes one per instant checkout. Playground only.
if (isset($GLOBALS['wpdb']) && method_exists($GLOBALS['wpdb'], 'get_driver')) {
    $pdo = $GLOBALS['wpdb']->get_driver()->get_connection()->get_pdo();
    $pdo->sqliteCreateFunction('GET_LOCK', static fn ($name, $timeout) => 1, 2);
    $pdo->sqliteCreateFunction('RELEASE_LOCK', static fn ($name) => 1, 1);
}
