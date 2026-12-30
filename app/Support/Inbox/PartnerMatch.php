<?php

namespace App\Support\Inbox;

/**
 * Erkannter Geschäftspartner zu einem Absender.
 */
final readonly class PartnerMatch
{
    public const KIND_CUSTOMER = 'customer';

    public const KIND_SUPPLIER = 'supplier';

    public const SOURCE_ADDRESS = 'address';

    public const SOURCE_DOMAIN = 'domain';

    public const SOURCE_NAME = 'name';

    public const SOURCE_MANUAL = 'manual';

    public function __construct(
        public string $kind,
        public int $id,
        public string $name,
        public string $source,
    ) {}

    public function customerId(): ?int
    {
        return $this->kind === self::KIND_CUSTOMER ? $this->id : null;
    }

    public function supplierId(): ?int
    {
        return $this->kind === self::KIND_SUPPLIER ? $this->id : null;
    }

    public function is(string $kind): bool
    {
        return $this->kind === $kind;
    }
}
