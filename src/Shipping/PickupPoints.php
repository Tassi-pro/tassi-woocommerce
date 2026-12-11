<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

/**
 * Tassi pickup points and countries: reading API responses and validating the creation form.
 * Plain PHP (testable without WordPress).
 */
final class PickupPoints
{
    /**
     * @param array<mixed> $response GET /marketplace_module/pickup_points
     * @return list<array{id:int,name:string,address:string,city:string,country_id:int,serviceable:bool,active:bool}>
     */
    public static function parseList(array $response): array
    {
        $points = [];
        foreach ((array) ($response['pickup_points'] ?? []) as $point) {
            if (!is_array($point) || !is_numeric($point['id'] ?? null)) {
                continue;
            }
            $points[] = [
                'id' => (int) $point['id'],
                'name' => (string) ($point['name'] ?? ''),
                'address' => (string) ($point['address'] ?? ''),
                'city' => (string) ($point['city'] ?? ''),
                'country_id' => (int) ($point['country_id'] ?? 0),
                'serviceable' => ($point['serviceable'] ?? false) === true,
                'active' => ($point['is_active'] ?? true) !== false,
            ];
        }

        return $points;
    }

    /** Page size asked to GET /countries: every country in one call on recent API versions. */
    public const COUNTRIES_PER_PAGE = 300;

    /** Guard against an API that would always announce a next page. */
    private const MAX_COUNTRY_PAGES = 20;

    /**
     * Every available country, page after page: older API versions ignore per_page
     * and return 25 countries per page.
     *
     * @param callable(array<string,int|string>): array<mixed> $fetch Calls GET /countries with this query.
     * @param string $language "fr" or "en", see countryLanguage().
     * @return list<array{id:int,code:string,name:string}>
     */
    public static function fetchCountries(callable $fetch, string $language): array
    {
        $all = [];
        for ($page = 1; $page <= self::MAX_COUNTRY_PAGES; $page++) {
            $response = $fetch(['page' => $page, 'per_page' => self::COUNTRIES_PER_PAGE, 'locale' => $language]);
            foreach ((array) ($response['countries'] ?? []) as $country) {
                $all[] = $country;
            }
            if (empty($response['meta']['next_page'])) {
                break;
            }
        }

        return self::parseCountries(['countries' => $all]);
    }

    /** Tassi names countries in French and English: "fr_FR" → "fr", any other locale → "en". */
    public static function countryLanguage(string $wpLocale): string
    {
        return str_starts_with(strtolower($wpLocale), 'fr') ? 'fr' : 'en';
    }

    /**
     * Countries available at Tassi, sorted by name.
     *
     * @param array<mixed> $response GET /countries
     * @return list<array{id:int,code:string,name:string}>
     */
    public static function parseCountries(array $response): array
    {
        $countries = [];
        foreach ((array) ($response['countries'] ?? []) as $country) {
            if (!is_array($country) || !is_numeric($country['id'] ?? null) || !is_string($country['code'] ?? null)) {
                continue;
            }
            if (($country['available'] ?? true) === false) {
                continue;
            }
            $countries[] = [
                'id' => (int) $country['id'],
                'code' => strtoupper($country['code']),
                'name' => trim(($country['flag_emoji'] ?? '') . ' ' . ($country['name'] ?? $country['name_fr'] ?? $country['code'])),
            ];
        }
        usort($countries, static fn (array $a, array $b): int => strcmp(self::withoutFlag($a['name']), self::withoutFlag($b['name'])));

        return $countries;
    }

    /** "🇧🇯 Benin" → "Benin". */
    public static function withoutFlag(string $name): string
    {
        return (string) preg_replace('/^\X\s/u', '', $name);
    }

    /**
     * Checks the creation form and builds the body Tassi expects.
     *
     * @param array<string,mixed> $input Entered values (name, address, city, country_id, phone, latitude, longitude, open, close)
     * @param list<string> $problems Filled with the errors to display.
     * @return array<string,mixed>|null
     */
    public static function buildCreatePayload(array $input, array &$problems): ?array
    {
        $problems = [];
        $text = static fn (string $key): string => trim((string) ($input[$key] ?? ''));

        $required = [
            'name' => __('Enter the name of the pickup point.', 'tassi-woocommerce'),
            'address' => __('Enter the address of the pickup point.', 'tassi-woocommerce'),
            'city' => __('Enter the city of the pickup point.', 'tassi-woocommerce'),
            'phone' => __('Enter the phone number of the pickup point.', 'tassi-woocommerce'),
        ];
        foreach ($required as $key => $message) {
            if ($text($key) === '') {
                $problems[] = $message;
            }
        }
        $countryId = (int) ($input['country_id'] ?? 0);
        if ($countryId <= 0) {
            $problems[] = __('Choose the country of the pickup point.', 'tassi-woocommerce');
        }

        $lat = self::coordinate($text('latitude'));
        $lng = self::coordinate($text('longitude'));
        if ($lat === null || $lat < -90 || $lat > 90) {
            $problems[] = __('The latitude must be a number between -90 and 90 (e.g. 6.3654).', 'tassi-woocommerce');
        }
        if ($lng === null || $lng < -180 || $lng > 180) {
            $problems[] = __('The longitude must be a number between -180 and 180 (e.g. 2.4183).', 'tassi-woocommerce');
        }
        if ($lat === 0.0 && $lng === 0.0) {
            $problems[] = __('The coordinates 0, 0 do not point to your warehouse.', 'tassi-woocommerce');
        }

        $open = preg_match('/^\d{2}:\d{2}$/', $text('open')) ? $text('open') : '08:00';
        $close = preg_match('/^\d{2}:\d{2}$/', $text('close')) ? $text('close') : '18:00';

        if ($problems !== []) {
            return null;
        }

        return [
            'name' => $text('name'),
            'address' => $text('address'),
            'city' => $text('city'),
            'country_id' => $countryId,
            'phone' => $text('phone'),
            'latitude' => $lat,
            'longitude' => $lng,
            'collection_hours' => ['open' => $open, 'close' => $close, 'days' => ['mon', 'tue', 'wed', 'thu', 'fri']],
        ];
    }

    /** "6,3654" or "6.3654" → 6.3654; null when it is not a number. */
    public static function coordinate(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? (float) $value : null;
    }
}
