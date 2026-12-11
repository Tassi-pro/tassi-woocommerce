<?php

declare(strict_types=1);

/*
 * Unit tests run without WordPress and without network: tests/Support stubs the few
 * WordPress and WooCommerce functions and classes the plugin calls, and answers the
 * HTTP requests of tassi-php from a queue (Tests\Support\Wp::respond()).
 */
require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Support/functions.php';
require __DIR__ . '/Support/classes.php';
