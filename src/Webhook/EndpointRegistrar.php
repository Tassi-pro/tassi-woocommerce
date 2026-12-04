<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Webhook;

use Tassi\Exception\NotFoundException;
use Tassi\Exception\TassiException;
use Tassi\Service\WebhookEndpoints;
use Tassi\TassiClient;
use Tassi\WebhookEndpointStatus;

/**
 * Declares the shop's webhook URL at Tassi, keeping a single endpoint for it.
 * Every extra endpoint would deliver each event once more, so the stored endpoint,
 * or one already declared for this URL, is reused instead of creating another.
 */
final class EndpointRegistrar
{
    public function __construct(private TassiClient $client)
    {
    }

    /**
     * @param int|null $storedId Endpoint saved in the settings, if any.
     * @param bool $hasSecret Whether its signing secret is saved too.
     * @return array{id:int, secret:?string, created:bool} secret null = keep the saved one.
     * @throws TassiException
     */
    public function register(string $url, ?int $storedId, bool $hasSecret, string $description): array
    {
        $endpoint = $storedId !== null ? $this->get($storedId) : null;
        // Without the saved endpoint, its secret is unknown: it must be rolled.
        $secretKnown = $endpoint !== null && $hasSecret;
        $endpoint ??= $this->findByUrl($url);

        if ($endpoint === null) {
            $created = self::unwrap($this->client->webhookEndpoints->create($url, WebhookEndpoints::ALL_EVENTS, $description));

            return ['id' => self::id($created), 'secret' => self::secret($created), 'created' => true];
        }

        $id = self::id($endpoint);
        $changes = [];
        if (($endpoint['url'] ?? null) !== $url) {
            $changes['url'] = $url; // The shop moved to another address.
        }
        if (($endpoint['status'] ?? null) === WebhookEndpointStatus::DISABLED) {
            $changes['status'] = WebhookEndpointStatus::ENABLED; // Disabled by Tassi after 3 days of failures.
        }
        if (isset($endpoint['enabled_events']) && $endpoint['enabled_events'] !== WebhookEndpoints::ALL_EVENTS) {
            $changes['enabled_events'] = WebhookEndpoints::ALL_EVENTS;
        }
        if ($changes !== []) {
            $this->client->webhookEndpoints->update($id, $changes);
        }
        if ($secretKnown) {
            return ['id' => $id, 'secret' => null, 'created' => false];
        }

        return ['id' => $id, 'secret' => self::secret(self::unwrap($this->client->webhookEndpoints->rollSecret($id))), 'created' => false];
    }

    /** @return array<string,mixed>|null */
    private function get(int $id): ?array
    {
        try {
            return self::unwrap($this->client->webhookEndpoints->get($id));
        } catch (NotFoundException) {
            return null; // Deleted at Tassi in the meantime.
        }
    }

    /** @return array<string,mixed>|null */
    private function findByUrl(string $url): ?array
    {
        foreach ($this->client->webhookEndpoints->list()['webhook_endpoints'] ?? [] as $endpoint) {
            if (is_array($endpoint) && ($endpoint['url'] ?? null) === $url && is_numeric($endpoint['id'] ?? null)) {
                return $endpoint;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $response
     * @return array<string,mixed>
     */
    private static function unwrap(array $response): array
    {
        return is_array($response['webhook_endpoint'] ?? null) ? $response['webhook_endpoint'] : $response;
    }

    /** @param array<string,mixed> $endpoint */
    private static function id(array $endpoint): int
    {
        $id = (int) ($endpoint['id'] ?? 0);
        if ($id <= 0) {
            throw new TassiException('Unexpected response from Tassi: webhook endpoint without id.');
        }

        return $id;
    }

    /** @param array<string,mixed> $endpoint */
    private static function secret(array $endpoint): string
    {
        $secret = (string) ($endpoint['secret'] ?? '');
        if ($secret === '') {
            throw new TassiException('Unexpected response from Tassi: webhook endpoint without secret.');
        }

        return $secret;
    }
}
