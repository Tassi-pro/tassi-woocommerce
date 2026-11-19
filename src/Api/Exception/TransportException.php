<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api\Exception;

/** Pas de réponse exploitable : délai dépassé, DNS, TLS, réponse non JSON… */
final class TransportException extends TassiException
{
}
