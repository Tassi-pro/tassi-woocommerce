<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\TassiException;
use Tassi\WooCommerce\Api\Exception\TransportException;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Webhook\WebhookController;
use Tassi\WooCommerce\Support\Crypto;

/**
 * Section « Tassi » dans WooCommerce › Réglages › Expédition.
 */
final class SettingsPage
{
    public const SECTION = 'tassi_api';
    public const WEBHOOK_ACTION = 'tassi_wc_webhook';

    public function __construct(private Settings $settings)
    {
    }

    public function register(): void
    {
        add_filter('woocommerce_get_sections_shipping', [$this, 'addSection']);
        add_filter('woocommerce_get_settings_shipping', [$this, 'fields'], 10, 2);
        add_action('woocommerce_admin_field_tassi_secret', [$this, 'renderSecretField']);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_API_KEY, [$this, 'sanitizeApiKey'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_PRODUCTION_URL, [$this, 'sanitizeUrl'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_WEBHOOK_SECRET, [$this, 'sanitizeWebhookSecret'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Settings::OPT_PICKUP_POINT_ID, static fn ($value, $option, $raw): string => (string) absint($raw), 10, 3);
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
                'desc' => __('Connexion à l\'API Tassi. Les tarifs se configurent ensuite par zone d\'expédition (méthode « Tassi »).', 'tassi-woocommerce'),
            ],
            [
                'type' => 'select',
                'id' => Settings::OPT_ENVIRONMENT,
                'title' => __('Environnement', 'tassi-woocommerce'),
                'default' => 'sandbox',
                'options' => [
                    'sandbox' => __('Sandbox (paiements fictifs)', 'tassi-woocommerce'),
                    'production' => __('Production', 'tassi-woocommerce'),
                ],
            ],
            [
                'type' => 'url',
                'id' => Settings::OPT_PRODUCTION_URL,
                'title' => __('URL de l\'API (production)', 'tassi-woocommerce'),
                'desc' => __('Utilisée seulement en production. La sandbox utilise toujours ', 'tassi-woocommerce') . Settings::SANDBOX_URL,
                'desc_tip' => false,
                'default' => '',
            ],
            [
                'type' => 'tassi_secret',
                'id' => Settings::OPT_API_KEY,
                'title' => __('Clé secrète API', 'tassi-woocommerce'),
            ],
            [
                'type' => PickupPointField::TYPE,
                'id' => Settings::OPT_PICKUP_POINT_ID,
                'title' => __('Point de collecte', 'tassi-woocommerce'),
            ],
            [
                'type' => 'single_select_country',
                'id' => Settings::OPT_ORIGIN_COUNTRY,
                'title' => __('Pays du point de collecte', 'tassi-woocommerce'),
                'desc' => __('Toute livraison vers un autre pays est internationale : le code SH devient obligatoire sur chaque produit.', 'tassi-woocommerce'),
                'default' => '',
            ],
            [
                'type' => 'number',
                'id' => Settings::OPT_TIMEOUT,
                'title' => __('Délai d\'attente réseau (s)', 'tassi-woocommerce'),
                'custom_attributes' => ['min' => 1, 'max' => 60, 'step' => 1],
                'default' => (string) Settings::DEFAULT_TIMEOUT,
            ],
            ['type' => 'sectionend', 'id' => 'tassi_wc_section'],
            [
                'type' => 'title',
                'id' => 'tassi_wc_webhooks',
                'title' => __('Webhooks (suivi automatique)', 'tassi-woocommerce'),
                'desc' => __('Tassi prévient la boutique à chaque changement de statut d\'un colis.', 'tassi-woocommerce'),
            ],
            ['type' => 'tassi_webhook_info', 'id' => 'tassi_wc_webhook_info', 'title' => __('Adresse à déclarer', 'tassi-woocommerce')],
            [
                'type' => 'tassi_secret',
                'id' => Settings::OPT_WEBHOOK_SECRET,
                'title' => __('Secret de signature', 'tassi-woocommerce'),
            ],
            ['type' => 'sectionend', 'id' => 'tassi_wc_webhooks'],
        ];
    }

