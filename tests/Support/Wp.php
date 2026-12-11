<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Support;

/**
 * In-memory state behind the WordPress stubs of tests/Support/functions.php.
 * HTTP calls made by tassi-php go through wp_remote_request(), answered from a queue.
 */
final class Wp
{
    /** @var array<string,mixed> */
    public static array $options = [];
    /** @var array<string,mixed> */
    public static array $transients = [];
    /** @var list<array{hook:string,args:array<mixed>,time:int}> */
    public static array $actions = [];
    /** @var list<array{status:int,body:string}|\WP_Error> */
    public static array $responses = [];
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:array<mixed>|null}> */
    public static array $requests = [];
    /** @var list<array{level:string,message:string}> */
    public static array $logs = [];
    /** @var array<int,\WC_Order> */
    public static array $orders = [];
    public static bool $enqueueFails = false;
    /** @var list<array<string,mixed>> Arguments of each wc_get_orders() call. */
    public static array $orderQueries = [];
    /** @var list<\WC_Order> Answer of wc_get_orders(). */
    public static array $queryResult = [];

    public static function reset(): void
    {
        self::$options = [];
        self::$transients = [];
        self::$actions = [];
        self::$responses = [];
        self::$requests = [];
        self::$logs = [];
        self::$orders = [];
        self::$enqueueFails = false;
        self::$orderQueries = [];
        self::$queryResult = [];
    }

    /** @param array<mixed> $body */
    public static function respond(int $status, array $body = []): void
    {
        self::$responses[] = ['status' => $status, 'body' => $body === [] ? '' : (string) json_encode($body)];
    }

    /** "POST /shipments/501/cancel" for each request sent, in order. */
    public static function calls(): array
    {
        return array_map(
            static fn (array $r): string => $r['method'] . ' ' . (string) parse_url($r['url'], PHP_URL_PATH),
            self::$requests,
        );
    }
}
