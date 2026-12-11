<?php

declare(strict_types=1);

namespace Tassi\WooCommerce;

use Tassi\TassiClient;
use Tassi\WooCommerce\Support\Crypto;

/**
 * Global settings (WooCommerce › Settings › Shipping › Tassi).
 */
final class Settings
{
    public const DEFAULT_TIMEOUT = 10;

    public const OPT_ENVIRONMENT = 'tassi_wc_environment';
    public const OPT_API_KEY = 'tassi_wc_api_key';
    public const OPT_PICKUP_POINT_ID = 'tassi_wc_pickup_point_id';
    public const OPT_ORIGIN_COUNTRY = 'tassi_wc_origin_country';
    public const OPT_TIMEOUT = 'tassi_wc_timeout';
    public const OPT_WEBHOOK_SECRET = 'tassi_wc_webhook_secret';
    public const OPT_WEBHOOK_ENDPOINT_ID = 'tassi_wc_webhook_endpoint_id';

    /**
     * Settings that only exist in one environment: a sandbox pickup point or webhook endpoint
     * means nothing in production. They are cleared when the merchant switches environment.
     */
    public const ENVIRONMENT_OPTIONS = [
        self::OPT_PICKUP_POINT_ID,
        self::OPT_WEBHOOK_SECRET,
        self::OPT_WEBHOOK_ENDPOINT_ID,
    ];

    /** TassiClient::ENV_SANDBOX or TassiClient::ENV_PRODUCTION: tassi-php derives the API URL from it. */
    public function environment(): string
    {
        return get_option(self::OPT_ENVIRONMENT, TassiClient::ENV_SANDBOX) === TassiClient::ENV_PRODUCTION
            ? TassiClient::ENV_PRODUCTION
            : TassiClient::ENV_SANDBOX;
    }

    public function isProduction(): bool
    {
        return $this->environment() === TassiClient::ENV_PRODUCTION;
    }

    /** Clears the settings tied to the previous environment. */
    public function resetEnvironmentData(): void
    {
        foreach (self::ENVIRONMENT_OPTIONS as $option) {
            delete_option($option);
        }
    }

    /**
     * Transient name for data read from the API. It includes the environment, so a cache
     * filled in sandbox is never served in production.
     */
    public function cacheKey(string $name): string
    {
        return 'tassi_' . $this->environment() . '_' . $name;
    }

    /**
     * The TASSI_API_KEY constant (wp-config.php) wins: handy in development,
     * and the key is then never stored in the database.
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
        return defined('TASSI_API_KEY') && is_string(constant('TASSI_API_KEY')) && constant('TASSI_API_KEY') !== '';
    }

    /** Webhook signing secret (whsec_…), stored encrypted. */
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

    /** Country of the pickup point, ISO 3166-1 alpha-2. Used to detect international shipments. */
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
        return $this->apiKey() !== null && $this->pickupPointId() !== null;
    }
}