    /**
     * Champ mot de passe qui n'affiche jamais la clé enregistrée.
     * Laisser vide = conserver la clé actuelle.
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
                    <p><?php esc_html_e('Définie par la constante TASSI_API_KEY dans wp-config.php.', 'tassi-woocommerce'); ?></p>
                <?php else : ?>
                    <input type="password" name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>"
                           value="" autocomplete="new-password" spellcheck="false" class="regular-input"
                           placeholder="<?php echo esc_attr($hasKey ? __('•••••••• (enregistrée)', 'tassi-woocommerce') : ($isApiKey ? 'tassi_sec_…' : 'whsec_…')); ?>" />
                    <p class="description">
                        <?php
                        echo esc_html(match (true) {
                            $hasKey => __('Valeur enregistrée (chiffrée). Laissez vide pour la conserver, ou saisissez-en une nouvelle pour la remplacer.', 'tassi-woocommerce'),
                            $isApiKey => __('Clé secrète tassi_sec_… (dashboard Tassi, page Clés API).', 'tassi-woocommerce'),
                            default => __('Rempli automatiquement par le bouton ci-dessus, ou à coller depuis le dashboard Tassi.', 'tassi-woocommerce'),
                        });
                        ?>
                    </p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Renvoyer null indique à WooCommerce de ne pas toucher à l'option.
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
        if (!preg_match('/^tassi_sec_[A-Za-z0-9_]+$/', $key)) {
            \WC_Admin_Settings::add_error(__('Clé API refusée : seule une clé secrète tassi_sec_… est acceptée.', 'tassi-woocommerce'));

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
                        ? sprintf(__('Endpoint déclaré chez Tassi (n° %d).', 'tassi-woocommerce'), $endpointId)
                        : __('Pas encore déclaré. Tassi exige une adresse HTTPS publique : un site local ne peut pas recevoir de webhooks.', 'tassi-woocommerce')); ?>
                </p>
                <p>
                    <a class="button" href="<?php echo esc_url($action('create')); ?>"><?php esc_html_e('Déclarer cette adresse chez Tassi', 'tassi-woocommerce'); ?></a>
                    <?php if ($endpointId) : ?>
                        <a class="button" href="<?php echo esc_url($action('test')); ?>"><?php esc_html_e('Envoyer un test', 'tassi-woocommerce'); ?></a>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
        <?php
    }

    /** Déclare l'endpoint (et enregistre son secret, renvoyé une seule fois) ou envoie un test. */
    public function handleWebhookAction(): void
    {
        check_admin_referer(self::WEBHOOK_ACTION);
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Accès refusé.', 'tassi-woocommerce'), '', ['response' => 403]);
        }
        $back = admin_url('admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION);
        $client = Plugin::instance()->client();

        try {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce vérifié ci-dessus.
            if (($_GET['do'] ?? '') === 'test') {
                $client->testWebhookEndpoint((int) $this->settings->webhookEndpointId());
                $result = 'tested';
            } else {
                $response = $client->createWebhookEndpoint(WebhookController::url(), ['*'], 'WooCommerce ' . home_url());
                $endpoint = is_array($response['webhook_endpoint'] ?? null) ? $response['webhook_endpoint'] : $response;
                $secret = (string) ($endpoint['secret'] ?? $response['secret'] ?? '');
                $id = (int) ($endpoint['id'] ?? 0);
                if ($secret === '') {
                    throw new TransportException('réponse sans secret');
                }
                update_option(Settings::OPT_WEBHOOK_SECRET, Crypto::encrypt($secret));
                update_option(Settings::OPT_WEBHOOK_ENDPOINT_ID, (string) $id);
                $result = 'created';
            }
        } catch (ApiException $e) {
            Plugin::instance()->log('error', 'Webhook endpoint : ' . $e->describe());
            set_transient('tassi_webhook_notice', $e->describe(), 60);
            $result = 'error';
        } catch (TassiException $e) {
            Plugin::instance()->log('error', 'Webhook endpoint : ' . $e->getMessage());
            set_transient('tassi_webhook_notice', $e->getMessage(), 60);
            $result = 'error';
        }

        wp_safe_redirect(add_query_arg('tassi_webhook', $result, $back));
        exit;
    }

    public function webhookNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simple affichage.
        $result = sanitize_key((string) ($_GET['tassi_webhook'] ?? ''));
        $messages = [
            'created' => ['success', __('Tassi : endpoint webhook déclaré, secret enregistré.', 'tassi-woocommerce')],
            'tested' => ['success', __('Tassi : événement de test envoyé. Vérifiez le journal « tassi ».', 'tassi-woocommerce')],
            'error' => ['error', __('Tassi : échec — ', 'tassi-woocommerce') . (string) get_transient('tassi_webhook_notice')],
        ];
        if (isset($messages[$result])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($messages[$result][0]), esc_html($messages[$result][1]));
        }
    }

    /**
     * @param mixed $value
     * @param array<string,mixed> $option
     * @param mixed $raw
     */
    public function sanitizeUrl($value, array $option, $raw): string
    {
        $url = esc_url_raw(trim((string) $raw), ['https']);

        return untrailingslashit($url);
    }
}
