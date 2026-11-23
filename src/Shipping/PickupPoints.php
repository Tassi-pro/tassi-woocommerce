<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

/**
 * Points de collecte et pays Tassi : lecture des réponses de l'API et validation du formulaire.
 * PHP pur (testable sans WordPress).
 */
final class PickupPoints
{
    /**
     * @param array<string,mixed> $response GET /marketplace_module/pickup_points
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

    /**
     * Pays disponibles chez Tassi, triés par nom.
     *
     * @param array<string,mixed> $response GET /countries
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
        usort($countries, static fn (array $a, array $b): int => strcmp((string) preg_replace('/^\X\s/u', '', $a['name']), (string) preg_replace('/^\X\s/u', '', $b['name'])));

        return $countries;
    }

    /**
     * Vérifie le formulaire de création et construit le corps attendu par Tassi.
     *
     * @param array<string,mixed> $input Valeurs saisies (name, address, city, country_id, phone, latitude, longitude, open, close)
     * @param list<string> $problems Rempli avec les erreurs à afficher.
     * @return array<string,mixed>|null
     */
    public static function buildCreatePayload(array $input, array &$problems): ?array
    {
        $problems = [];
        $text = static fn (string $key): string => trim((string) ($input[$key] ?? ''));

        foreach (['name' => 'le nom', 'address' => 'l\'adresse', 'city' => 'la ville', 'phone' => 'le téléphone'] as $key => $label) {
            if ($text($key) === '') {
                $problems[] = sprintf('Indiquez %s du point de collecte.', $label);
            }
        }
        $countryId = (int) ($input['country_id'] ?? 0);
        if ($countryId <= 0) {
            $problems[] = 'Choisissez le pays du point de collecte.';
        }

        $lat = self::coordinate($text('latitude'));
        $lng = self::coordinate($text('longitude'));
        if ($lat === null || $lat < -90 || $lat > 90) {
            $problems[] = 'La latitude doit être un nombre entre -90 et 90 (ex. 6.3654).';
        }
        if ($lng === null || $lng < -180 || $lng > 180) {
            $problems[] = 'La longitude doit être un nombre entre -180 et 180 (ex. 2.4183).';
        }
        if ($lat === 0.0 && $lng === 0.0) {
            $problems[] = 'Les coordonnées 0, 0 ne désignent pas votre entrepôt.';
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

    /** « 6,3654 » ou « 6.3654 » → 6.3654 ; null si ce n'est pas un nombre. */
    public static function coordinate(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? (float) $value : null;
    }
}
