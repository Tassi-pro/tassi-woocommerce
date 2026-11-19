<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api\Exception;

/** 400 — entrée invalide (ou JSON mal formé). Ne pas réessayer. */
final class InvalidRequestException extends ApiException
{
}
