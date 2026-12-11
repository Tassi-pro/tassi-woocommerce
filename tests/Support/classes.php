<?php

declare(strict_types=1);

/*
 * Minimal WordPress and WooCommerce classes for the unit tests: only what the plugin calls.
 * get_*() methods not written out read the $data array given to the constructor.
 */

class WP_Error
{
    public function __construct(private string $code = '', private string $message = '')
    {
    }

    public function get_error_message(): string
    {
        return $this->message;
    }
}

class WP_REST_Request
{
    /** @param array<string,string> $headers */
    public function __construct(private string $body = '', private array $headers = [])
    {
    }

    public function get_body(): string
    {
        return $this->body;
    }

    public function get_header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }
}

class WP_REST_Response
{
    public function __construct(public mixed $data = null, public int $status = 200)
    {
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

class WC_Product
{
    /**
     * @param array<string,mixed> $data
     * @param array<string,string> $meta
     */
    public function __construct(private int $id, private array $data = [], private array $meta = [])
    {
    }

    public function get_id(): int
    {
        return $this->id;
    }

    public function get_meta(string $key): string
    {
        return $this->meta[$key] ?? '';
    }

    public function needs_shipping(): bool
    {
        return true;
    }

    public function is_type(string $type): bool
    {
        return false;
    }

    public function get_parent_id(): int
    {
        return 0;
    }

    /** @param array<mixed> $args */
    public function __call(string $name, array $args): mixed
    {
        return $this->data[substr($name, 4)] ?? '';
    }
}

class WC_Order_Item_Product
{
    public function __construct(private WC_Product $product, private int $quantity, private float $total)
    {
    }

    public function get_product(): WC_Product
    {
        return $this->product;
    }

    public function get_quantity(): int
    {
        return $this->quantity;
    }

    public function get_total(): float
    {
        return $this->total;
    }
}

class WC_Order_Item_Shipping
{
    /** @param array<string,string> $meta */
    public function __construct(private string $methodId, private array $meta = [])
    {
    }

    public function get_method_id(): string
    {
        return $this->methodId;
    }

    public function get_meta(string $key): string
    {
        return $this->meta[$key] ?? '';
    }

    public function get_total(): string
    {
        return $this->meta['total'] ?? '0';
    }
}

class WC_Order
{
    /** @var array<string,string> */
    public array $meta = [];
    /** @var list<string> */
    public array $notes = [];
    public string $status = 'processing';

    /**
     * @param array<string,mixed> $data Values returned by get_<key>()
     * @param list<WC_Order_Item_Product> $items
     * @param list<WC_Order_Item_Shipping> $shipping
     */
    public function __construct(private int $id, private array $data = [], private array $items = [], private array $shipping = [])
    {
    }

    public function get_id(): int
    {
        return $this->id;
    }

    public function get_meta(string $key): string
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data(string $key, string $value): void
    {
        $this->meta[$key] = $value;
    }

    public function delete_meta_data(string $key): void
    {
        unset($this->meta[$key]);
    }

    public function save(): int
    {
        return $this->id;
    }

    public function add_order_note(string $note): int
    {
        $this->notes[] = $note;

        return count($this->notes);
    }

    /** @param string|list<string> $status */
    public function has_status(string|array $status): bool
    {
        return in_array($this->status, (array) $status, true);
    }

    public function update_status(string $status, string $note = ''): bool
    {
        $this->status = $status;
        if ($note !== '') {
            $this->notes[] = $note;
        }

        return true;
    }

    /** @return list<WC_Order_Item_Product> */
    public function get_items(): array
    {
        return $this->items;
    }

    /** @return list<WC_Order_Item_Shipping> */
    public function get_shipping_methods(): array
    {
        return $this->shipping;
    }

    /** @param array<mixed> $args */
    public function __call(string $name, array $args): mixed
    {
        return $this->data[substr($name, 4)] ?? '';
    }
}

/** Parent of TassiShippingMethod: loaded as soon as TassiShippingMethod::ID is read. */
class WC_Shipping_Method
{
}
