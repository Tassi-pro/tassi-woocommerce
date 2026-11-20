<?php

declare(strict_types=1);

namespace Tassi\WooCommerce;

use Tassi\WooCommerce\Support\Crypto;

/**
 * Lecture des réglages globaux (WooCommerce › Réglages › Expédition › Tassi).
 */
final class Settings
{
    public const SANDBOX_URL = 'https://sandbox-api.tassi.pro';
    public const DEFAULT_TIMEOUT = 10;

    public const OPT_ENVIRONMENT = 'tassi_wc_environment';
    public const OPT_PRODUCTION_URL = 'tassi_wc_production_url';
    public const OPT_API_KEY = 'tassi_wc_api_key';
    public const OPT_PICKUP_POINT_ID = 'tassi_wc_pickup_point_id';
    public const OPT_ORIGIN_COUNTRY = 'tassi_wc_origin_country';
    public const OPT_TIMEOUT = 'tassi_wc_timeout';
    public const OPT_WEBHOOK_SECRET = 'tassi_wc_webhook_secret';
    public const OPT_WEBHOOK_ENDPOINT_ID = 'tassi_wc_webhook_endpoint_id';

    public function isProduction(): bool
    {
        return get_option(self::OPT_ENVIRONMENT, 'sandbox') === 'production';
    }

    /** Chaîne vide si la production est choisie sans URL : le plugin reste alors inactif. */
    public function baseUrl(): string
    {
        if (!$this->isProduction()) {
            return self::SANDBOX_URL;
        }

        return untrailingslashit(trim((string) get_option(self::OPT_PRODUCTION_URL, '')));
    }

    /**
     * La constante TASSI_API_KEY (wp-config.php) a priorité : pratique en développement,
     * et la clé n'est alors jamais stockée en base.
     */
    public function apiKey(): ?string
    {
        if (defined('TASSI_API_KEY') && is_string(constant('TASSI_API_KEY')) && constant('TASSI_API_KEY') !== '') {
            return constant('TASSI_API_KEY');
        }
        $stored = (string) get_option(self::OPT_API_KEY, '');

        return $stored === '' ? null : Crypto::decrypt($stored);
    }

    public function apiKeyFromConstant(): bool
    {
        return defined('TASSI_API_KEY');
    }

    /** Secret de signature des webhooks (whsec_…), stocké chiffré. */
    public function webhookSecret(): ?string
    {
        $stored = (string) get_option(self::OPT_WEBHOOK_SECRET, '');

        return $stored === '' ? null : Crypto::decrypt($stored);
    }

    public function webhookEndpointId(): ?int
    {
        $id = (int) get_option(self::OPT_WEBHOOK_ENDPOINT_ID, 0);

        return $id > 0 ? $id : null;
    }

    public function pickupPointId(): ?int
    {
        $id = (int) get_option(self::OPT_PICKUP_POINT_ID, 0);

        return $id > 0 ? $id : null;
    }

    /** Pays du point de collecte, en ISO 3166-1 alpha-2. Sert à détecter l'international. */
    public function originCountry(): string
    {
        $value = (string) get_option(self::OPT_ORIGIN_COUNTRY, '');
        if ($value === '' && function_exists('WC')) {
            $value = WC()->countries->get_base_country();
        }

        return strtoupper(explode(':', $value)[0]);
    }

    public function timeout(): int
    {
        $timeout = (int) get_option(self::OPT_TIMEOUT, self::DEFAULT_TIMEOUT);

        return max(1, min(60, $timeout ?: self::DEFAULT_TIMEOUT));
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->apiKey() !== null && $this->pickupPointId() !== null;
    }
}
