<?php

namespace HeadlessFluentCart\Customer;

use WP_REST_Request;

/**
 * Runs one of FluentCart's own REST routes inside this request and hands back its answer. Some of FluentCart's
 * subscription code answers with wp_send_json() and ends the request; while it runs, that answer is caught here
 * instead, so this plugin's route can answer with it (and with its own headers).
 */
final class FluentCartCall
{
    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: array<string, mixed>} The HTTP status and the answer.
     */
    public static function run(string $method, string $route, array $params = []): array
    {
        $request = new WP_REST_Request($method, '/fluent-cart/v2' . $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        $doingAjax = static fn () => true;
        // Stands in for wp_die() while FluentCart's code runs: stops it without ending the request.
        $stopped = false;
        $stop = static function () use (&$stopped): void {
            $stopped = true;
            throw new Stopped();
        };
        $handler = static fn () => $stop;
        add_filter('wp_doing_ajax', $doingAjax, PHP_INT_MAX);
        add_filter('wp_die_ajax_handler', $handler, PHP_INT_MAX);
        $level = ob_get_level();
        ob_start();
        $before = http_response_code();
        try {
            try {
                $response = rest_ensure_response(rest_do_request($request));
            } catch (Stopped) {
                $response = null;
            }
            $sent = (string) ob_get_clean();
            if ($stopped || !$response) {
                // FluentCart answered with wp_send_json(): its answer is what it printed. (FluentCart's router
                // catches the stop and makes an error of it, which is not the answer.)
                $status = (int) http_response_code();
                if ($before !== false) {
                    http_response_code((int) $before);
                }
                $data = json_decode($sent, true);
                return [$status ?: 200, is_array($data) ? $data : []];
            }
            $data = $response->get_data();
            return [$response->get_status(), is_array($data) ? $data : []];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            remove_filter('wp_doing_ajax', $doingAjax, PHP_INT_MAX);
            remove_filter('wp_die_ajax_handler', $handler, PHP_INT_MAX);
        }
    }
}
