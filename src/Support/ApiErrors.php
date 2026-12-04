<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Support;

use Tassi\Exception\ApiException;
use Tassi\Exception\IdempotencyException;
use Tassi\Exception\NetworkException;
use Tassi\Exception\RateLimitException;
use Tassi\Exception\ServerException;

/**
 * Helpers around the tassi-php exceptions.
 */
final class ApiErrors
{
    /**
     * Worth trying again later with the same Idempotency-Key: network failure, 5xx, 429,
     * or 409 on a keyed request (the same key is still being processed by Tassi).
     */
    public static function isTemporary(\Throwable $e): bool
    {
        return $e instanceof NetworkException
            || $e instanceof IdempotencyException
            || $e instanceof RateLimitException
            || $e instanceof ServerException;
    }

    /**
     * Messages plus the detail of the `errors` field, readable by a merchant.
     * E.g. "Customer invalid (customer.email: is invalid; customer.phone_number: can't be blank)".
     */
    public static function describe(\Throwable $e): string
    {
        if (!$e instanceof ApiException) {
            return $e->getMessage();
        }
        $text = implode('; ', $e->getMessages()) ?: sprintf('HTTP %d', $e->getStatusCode());
        $details = [];
        foreach ($e->getErrors() as $field => $value) {
            $values = is_array($value) ? array_filter($value, 'is_scalar') : [$value];
            $values = implode(', ', array_map('strval', $values));
            $details[] = is_string($field) ? $field . ': ' . $values : $values;
        }

        return $details === [] ? $text : $text . ' (' . implode('; ', $details) . ')';
    }
}
