<?php

declare(strict_types=1);

/*
 * Minimal WordPress, WooCommerce and Action Scheduler stubs for the unit tests.
 * State lives in Tassi\WooCommerce\Tests\Support\Wp.
 */

use Tassi\WooCommerce\Tests\Support\Wp;

defined('MINUTE_IN_SECONDS') || define('MINUTE_IN_SECONDS', 60);
defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
defined('TASSI_WC_VERSION') || define('TASSI_WC_VERSION', '0.0.0-test');
defined('TASSI_API_KEY') || define('TASSI_API_KEY', 'tassi_sec_unit_tests');

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function _n(string $single, string $plural, int $number, string $domain = 'default'): string
{
    return $number === 1 ? $single : $plural;
}

function get_option(string $name, mixed $default = false): mixed
{
    return Wp::$options[$name] ?? $default;
}

function update_option(string $name, mixed $value, mixed $autoload = null): bool
{
    Wp::$options[$name] = $value;

    return true;
}

function delete_option(string $name): bool
{
    unset(Wp::$options[$name]);

    return true;
}

function get_transient(string $key): mixed
{
    return Wp::$transients[$key] ?? false;
}

function set_transient(string $key, mixed $value, int $ttl = 0): bool
{
    Wp::$transients[$key] = $value;

    return true;
}

function delete_transient(string $key): bool
{
    unset(Wp::$transients[$key]);

    return true;
}

function home_url(): string
{
    return 'https://shop.test';
}

function rest_url(string $path = ''): string
{
    return 'https://shop.test/wp-json/' . ltrim($path, '/');
}

function get_bloginfo(string $show = ''): string
{
    return '6.8';
}

function wp_salt(string $scheme = 'auth'): string
{
    return 'unit-test-salt';
}

function absint(mixed $value): int
{
    return abs((int) $value);
}

function wp_strip_all_tags(string $text): string
{
    return strip_tags($text);
}

function wc_get_logger(): object
{
    return new class () {
        /** @param array<string,mixed> $context */
        public function log(string $level, string $message, array $context = []): void
        {
            Wp::$logs[] = ['level' => $level, 'message' => $message];
        }
    };
}

function wc_get_order(mixed $id): \WC_Order|false
{
    return Wp::$orders[(int) $id] ?? false;
}

function wc_get_orders(array $args): array
{
    Wp::$orderQueries[] = $args;

    return Wp::$queryResult;
}

function wc_format_localized_price(string $price): string
{
    return $price;
}

function wc_get_weight(float $weight, string $unit): float
{
    return $weight;
}

/** @param array<mixed> $args */
function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int
{
    if (Wp::$enqueueFails) {
        return 0;
    }
    Wp::$actions[] = ['hook' => $hook, 'args' => $args, 'time' => time()];

    return count(Wp::$actions);
}

/** @param array<mixed> $args */
function as_schedule_single_action(int $timestamp, string $hook, array $args = [], string $group = ''): int
{
    Wp::$actions[] = ['hook' => $hook, 'args' => $args, 'time' => $timestamp];

    return count(Wp::$actions);
}

function as_has_scheduled_action(string $hook, ?array $args = null, string $group = ''): bool
{
    return false;
}

/**
 * @param array<string,mixed> $args
 * @return array<string,mixed>|\WP_Error
 */
function wp_remote_request(string $url, array $args = []): array|\WP_Error
{
    $body = (string) ($args['body'] ?? '');
    Wp::$requests[] = [
        'method' => (string) ($args['method'] ?? 'GET'),
        'url' => $url,
        'headers' => (array) ($args['headers'] ?? []),
        'body' => $body === '' ? null : json_decode($body, true),
    ];
    $response = array_shift(Wp::$responses);
    if ($response === null) {
        throw new \LogicException('Unexpected HTTP call: ' . ($args['method'] ?? 'GET') . ' ' . $url);
    }
    if ($response instanceof \WP_Error) {
        return $response;
    }

    return ['response' => ['code' => $response['status']], 'headers' => ['content-type' => 'application/json'], 'body' => $response['body']];
}

function is_wp_error(mixed $thing): bool
{
    return $thing instanceof \WP_Error;
}

/** @param array<string,mixed> $response */
function wp_remote_retrieve_response_code(array $response): int
{
    return (int) $response['response']['code'];
}

/**
 * @param array<string,mixed> $response
 * @return array<string,string>
 */
function wp_remote_retrieve_headers(array $response): array
{
    return $response['headers'];
}

/** @param array<string,mixed> $response */
function wp_remote_retrieve_body(array $response): string
{
    return (string) $response['body'];
}
