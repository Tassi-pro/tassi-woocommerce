<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

use Tassi\WooCommerce\Api\Exception\TassiException;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Product\ProductData;

/**
 * Méthode de livraison « Tassi », à ajouter dans une zone d'expédition.
 * Chaque option renvoyée par POST /rates devient un tarif au paiement.
 */
class TassiShippingMethod extends \WC_Shipping_Method
{
    public const ID = 'tassi';
    public const OPTION_TYPES = ['express', 'standard', 'economy'];

    /** @param int $instance_id */
    public function __construct($instance_id = 0)
    {
        $this->id = self::ID;
        $this->instance_id = absint($instance_id);
        $this->method_title = __('Tassi', 'tassi-woocommerce');
        $this->method_description = __('Tarifs calculés en direct par Tassi (express, standard, économique).', 'tassi-woocommerce');
        $this->supports = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];

        $this->instance_form_fields = [
            'title' => [
                'title' => __('Nom affiché', 'tassi-woocommerce'),
                'type' => 'text',
                'default' => __('Livraison Tassi', 'tassi-woocommerce'),
            ],
            'options' => [
                'title' => __('Options proposées', 'tassi-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'default' => self::OPTION_TYPES,
                'options' => self::optionLabels(),
            ],
            'fallback_cost' => [
                'title' => __('Frais de secours (€)', 'tassi-woocommerce'),
                'type' => 'price',
                'default' => '',
                'placeholder' => __('Vide = pas de tarif de secours', 'tassi-woocommerce'),
                'description' => __('Proposés si Tassi ne répond pas à temps. Laissez vide pour masquer Tassi dans ce cas.', 'tassi-woocommerce'),
                'desc_tip' => true,
            ],
            'fallback_option' => [
                'title' => __('Option du tarif de secours', 'tassi-woocommerce'),
                'type' => 'select',
                'default' => 'standard',
                'options' => self::optionLabels(),
            ],
        ];

        $this->init_settings();
        $this->title = (string) $this->get_option('title', __('Livraison Tassi', 'tassi-woocommerce'));

        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }

    /** @return array<string,string> */
    public static function optionLabels(): array
    {
        return [
            'express' => __('Express', 'tassi-woocommerce'),
            'standard' => __('Standard', 'tassi-woocommerce'),
            'economy' => __('Économique', 'tassi-woocommerce'),
        ];
    }

    /** @param array<string,mixed> $package */
    public function calculate_shipping($package = []): void
    {
        $plugin = Plugin::instance();
        $settings = $plugin->settings();

        if (get_woocommerce_currency() !== 'EUR' || !$settings->isConfigured()) {
            return; // Tassi ne facture qu'en euros.
        }

        $country = strtoupper((string) ($package['destination']['country'] ?? ''));
        $city = trim((string) ($package['destination']['city'] ?? ''));
        if ($country === '' || $city === '') {
            return; // Adresse pas encore saisie : WooCommerce recalculera.
        }

        $contents = (array) ($package['contents'] ?? []);
        $weight = PackageWeight::kilograms($contents);
        if ($weight === null) {
            $plugin->logOnce('no-weight', self::productNames($contents, static fn (\WC_Product $p): bool => (float) $p->get_weight() <= 0), static fn (string $names): string => sprintf(
                'Tassi masqué au paiement : pas de poids pour %s. Renseignez le poids (onglet Expédition du produit).',
                $names,
            ));

            return;
        }

        if ($country !== $settings->originCountry()) {
            $missing = self::productNames($contents, static fn (\WC_Product $p): bool => ProductData::hsCode($p) === null);
            if ($missing !== []) {
                $plugin->logOnce('no-hs-' . $country, $missing, static fn (string $names): string => sprintf(
                    'Livraison internationale vers %s masquée : pas de code SH pour %s. Renseignez « Commodity code » (onglet Expédition › Customs du produit).',
                    $country,
                    $names,
                ));

                return;
            }
        }

        $enabled = array_intersect(self::OPTION_TYPES, (array) $this->get_option('options', self::OPTION_TYPES));

        try {
            $quotes = $plugin->rateQuoter()->quote([
                'country' => $country,
                'city' => $city,
                'address' => trim((string) ($package['destination']['address'] ?? '') . ' ' . (string) ($package['destination']['address_2'] ?? '')),
                'postcode' => (string) ($package['destination']['postcode'] ?? ''),
            ], PackageWeight::roundUp($weight));
        } catch (TassiException $e) {
            $plugin->log('error', 'POST /rates : ' . $e->getMessage());
            $this->addFallbackRate($package);

            return;
        }

        $labels = self::optionLabels();
        foreach ($quotes as $quote) {
            if (!in_array($quote['option_type'], $enabled, true)) {
                continue;
            }
            $label = $this->title . ' – ' . ($labels[$quote['option_type']] ?? $quote['option_type']);
            if ($quote['estimated_days'] !== null) {
                /* translators: %d: nombre de jours ouvrés */
                $label .= ' ' . sprintf(_n('(%d jour ouvré)', '(%d jours ouvrés)', $quote['estimated_days'], 'tassi-woocommerce'), $quote['estimated_days']);
            }
            $this->add_rate([
                'id' => $this->get_rate_id($quote['option_type']),
                'label' => $label,
                'cost' => $quote['total_price'],
                'package' => $package,
                'meta_data' => [
                    '_tassi_option_type' => $quote['option_type'],
                    '_tassi_quoted_price' => $quote['total_price'],
                    // Réutilisé à la création de l'expédition (étape 6).
                    '_tassi_international' => $quote['international'] === null ? '' : ($quote['international'] ? 'yes' : 'no'),
                ],
            ]);
        }
    }

    /** @param array<string,mixed> $package */
    private function addFallbackRate(array $package): void
    {
        $cost = (string) $this->get_option('fallback_cost', '');
        if ($cost === '' || !is_numeric(wc_format_decimal($cost))) {
            return;
        }
        $option = (string) $this->get_option('fallback_option', 'standard');
        $this->add_rate([
            'id' => $this->get_rate_id($option),
            'label' => $this->title,
            'cost' => wc_format_decimal($cost),
            'package' => $package,
            'meta_data' => [
                '_tassi_option_type' => $option,
                '_tassi_fallback' => 'yes', // L'étape 6 saura que le prix n'a pas été confirmé par Tassi.
            ],
        ]);
    }

    /**
     * Noms des produits à expédier qui vérifient $condition (ex. : sans poids, sans code SH).
     *
     * @param array<int|string,array<string,mixed>> $contents
     * @param callable(\WC_Product): bool $condition
     * @return list<string>
     */
    private static function productNames(array $contents, callable $condition): array
    {
        $names = [];
        foreach ($contents as $item) {
            $product = $item['data'] ?? null;
            if ($product instanceof \WC_Product && $product->needs_shipping() && $condition($product)) {
                $names[$product->get_id()] = sprintf('« %s » (n° %d)', $product->get_name(), $product->get_id());
            }
        }

        return array_values($names);
    }
}
