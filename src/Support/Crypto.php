<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Support;

/**
 * Chiffrement de la clé API au repos (libsodium, inclus dans PHP 8.1).
 * La clé de chiffrement dérive des salts de wp-config.php : si ces salts changent,
 * la clé API enregistrée devient illisible et doit être saisie à nouveau.
 */
final class Crypto
{
    private const PREFIX = 'tassi1:';

    public static function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, self::key());

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());

        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        return sodium_crypto_generichash('tassi-woocommerce|' . wp_salt('auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
