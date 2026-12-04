<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Support;

/**
 * Encryption of the API key at rest (libsodium, bundled with PHP 8.1).
 * The encryption key derives from the wp-config.php salts: if they change,
 * the stored API key becomes unreadable and must be entered again.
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
