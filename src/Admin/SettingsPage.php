<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\Exception\TassiException;
use Tassi\TassiClient;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Support\ApiErrors;
use Tassi\WooCommerce\Support\Crypto;
use Tassi\WooCommerce\Webhook\EndpointRegistrar;
use Tassi\WooCommerce\Webhook\WebhookController;

/**
 * "Tassi" section in WooCommerce › Settings › Shipping.
 */
final class SettingsPage
{
    public const SECTION = 'tassi_api';
    public const WEBHOOK_ACTION = 'tassi_wc_webhook';

    /**
     * Set while saving the settings form when the posted environment differs from the stored one.
     * WooCommerce sanitizes every field before saving any, so this is known before the pickup point is saved.
     */
    private bool $environmentChanged = false;

    public function __construct(private Settings $settings)
    {
    }

    public function register(): void
    {
        add_filter('woocommerce_get_sections_shipping', [$this, 'addSection']);
        add_filter('woocommerce_get_settings_shipping', [$this, 'fields'], 10, 2);
        add_action('woocommerce_admin_field_tassi_secret', [$this, 'renderSecretField']);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_API_KEY, [$this, 'sanitizeApiKey'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_WEBHOOK_SECRET, [$this, 'sanitizeWebhookSecret'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_ENVIRONMENT, [$this, 'sanitizeEnvironment'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_PICKUP_POINT_ID, [$this, 'sanitizePickupPointId'], 10, 3);
        add_action('add_option_' . Settings::OPT_ENVIRONMENT, [$this, 'onEnvironmentAdded'], 10, 2);
        add_action('update_option_' . Settings::OPT_ENVIRONMENT, [$this, 'onEnvironmentChanged'], 10, 2);
        add_action('woocommerce_admin_field_tassi_webhook_info', [$this, 'renderWebhookInfo']);
        add_action('admin_post_' . self::WEBHOOK_ACTION, [$this, 'handleWebhookAction']);
        add_action('admin_notices', [$this, 'webhookNotice']);
        (new PickupPointField($this->settings))->register();
    }

    /**
     * @param array<string,string> $sections
     * @return array<string,string>
     */
    public function addSection(array $sections): array
    {
        $sections[self::SECTION] = __('Tassi', 'tassi-woocommerce');

        return $sections;
    }

    /**
     * @param array<int,array<string,mixed>> $settings
     * @return array<int,array<string,mixed>>
     */
    public function fields(array $settings, string $section = ''): array
    {
        if ($section !== self::SECTION) {
            return $settings;
        }

        return [
            [
                'type' => 'title',
                'id' => 'tassi_wc_section',
                'title' => __('Tassi', 'tassi-woocommerce'),
                'desc' => __('Connection to the Tassi API. Rates are then set up per shipping zone ("Tassi" method).', 'tassi-woocommerce'),
            ],
            [
                'type' => 'select',
                'id' => Settings::OPT_ENVIRONMENT,
                'title' => __('Environment', 'tassi-woocommerce'),
                'desc' => __('Switching environment clears the pickup point and the webhook: choose them again afterwards.', 'tassi-woocommerce'),
                'default' => TassiClient::ENV_SANDBOX,
                'options' => [
                    TassiClient::ENV_SANDBOX => __('Sandbox (test payments)', 'tassi-woocommerce'),
                    TassiClient::ENV_PRODUCTION => __('Production', 'tassi-woocommerce'),
                ],
            ],
            [
                'type' => 'tassi_secret',
                'id' => Settings::OPT_API_KEY,
                'title' => __('Secret API key', 'tassi-woocommerce'),
            ],
            [
                'type' => PickupPointField::TYPE,
                'id' => Settings::OPT_PICKUP_POINT_ID,
                'title' => __('Pickup point', 'tassi-woocommerce'),
            ],
            [
                'type' => 'single_select_country',
                'id' => Settings::OPT_ORIGIN_COUNTRY,
                'title' => __('Pickup point country', 'tassi-woocommerce'),
                'desc' => __('Any delivery to another country is international: every product then needs an HS code. Set automatically when you create the pickup point here; when you pick an existing one, the store country is used.', 'tassi-woocommerce'),
                'default' => '',
            ],
            [
                'type' => 'number',
                'id' => Settings::OPT_TIMEOUT,
                'title' => __('Network timeout (s)', 'tassi-woocommerce'),
                'custom_attributes' => ['min' => 1, 'max' => 60, 'step' => 1],
                'default' => (string) Settings::DEFAULT_TIMEOUT,
            ],
            ['type' => 'sectionend', 'id' => 'tassi_wc_section'],
            [
                'type' => 'title',
                'id' => 'tassi_wc_webhooks',
                'title' => __('Webhooks (automatic tracking)', 'tassi-woocommerce'),
                'desc' => __('Tassi notifies the shop whenever a package changes status.', 'tassi-woocommerce'),
            ],
            ['type' => 'tassi_webhook_info', 'id' => 'tassi_wc_webhook_info', 'title' => __('Address to declare', 'tassi-woocommerce')],
            [
                'type' => 'tassi_secret',
                'id' => Settings::OPT_WEBHOOK_SECRET,
                'title' => __('Signing secret', 'tassi-woocommerce'),
            ],
            ['type' => 'sectionend', 'id' => 'tassi_wc_webhooks'],
        ];
    }

    /**
     * @param mixed $value
     * @param array<string,mixed> $option
     * @param mixed $raw
     */
    public function sanitizeEnvironment($value, array $option, $raw): string
    {
        $environment = $raw === TassiClient::ENV_PRODUCTION ? TassiClient::ENV_PRODUCTION : TassiClient::ENV_SANDBOX;
        $this->environmentChanged = $environment !== $this->settings->environment();

        return $environment;
    }

    /** First save of the environment: the default is sandbox, so production is a switch. */
    public function onEnvironmentAdded(string $option, mixed $value): void
    {
        if ($value !== TassiClient::ENV_SANDBOX) {
            $this->onEnvironmentChanged(TassiClient::ENV_SANDBOX, $value);
        }
    }

    /**
     * Sandbox and production share nothing: pickup points, webhook endpoints and their secret
     * belong to one environment. They are cleared so the merchant sets them again.
     */
    public function onEnvironmentChanged(mixed $oldValue, mixed $newValue): void
    {
        if ($oldValue === $newValue) {
            return;
        }
        $this->settings->resetEnvironmentData();
        Plugin::instance()->log('info', sprintf('Environment switched from %s to %s: pickup point and webhook cleared.', (string) $oldValue, (string) $newValue));
        if (class_exists(\WC_Admin_Settings::class)) {
            \WC_Admin_Settings::add_message(__('Tassi environment changed: choose the pickup point again and declare the webhook address again.', 'tassi-woocommerce'));
        }
    }

    /**
     * When the environment changes in the same save, the posted pickup point belongs
     * to the previous environment: it is ignored, and cleared once the environment is saved.
     *
     * @param mixed $value
     * @param array<string,mixed> $option
     * @param mixed $raw
     */
    public function sanitizePickupPointId($value, array $option, $raw): ?string
    {
        if ($this->environmentChanged) {
            return null; // null: WooCommerce does not save it.
        }

        return (string) absint($raw);
    }

    /**
     * Password field that never shows the stored key.
     * Empty = keep the current key.
     *
     * @param array<string,mixed> $field
     */
    public function renderSecretField(array $field): void
    {
        $id = (string) $field['id'];
        $hasKey = get_option($id, '') !== '';
        $isApiKey = $id === Settings::OPT_API_KEY;
        $fromConstant = $isApiKey && $this->settings->apiKeyFromConstant();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) $field['title']); ?></label>
            </th>
            <td class="forminp">
                <?php if ($fromConstant) : ?>
                    <p><?php esc_html_e('Set by the TASSI_API_KEY constant in wp-config.php.', 'tassi-woocommerce'); ?></p>
                <?php else : ?>
                    <input type="password" name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>"
                           value="" autocomplete="new-password" spellcheck="false" class="regular-input"
                           placeholder="<?php echo esc_attr($hasKey ? __('•••••••• (saved)', 'tassi-woocommerce') : ($isApiKey ? 'tassi_sec_…' : 'whsec_…')); ?>" />
                    <p class="description">
                        <?php
                        echo esc_html(match (true) {
                            $hasKey => __('Value saved (encrypted). Leave empty to keep it, or enter a new one to replace it.', 'tassi-woocommerce'),
                            $isApiKey => __('Secret key tassi_sec_… (Tassi dashboard, API keys page).', 'tassi-woocommerce'),
                            default => __('Filled in automatically by the button above, or paste it from the Tassi dashboard.', 'tassi-woocommerce'),
                        });
                        ?>
                    </p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Returning null tells WooCommerce to leave the option untouched.
     *
     * @param mixed $value
     * @param array<string,mixed> $option
     * @param mixed $raw
     */
    public function sanitizeApiKey($value, array $option, $raw): ?string
    {
        $key = trim((string) $raw);
        if ($key === '' || $this->settings->apiKeyFromConstant()) {
            return null;
        }
        if (!preg_match('/^' . preg_quote(TassiClient::SECRET_KEY_PREFIX, '/') . '[A-Za-z0-9_]+$/', $key)) {
            \WC_Admin_Settings::add_error(__('API key refused: only a tassi_sec_… secret key is accepted.', 'tassi-woocommerce'));

            return null;
        }

        return Crypto::encrypt($key);
    }

    /**
     * @param mixed $value
     * @param array<string,mixed> $option
     * @param mixed $raw
     */
    public function sanitizeWebhookSecret($value, array $option, $raw): ?string
    {
        $secret = trim((string) $raw);

        return $secret === '' ? null : Crypto::encrypt($secret);
    }

    /** @param array<string,mixed> $field */
    public function renderWebhookInfo(array $field): void
    {
        $url = WebhookController::url();
        $endpointId = $this->settings->webhookEndpointId();
        $action = static fn (string $do): string => wp_nonce_url(admin_url('admin-post.php?action=' . self::WEBHOOK_ACTION . '&do=' . $do), self::WEBHOOK_ACTION);
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html((string) $field['title']); ?></th>
            <td class="forminp">
                <code><?php echo esc_html($url); ?></code>
                <p class="description">
                    <?php echo esc_html($endpointId
                        /* translators: %d: webhook endpoint number */
                        ? sprintf(__('Endpoint declared at Tassi (#%d).', 'tassi-woocommerce'), $endpointId)
                        : __('Not declared yet. Tassi requires a public HTTPS address: a local site cannot receive webhooks.', 'tassi-woocommerce')); ?>
                </p>
                <p>
                    <a class="button" href="<?php echo esc_url($action('create')); ?>"><?php echo esc_html($endpointId
                        ? __('Update the declaration at Tassi', 'tassi-woocommerce')
                        : __('Declare this address at Tassi', 'tassi-woocommerce')); ?></a>
                    <?php if ($endpointId) : ?>
                        <a class="button" href="<?php echo esc_url($action('test')); ?>"><?php esc_html_e('Send a test', 'tassi-woocommerce'); ?></a>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
        <?php
    }

    /** Declares the endpoint (or reuses the existing one) and saves its secret, or sends a test. */
    public function handleWebhookAction(): void
    {
        check_admin_referer(self::WEBHOOK_ACTION);
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Access denied.', 'tassi-woocommerce'), '', ['response' => 403]);
        }
        $back = admin_url('admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION);

        try {
            $client = Plugin::instance()->client();
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
            if (($_GET['do'] ?? '') === 'test') {
                $client->webhookEndpoints->test((int) $this->settings->webhookEndpointId());
                $result = 'tested';
            } else {
                $endpoint = (new EndpointRegistrar($client))->register(
                    WebhookController::url(),
                    $this->settings->webhookEndpointId(),
                    $this->settings->webhookSecret() !== null,
                    'WooCommerce ' . home_url(),
                );
                if ($endpoint['secret'] !== null) {
                    update_option(Settings::OPT_WEBHOOK_SECRET, Crypto::encrypt($endpoint['secret']));
                }
                update_option(Settings::OPT_WEBHOOK_ENDPOINT_ID, (string) $endpoint['id']);
                $result = $endpoint['created'] ? 'created' : 'updated';
            }
        } catch (TassiException $e) {
            Plugin::instance()->log('error', 'Webhook endpoint: ' . ApiErrors::describe($e));
            set_transient('tassi_webhook_notice', ApiErrors::describe($e), 60);
            $result = 'error';
        }

        wp_safe_redirect(add_query_arg('tassi_webhook', $result, $back));
        exit;
    }

    public function webhookNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $result = sanitize_key((string) ($_GET['tassi_webhook'] ?? ''));
        $messages = [
            'created' => ['success', __('Tassi: webhook endpoint declared, secret saved.', 'tassi-woocommerce')],
            'updated' => ['success', __('Tassi: the existing webhook endpoint is up to date.', 'tassi-woocommerce')],
            'tested' => ['success', __('Tassi: test event sent. Check the "tassi" log.', 'tassi-woocommerce')],
            'error' => ['error', __('Tassi: failed — ', 'tassi-woocommerce') . (string) get_transient('tassi_webhook_notice')],
        ];
        if (isset($messages[$result])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($messages[$result][0]), esc_html($messages[$result][1]));
        }
    }
}
