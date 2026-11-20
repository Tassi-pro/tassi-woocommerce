<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api;

use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\TransportException;

/**
 * Client Tassi basé sur l'API HTTP de WordPress (wp_remote_request).
 * Une instance par compte, sans état global.
 */
final class WpHttpClient implements ClientInterface
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout,
        private string $userAgent,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function rates(array $payload): array
    {
        return $this->request('POST', '/rates', $payload);
    }

    public function createShipment(array $payload, string $idempotencyKey): array
    {
        return $this->request('POST', '/shipments', $payload, $idempotencyKey);
    }

    public function confirmShipment(int $routeId, string $idempotencyKey): array
    {
        return $this->request('POST', '/shipments/confirm', ['route_id' => $routeId], $idempotencyKey);
    }

    public function cancelShipment(int $shipmentId, string $idempotencyKey, ?string $reason = null): array
    {
        return $this->request('POST', "/shipments/{$shipmentId}/cancel", $reason === null ? [] : ['reason' => $reason], $idempotencyKey);
    }

    public function getPackage(int $packageId): array
    {
        return $this->request('GET', "/packages/{$packageId}");
    }

    public function searchShipments(string $query): array
    {
        return $this->request('GET', '/shipments/search?' . http_build_query(['q' => $query]));
    }

    public function createWebhookEndpoint(string $url, array $events, string $description): array
    {
        return $this->request('POST', '/webhook_endpoints', ['url' => $url, 'description' => $description, 'enabled_events' => $events]);
    }

    public function testWebhookEndpoint(int $endpointId): array
    {
        return $this->request('POST', "/webhook_endpoints/{$endpointId}/test", []);
    }

    public function getShippingLabels(int $packageId): array
    {
        return $this->request('GET', "/packages/{$packageId}/shipping_labels");
    }

    /**
     * Les appels avec Idempotency-Key sont réessayés sur délai dépassé ou 5xx :
     * la même clé garantit que Tassi rejoue la première réponse au lieu de recréer.
     *
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        $args = ['method' => $method, 'timeout' => $this->timeout, 'redirection' => 0];
        if ($body !== null && $method !== 'GET') {
            $headers['Content-Type'] = 'application/json';
            $args['body'] = (string) wp_json_encode((object) $body);
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $args['headers'] = $headers;

        $maxAttempts = $idempotencyKey !== null ? self::MAX_ATTEMPTS : 1;
        for ($attempt = 1; ; $attempt++) {
            $response = wp_remote_request($this->baseUrl . $path, $args);

            if (is_wp_error($response)) {
                if ($attempt < $maxAttempts) {
                    $this->backoff($attempt);
                    continue;
                }
                throw new TransportException(sprintf('%s %s : %s', $method, $path, $response->get_error_message()));
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status >= 500 && $attempt < $maxAttempts) {
                $this->backoff($attempt);
                continue;
            }

            $raw = (string) wp_remote_retrieve_body($response);
            $decoded = $raw === '' ? [] : json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);

            if ($status >= 200 && $status < 300) {
                if (!is_array($decoded)) {
                    throw new TransportException(sprintf('%s %s : réponse %d non JSON', $method, $path, $status));
                }

                return $decoded;
            }

            throw ApiException::fromResponse($status, $decoded);
        }
    }

    private function backoff(int $attempt): void
    {
        usleep(250_000 * (2 ** ($attempt - 1))); // 0,25 s puis 0,5 s
    }
}
