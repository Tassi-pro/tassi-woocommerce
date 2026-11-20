<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api\Exception;

/**
 * Erreur renvoyée par l'API, au format {message, errors}.
 * `message` peut être une chaîne ou une liste : on garde les deux formes.
 */
class ApiException extends TassiException
{
    /**
     * @param list<string> $messages
     * @param mixed $errors
     */
    public function __construct(
        public readonly int $status,
        public readonly array $messages,
        public readonly mixed $errors = null,
    ) {
        parent::__construct(sprintf('Tassi API %d : %s', $status, implode(' ; ', $messages) ?: 'erreur sans message'), $status);
    }

    /**
     * Messages + détail du champ `errors`, lisible par un marchand.
     * Ex. : « Customer invalid (customer.email : is invalid ; customer.phone_number : can't be blank) ».
     */
    public function describe(): string
    {
        $text = implode(' ; ', $this->messages) ?: sprintf('erreur %d', $this->status);
        $details = [];
        if (is_array($this->errors)) {
            foreach ($this->errors as $field => $value) {
                $values = is_array($value) ? array_filter($value, 'is_scalar') : [$value];
                $values = array_map('strval', $values);
                $details[] = is_string($field) ? $field . ' : ' . implode(', ', $values) : implode(', ', $values);
            }
        } elseif (is_string($this->errors) && $this->errors !== '') {
            $details[] = $this->errors;
        }

        return $details === [] ? $text : $text . ' (' . implode(' ; ', $details) . ')';
    }

    /** @param mixed $body */
    public static function fromResponse(int $status, mixed $body): self
    {
        $message = is_array($body) ? ($body['message'] ?? null) : null;
        $messages = match (true) {
            is_string($message) => [$message],
            is_array($message) => array_values(array_map('strval', array_filter($message, 'is_scalar'))),
            default => [],
        };
        $errors = is_array($body) ? ($body['errors'] ?? null) : null;

        return match ($status) {
            400 => new InvalidRequestException($status, $messages, $errors),
            401 => new AuthenticationException($status, $messages, $errors),
            403 => new PermissionException($status, $messages, $errors),
            404 => new NotFoundException($status, $messages, $errors),
            422 => new BusinessRuleException($status, $messages, $errors),
            default => new self($status, $messages, $errors),
        };
    }
}
