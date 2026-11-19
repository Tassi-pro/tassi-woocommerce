<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Support\Crypto;

/**
 * Section « Tassi » dans WooCommerce › Réglages › Expédition.
 */
final class SettingsPage
{
    public const SECTION = 'tassi_api';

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
                'type' => 'number',
                'id' => Settings::OPT_PICKUP_POINT_ID,
                'title' => __('ID du point de collecte', 'tassi-woocommerce'),
                'desc' => __('Visible dans le dashboard Tassi, ou renvoyé par POST /marketplace_module/pickup_points.', 'tassi-woocommerce'),
                'custom_attributes' => ['min' => 1, 'step' => 1],
                'default' => '',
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
        $fromConstant = $this->settings->apiKeyFromConstant();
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
                           placeholder="<?php echo esc_attr($hasKey ? __('•••••••• (enregistrée)', 'tassi-woocommerce') : 'tassi_sec_…'); ?>" />
                    <p class="description">
                        <?php
                        echo esc_html($hasKey
                            ? __('Une clé est enregistrée (chiffrée). Laissez vide pour la conserver, ou saisissez-en une nouvelle pour la remplacer.', 'tassi-woocommerce')
                            : __('Clé secrète tassi_sec_… (dashboard Tassi, page Clés API).', 'tassi-woocommerce'));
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
    public function sanitizeUrl($value, array $option, $raw): string
    {
        $url = esc_url_raw(trim((string) $raw), ['https']);

        return untrailingslashit($url);
    }
}
