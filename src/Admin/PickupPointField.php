<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Api\Exception\TassiException;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Shipping\PickupPoints;
use Tassi\WooCommerce\Shipping\RateQuoter;

/**
 * Réglage « Point de collecte » : choisir un point existant du compte Tassi,
 * ou en créer un (avec ses coordonnées GPS) sans quitter WooCommerce.
 */
final class PickupPointField
{
    public const TYPE = 'tassi_pickup_point';
    private const FORM = 'tassi_new_pickup';
    /**
     * WooCommerce n'enregistre la page de réglages que si le bouton cliqué s'appelle « save » :
     * notre bouton porte donc ce nom, avec une valeur qui le distingue de « Enregistrer ».
     */
    private const CREATE_VALUE = 'tassi_create_pickup_point';
    private const CACHE_POINTS = 'tassi_pickup_points';
    private const CACHE_COUNTRIES = 'tassi_countries';

    public function __construct(private Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('woocommerce_admin_field_' . self::TYPE, [$this, 'render']);
        // Déclenché par WooCommerce juste après l'enregistrement des champs de l'onglet Expédition :
        // notre choix de point (créé à l'instant) passe donc après celui de la liste.
        add_action('woocommerce_update_options_shipping', [$this, 'maybeCreate']);
    }

    /** @param array<string,mixed> $field */
    public function render(array $field): void
    {
        $id = (string) $field['id'];
        $current = $this->settings->pickupPointId();
        $points = [];
        $countries = [];
        $error = null;

        if ($this->settings->apiKey() !== null && $this->settings->baseUrl() !== '') {
            try {
                $points = $this->points();
                $countries = $this->countries();
            } catch (TassiException $e) {
                $error = $e->getMessage();
            }
        }
        $countryNames = array_column($countries, 'name', 'id');
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) $field['title']); ?></label></th>
            <td class="forminp">
                <?php if ($points !== []) : ?>
                    <select name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>" style="min-width:350px">
                        <option value=""><?php esc_html_e('— Choisir —', 'tassi-woocommerce'); ?></option>
                        <?php foreach ($points as $point) : ?>
                            <option value="<?php echo esc_attr((string) $point['id']); ?>" <?php selected($current, $point['id']); ?>>
                                <?php echo esc_html(sprintf(
                                    '%s — %s, %s%s (n° %d)',
                                    $point['name'],
                                    $point['address'],
                                    $point['city'],
                                    isset($countryNames[$point['country_id']]) ? ', ' . preg_replace('/^\X\s/u', '', $countryNames[$point['country_id']]) : '',
                                    $point['id'],
                                ) . ($point['serviceable'] ? '' : ' — ' . __('non desservi', 'tassi-woocommerce')) . ($point['active'] ? '' : ' — ' . __('inactif', 'tassi-woocommerce'))); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <input type="number" min="1" step="1" name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr((string) ($current ?? '')); ?>" />
                    <p class="description">
                        <?php echo esc_html($error !== null
                            ? sprintf(__('Liste indisponible (%s). Saisissez l\'ID, ou créez un point ci-dessous.', 'tassi-woocommerce'), $error)
                            : ($this->settings->apiKey() === null
                                ? __('Enregistrez d\'abord la clé API : la liste de vos points apparaîtra ici.', 'tassi-woocommerce')
                                : __('Aucun point de collecte sur ce compte : créez-en un ci-dessous.', 'tassi-woocommerce'))); ?>
                    </p>
                <?php endif; ?>

                <?php if ($countries !== []) : ?>
                    <details style="margin-top:12px" <?php echo $points === [] ? 'open' : ''; ?>>
                        <summary style="cursor:pointer"><strong><?php esc_html_e('Créer un nouveau point de collecte', 'tassi-woocommerce'); ?></strong></summary>
                        <table class="form-table" style="margin-top:0">
                            <?php
                            $this->input('name', __('Nom', 'tassi-woocommerce'), 'Entrepôt Cotonou');
                            $this->input('address', __('Adresse', 'tassi-woocommerce'), 'Rue 12.150, Akpakpa');
                            $this->input('city', __('Ville', 'tassi-woocommerce'), 'Cotonou');
                            ?>
                            <tr><th><label for="<?php echo esc_attr(self::FORM); ?>_country_id"><?php esc_html_e('Pays', 'tassi-woocommerce'); ?></label></th><td>
                                <select name="<?php echo esc_attr(self::FORM); ?>[country_id]" id="<?php echo esc_attr(self::FORM); ?>_country_id">
                                    <option value=""><?php esc_html_e('— Choisir —', 'tassi-woocommerce'); ?></option>
                                    <?php foreach ($countries as $country) : ?>
                                        <option value="<?php echo esc_attr((string) $country['id']); ?>" <?php selected($country['code'], $this->settings->originCountry()); ?>><?php echo esc_html($country['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td></tr>
                            <?php
                            $this->input('phone', __('Téléphone', 'tassi-woocommerce'), '+2290197000000');
                            $this->input('latitude', __('Latitude', 'tassi-woocommerce'), '6.3654');
                            $this->input('longitude', __('Longitude', 'tassi-woocommerce'), '2.4183');
                            ?>
                            <tr><th><?php esc_html_e('Horaires de collecte', 'tassi-woocommerce'); ?></th><td>
                                <input type="time" name="<?php echo esc_attr(self::FORM); ?>[open]" value="08:00" /> –
                                <input type="time" name="<?php echo esc_attr(self::FORM); ?>[close]" value="18:00" />
                                <span class="description"><?php esc_html_e('du lundi au vendredi', 'tassi-woocommerce'); ?></span>
                            </td></tr>
                        </table>
                        <p class="description">
                            <?php esc_html_e('Les coordonnées GPS sont indispensables : sans elles, Tassi devine l\'emplacement à partir de l\'adresse et peut se tromper de plusieurs centaines de kilomètres. Dans Google Maps, faites un clic droit sur votre entrepôt : la première ligne du menu affiche « latitude, longitude ».', 'tassi-woocommerce'); ?>
                        </p>
                        <p><button type="submit" class="button button-primary" name="save" value="<?php echo esc_attr(self::CREATE_VALUE); ?>"><?php esc_html_e('Créer et utiliser ce point', 'tassi-woocommerce'); ?></button></p>
                    </details>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /** Appelée après l'enregistrement de la section Tassi. */
    public function maybeCreate(): void
    {
        global $current_section;
        if ($current_section !== SettingsPage::SECTION) {
            return;
        }
        // Nonce du formulaire de réglages déjà vérifié par WooCommerce.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (!isset($_POST['save']) || sanitize_text_field(wp_unslash((string) $_POST['save'])) !== self::CREATE_VALUE) {
            return; // Simple enregistrement des réglages.
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $form = isset($_POST[self::FORM]) && is_array($_POST[self::FORM]) ? wp_unslash($_POST[self::FORM]) : [];
        $input = array_map(static fn ($v): string => sanitize_text_field((string) $v), (array) $form);

        $problems = [];
        $fields = PickupPoints::buildCreatePayload($input, $problems);
        if ($fields === null) {
            foreach ($problems as $problem) {
                \WC_Admin_Settings::add_error(__('Point de collecte : ', 'tassi-woocommerce') . $problem);
            }

            return;
        }

        $plugin = Plugin::instance();
        $client = $plugin->client();
        try {
            $created = $client->createPickupPoint($fields);
        } catch (ApiException $e) {
            \WC_Admin_Settings::add_error(__('Point de collecte refusé par Tassi : ', 'tassi-woocommerce') . $e->describe());

            return;
        } catch (TassiException $e) {
            \WC_Admin_Settings::add_error(__('Tassi ne répond pas : ', 'tassi-woocommerce') . $e->getMessage());

            return;
        }

        $point = is_array($created['pickup_point'] ?? null) ? $created['pickup_point'] : $created;
        $pointId = (int) ($point['id'] ?? 0);
        if ($pointId <= 0) {
            \WC_Admin_Settings::add_error(__('Réponse inattendue de Tassi : le point a peut-être été créé, vérifiez la liste.', 'tassi-woocommerce'));
            delete_transient(self::CACHE_POINTS);

            return;
        }

        update_option(Settings::OPT_PICKUP_POINT_ID, (string) $pointId);
        $code = $this->countryCode((int) $fields['country_id']);
        if ($code !== null) {
            update_option(Settings::OPT_ORIGIN_COUNTRY, $code);
        }
        delete_transient(self::CACHE_POINTS);

        // Conseil de la bibliothèque tassi-php : « serviceable » ne suffit pas, on teste un vrai tarif.
        try {
            RateQuoter::fetch($client, [
                'pickup_point_id' => $pointId,
                'destination' => ['city' => (string) $fields['city'], 'country_code' => (string) $code],
                'package' => ['weight' => 1.0],
            ]);
            \WC_Admin_Settings::add_message(sprintf(__('Point de collecte n° %d créé et sélectionné. Un tarif test vers %s a fonctionné.', 'tassi-woocommerce'), $pointId, (string) $fields['city']));
        } catch (BusinessRuleException $e) {
            \WC_Admin_Settings::add_error(sprintf(
                __('Point de collecte n° %1$d créé et sélectionné, mais aucun tarif test depuis ce point (%2$s). Vérifiez les coordonnées GPS : la zone de collecte est peut-être hors du réseau Tassi.', 'tassi-woocommerce'),
                $pointId,
                $e->describe(),
            ));
        } catch (TassiException $e) {
            \WC_Admin_Settings::add_message(sprintf(__('Point de collecte n° %d créé et sélectionné (tarif test impossible : %s).', 'tassi-woocommerce'), $pointId, $e->getMessage()));
        }
    }

    private function input(string $key, string $label, string $placeholder): void
    {
        printf(
            '<tr><th><label for="%1$s_%2$s">%3$s</label></th><td><input type="text" class="regular-text" id="%1$s_%2$s" name="%1$s[%2$s]" placeholder="%4$s" /></td></tr>',
            esc_attr(self::FORM),
            esc_attr($key),
            esc_html($label),
            esc_attr($placeholder),
        );
    }

    /** @return list<array{id:int,name:string,address:string,city:string,country_id:int,serviceable:bool,active:bool}> */
    private function points(): array
    {
        $cached = get_transient(self::CACHE_POINTS);
        if (is_array($cached)) {
            return $cached;
        }
        $points = PickupPoints::parseList(Plugin::instance()->client()->listPickupPoints());
        set_transient(self::CACHE_POINTS, $points, 5 * MINUTE_IN_SECONDS);

        return $points;
    }

    /** @return list<array{id:int,code:string,name:string}> */
    private function countries(): array
    {
        $cached = get_transient(self::CACHE_COUNTRIES);
        if (is_array($cached)) {
            return $cached;
        }
        $countries = PickupPoints::parseCountries(Plugin::instance()->client()->listCountries());
        set_transient(self::CACHE_COUNTRIES, $countries, DAY_IN_SECONDS);

        return $countries;
    }

    private function countryCode(int $countryId): ?string
    {
        try {
            foreach ($this->countries() as $country) {
                if ($country['id'] === $countryId) {
                    return $country['code'];
                }
            }
        } catch (TassiException) {
        }

        return null;
    }
}
