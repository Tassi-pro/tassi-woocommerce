<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Webhook;

/**
 * Vérification de l'en-tête Tassi-Signature (https://docs.tassi.pro/fr/webhooks/signatures).
 *
 * En-tête : « t=<horodatage>,v1=<hmac> ». Chaîne signée : « <t>.<corps brut> »,
 * HMAC-SHA256 en hexadécimal, comparé en temps constant, horodatage à ±300 s.
 * PHP pur (aucune fonction WordPress) : testable sans WordPress.
 */
final class WebhookSignature
{
    public const TOLERANCE = 300;

    /**
     * @param string            $rawBody Octets reçus, jamais décodés puis réencodés.
     * @param list<string>|string $secrets Un secret, ou plusieurs pendant une rotation.
     * @param int|null          $now     Heure courante (null = time()), pour les tests.
     */
    public static function verify(string $rawBody, ?string $header, array|string $secrets, ?int $now = null, int $tolerance = self::TOLERANCE): bool
    {
        $parsed = self::parseHeader((string) $header);
        if ($parsed === null) {
            return false;
        }
        [$timestamp, $signatures] = $parsed;

        if (abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        foreach ((array) $secrets as $secret) {
            if ($secret === '') {
                continue;
            }
            $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Calcule l'en-tête pour un corps donné (tests et simulation d'envoi). */
    public static function sign(string $rawBody, string $secret, int $timestamp): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret));
    }

    /**
     * @return array{0:int,1:list<string>}|null
     */
    private static function parseHeader(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            [$key, $value] = $pair;
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[0-9a-f]{64}$/', $value)) {
                $signatures[] = $value;
            }
        }

        return $timestamp === null || $signatures === [] ? null : [$timestamp, $signatures];
    }
}
