<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface as PsrClient;
use Tassi\Exception\ApiException as LibApiException;
use Tassi\Exception\InvalidParametersException;
use Tassi\Exception\NetworkException;
use Tassi\Exception\TassiException as LibTassiException;
use Tassi\TassiClient;
use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\InvalidRequestException;
use Tassi\WooCommerce\Api\Exception\TransportException;
use Tassi\WooCommerce\Http\WpPsr18Client;

/**
 * ClientInterface du plugin, implémentée avec la bibliothèque officielle tassi/tassi-php.
 *
 * Le reste du plugin ne connaît que ClientInterface et ses propres exceptions :
 * celles de tassi-php sont converties ici, au même endroit.
 */
final class TassiPhpClient implements ClientInterface
{
    private ?TassiClient $tassi = null;

    public function __construct(
        private string $apiKey,
        /** « sandbox » ou « production ». */
        private string $environment,
        private float $timeout,
        private string $userAgentSuffix,
        /** Client PSR-18 à utiliser à la place de wp_remote_request() : tests d'intégration hors WordPress. */
        private ?PsrClient $httpClient = null,
    ) {
    }

    public function rates(array $payload): array
    {
        return $this->call(fn (TassiClient $t): array => $t->rates->get($payload));
    }

    public function createShipment(array $payload, string $idempotencyKey, bool $international = false): array
    {
        return $this->call(fn (TassiClient $t): array => $t->shipments->create($payload, $idempotencyKey, $international));
    }

    public function confirmShipment(int $routeId, string $idempotencyKey): array
    {
        return $this->call(fn (TassiClient $t): array => $t->shipments->confirm($routeId, $idempotencyKey));
    }

    public function cancelShipment(int $shipmentId, string $idempotencyKey, ?string $reason = null): array
    {
        return $this->call(fn (TassiClient $t): array => $t->shipments->cancel($shipmentId, $reason, $idempotencyKey));
    }

    public function getPackage(int $packageId): array
    {
        return $this->call(fn (TassiClient $t): array => $t->shipments->get($packageId));
    }

    public function searchShipments(string $query): array
    {
        return $this->call(fn (TassiClient $t): array => $t->shipments->search($query));
    }

    public function createWebhookEndpoint(string $url, array $events, string $description): array
    {
        return $this->call(fn (TassiClient $t): array => $t->webhookEndpoints->create($url, $events, $description));
    }

    public function testWebhookEndpoint(int $endpointId): array
    {
        return $this->call(fn (TassiClient $t): array => $t->webhookEndpoints->test($endpointId));
    }

    public function listPickupPoints(): array
    {
        return $this->call(fn (TassiClient $t): array => $t->request('GET', '/marketplace_module/pickup_points'));
    }

    public function createPickupPoint(array $fields): array
    {
        return $this->call(fn (TassiClient $t): array => $t->pickupPoints->create($fields));
    }

    public function listCountries(): array
    {
        return $this->call(fn (TassiClient $t): array => $t->request('GET', '/countries'));
    }

    public function getShippingLabels(int $packageId): array
    {
        return $this->call(fn (TassiClient $t): array => $t->labels->list($packageId));
    }

    /**
     * @param callable(TassiClient): array<mixed> $operation
     * @return array<string,mixed>
     */
    private function call(callable $operation): array
    {
        try {
            /** @var array<string,mixed> */
            return $operation($this->client());
        } catch (InvalidParametersException $e) {
            // Refusé par tassi-php avant l'appel : messages déjà prêts pour le marchand.
            throw new InvalidRequestException(400, array_values(array_map('strval', $e->getProblems())), null);
        } catch (LibApiException $e) {
            throw ApiException::fromResponse($e->getStatusCode(), ['message' => $e->getMessages(), 'errors' => $e->getErrors()]);
        } catch (NetworkException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        } catch (LibTassiException | \InvalidArgumentException $e) {
            // Clé ou environnement refusé par la bibliothèque, réponse illisible…
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    private function client(): TassiClient
    {
        if ($this->tassi === null) {
            $factory = new Psr17Factory();
            $this->tassi = new TassiClient($this->apiKey, [
                'environment' => $this->environment,
                'http_client' => $this->httpClient ?? new WpPsr18Client($factory, $factory, $this->timeout),
                'request_factory' => $factory,
                'stream_factory' => $factory,
                'user_agent_suffix' => $this->userAgentSuffix,
            ]);
        }

        return $this->tassi;
    }
}
