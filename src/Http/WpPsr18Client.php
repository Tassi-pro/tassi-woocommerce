<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * PSR-18 client going through wp_remote_request(): tassi-php uses it instead of Guzzle
 * or Symfony HttpClient. WordPress then handles proxies, certificates and host filters.
 * The timeout is set here (the tassi-php "timeout" option does not apply to a provided client).
 */
final class WpPsr18Client implements ClientInterface
{
    public function __construct(
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private float $timeout = 10.0,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        $result = wp_remote_request((string) $request->getUri(), [
            'method' => $request->getMethod(),
            'headers' => $headers,
            'body' => (string) $request->getBody(),
            'timeout' => $this->timeout,
            'redirection' => 0,
        ]);

        if (is_wp_error($result)) {
            // Network failure: tassi-php retries, then throws NetworkException.
            throw new WpNetworkException($result->get_error_message(), $request);
        }

        $response = $this->responses->createResponse((int) wp_remote_retrieve_response_code($result));
        foreach (wp_remote_retrieve_headers($result) as $name => $value) {
            $response = $response->withHeader((string) $name, $value);
        }

        return $response->withBody($this->streams->createStream((string) wp_remote_retrieve_body($result)));
    }
}
