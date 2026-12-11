<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\Exception\ApiException;
use Tassi\Exception\TassiException;
use Tassi\Exception\UnprocessableEntityException;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Shipping\PickupPoints;
use Tassi\WooCommerce\Shipping\RateQuoter;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * "Pickup point" setting: choose an existing point of the Tassi account,
 * or create one (with its GPS coordinates) without leaving WooCommerce.
 */
final class PickupPointField
{
    public const TYPE = 'tassi_pickup_point';
    private const FORM = 'tassi_new_pickup';
    /**
     * WooCommerce only saves the settings page when the clicked button is named "save":
     * our button has that name, with a value that sets it apart from "Save changes".
     */
    private const CREATE_VALUE = 'tassi_create_pickup_point';

    public function __construct(private Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('woocommerce_admin_field_' . self::TYPE, [$this, 'render']);
        // Fired by WooCommerce right after the Shipping tab fields are saved:
        // the point created here wins over the one chosen in the list.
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

        if ($this->settings->apiKey() !== null) {
            try {
                $points = $this->points();
                $countries = $this->countries();
            } catch (TassiException $e) {
                $error = ApiErrors::describe($e);
            }
        }
        $countryNames = array_column($countries, 'name', 'id');
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) $field['title']); ?></label></th>
            <td class="forminp">
                <?php if ($points !== []) : ?>
                    <select name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>" style="min-width:350px">
                        <option value=""><?php esc_html_e('— Choose —', 'tassi-woocommerce'); ?></option>
                        <?php foreach ($points as $point) : ?>
                            <option value="<?php echo esc_attr((string) $point['id']); ?>" <?php selected($current, $point['id']); ?>>
                                <?php echo esc_html(sprintf(
                                    '%s — %s, %s%s (#%d)',
                                    $point['name'],
                                    $point['address'],
                                    $point['city'],
                                    isset($countryNames[$point['country_id']]) ? ', ' . PickupPoints::withoutFlag($countryNames[$point['country_id']]) : '',
                                    $point['id'],
                                ) . ($point['serviceable'] ? '' : ' — ' . __('not served', 'tassi-woocommerce')) . ($point['active'] ? '' : ' — ' . __('inactive', 'tassi-woocommerce'))); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <input type="number" min="1" step="1" name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr((string) ($current ?? '')); ?>" />
                    <p class="description">
                        <?php echo esc_html($error !== null
                            /* translators: %s: error */
                            ? sprintf(__('List unavailable (%s). Enter the ID, or create a point below.', 'tassi-woocommerce'), $error)
                            : ($this->settings->apiKey() === null
                                ? __('Save the API key first: the list of your points will appear here.', 'tassi-woocommerce')
                                : __('No pickup point on this account: create one below.', 'tassi-woocommerce'))); ?>
                    </p>
                <?php endif; ?>

                <?php if ($countries !== []) : ?>
                    <details style="margin-top:12px" <?php echo $points === [] ? 'open' : ''; ?>>
                        <summary style="cursor:pointer"><strong><?php esc_html_e('Create a new pickup point', 'tassi-woocommerce'); ?></strong></summary>
                        <table class="form-table" style="margin-top:0">
                            <?php
                            $this->input('name', __('Name', 'tassi-woocommerce'), __('Cotonou warehouse', 'tassi-woocommerce'));
                            $this->input('address', __('Address', 'tassi-woocommerce'), 'Rue 12.150, Akpakpa');
                            $this->input('city', __('City', 'tassi-woocommerce'), 'Cotonou');
                            ?>
                            <tr><th><label for="<?php echo esc_attr(self::FORM); ?>_country_id"><?php esc_html_e('Country', 'tassi-woocommerce'); ?></label></th><td>
                                <select name="<?php echo esc_attr(self::FORM); ?>[country_id]" id="<?php echo esc_attr(self::FORM); ?>_country_id">
                                    <option value=""><?php esc_html_e('— Choose —', 'tassi-woocommerce'); ?></option>
                                    <?php foreach ($countries as $country) : ?>
                                        <option value="<?php echo esc_attr((string) $country['id']); ?>" <?php selected($country['code'], $this->settings->originCountry()); ?>><?php echo esc_html($country['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td></tr>
                            <?php
                            $this->input('phone', __('Phone', 'tassi-woocommerce'), '+2290197000000');
                            $this->input('latitude', __('Latitude', 'tassi-woocommerce'), '6.3654');
                            $this->input('longitude', __('Longitude', 'tassi-woocommerce'), '2.4183');
                            ?>
                            <tr><th><?php esc_html_e('Collection hours', 'tassi-woocommerce'); ?></th><td>
                                <input type="time" name="<?php echo esc_attr(self::FORM); ?>[open]" value="08:00" /> –
                                <input type="time" name="<?php echo esc_attr(self::FORM); ?>[close]" value="18:00" />
                                <span class="description"><?php esc_html_e('Monday to Friday', 'tassi-woocommerce'); ?></span>
                            </td></tr>
                        </table>
                        <p class="description">
                            <?php esc_html_e('GPS coordinates are essential: without them, Tassi guesses the location from the address and can be hundreds of kilometres off. In Google Maps, right-click your warehouse: the first line of the menu shows "latitude, longitude".', 'tassi-woocommerce'); ?>
                        </p>
                        <p><button type="submit" class="button button-primary" name="save" value="<?php echo esc_attr(self::CREATE_VALUE); ?>"><?php esc_html_e('Create and use this point', 'tassi-woocommerce'); ?></button></p>
                    </details>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /** Called after the Tassi section is saved. */
    public function maybeCreate(): void
    {
        global $current_section;
        if ($current_section !== SettingsPage::SECTION) {
            return;
        }
        // Nonce of the settings form already checked by WooCommerce.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (!isset($_POST['save']) || sanitize_text_field(wp_unslash((string) $_POST['save'])) !== self::CREATE_VALUE) {
            return; // Plain save of the settings.
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $form = isset($_POST[self::FORM]) && is_array($_POST[self::FORM]) ? wp_unslash($_POST[self::FORM]) : [];
        $input = array_map(static fn ($v): string => sanitize_text_field((string) $v), (array) $form);

        $problems = [];
        $fields = PickupPoints::buildCreatePayload($input, $problems);
        if ($fields === null) {
            foreach ($problems as $problem) {
                \WC_Admin_Settings::add_error(__('Pickup point: ', 'tassi-woocommerce') . $problem);
            }

            return;
        }

        try {
            $client = Plugin::instance()->client();
            $created = $client->pickupPoints->create($fields);
        } catch (ApiException $e) {
            \WC_Admin_Settings::add_error(__('Pickup point refused by Tassi: ', 'tassi-woocommerce') . ApiErrors::describe($e));

            return;
        } catch (TassiException $e) {
            \WC_Admin_Settings::add_error(__('Tassi is not answering: ', 'tassi-woocommerce') . $e->getMessage());

            return;
        }

        $point = is_array($created['pickup_point'] ?? null) ? $created['pickup_point'] : $created;
        $pointId = (int) ($point['id'] ?? 0);
        if ($pointId <= 0) {
            \WC_Admin_Settings::add_error(__('Unexpected answer from Tassi: the point may have been created, check the list.', 'tassi-woocommerce'));
            delete_transient($this->settings->cacheKey('pickup_points'));

            return;
        }

        update_option(Settings::OPT_PICKUP_POINT_ID, (string) $pointId);
        $code = $this->countryCode((int) $fields['country_id']);
        if ($code !== null) {
            update_option(Settings::OPT_ORIGIN_COUNTRY, $code);
        }
        delete_transient($this->settings->cacheKey('pickup_points'));

        // "serviceable" is not enough: a real rate is requested from the new point.
        try {
            RateQuoter::fetch($client, [
                'pickup_point_id' => $pointId,
                'destination' => ['city' => (string) $fields['city'], 'country_code' => (string) $code],
                'package' => ['weight' => 1.0],
            ]);
            /* translators: 1: pickup point number, 2: city */
            \WC_Admin_Settings::add_message(sprintf(__('Pickup point #%1$d created and selected. A test rate to %2$s worked.', 'tassi-woocommerce'), $pointId, (string) $fields['city']));
        } catch (UnprocessableEntityException $e) {
            \WC_Admin_Settings::add_error(sprintf(
                /* translators: 1: pickup point number, 2: message from Tassi */
                __('Pickup point #%1$d created and selected, but no test rate from this point (%2$s). Check the GPS coordinates: the collection area may be outside the Tassi network.', 'tassi-woocommerce'),
                $pointId,
                ApiErrors::describe($e),
            ));
        } catch (TassiException $e) {
            /* translators: 1: pickup point number, 2: error */
            \WC_Admin_Settings::add_message(sprintf(__('Pickup point #%1$d created and selected (test rate not possible: %2$s).', 'tassi-woocommerce'), $pointId, $e->getMessage()));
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
        $key = $this->settings->cacheKey('pickup_points');
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }
        $points = PickupPoints::parseList(Plugin::instance()->client()->pickupPoints->list());
        set_transient($key, $points, 5 * MINUTE_IN_SECONDS);

        return $points;
    }

    /**
     * Countries from GET /countries, named in the admin's language: pickup point creation needs their ids.
     *
     * @return list<array{id:int,code:string,name:string}>
     */
    private function countries(): array
    {
        $language = PickupPoints::countryLanguage(function_exists('determine_locale') ? determine_locale() : get_locale());
        $key = $this->settings->cacheKey('countries_' . $language);
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }
        $client = Plugin::instance()->client();
        $countries = PickupPoints::fetchCountries(
            static fn (array $query): array => $client->request('GET', '/countries', $query),
            $language,
        );
        set_transient($key, $countries, DAY_IN_SECONDS);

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
