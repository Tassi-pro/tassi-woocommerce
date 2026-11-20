<?php

declare(strict_types=1);

/*
 * Tests unitaires sans WordPress ni réseau : seules les classes « pures » du plugin sont testées.
 * Quelques fonctions WordPress triviales sont simulées ici.
 */
require dirname(__DIR__) . '/vendor/autoload.php';

defined('MINUTE_IN_SECONDS') || define('MINUTE_IN_SECONDS', 60);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}
