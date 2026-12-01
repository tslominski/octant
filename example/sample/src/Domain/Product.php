<?php

declare(strict_types=1);

namespace App\Domain;

class Product
{
    public const MAX_NAME_LENGTH = 120;
    private const SKU_PREFIX = 'P-';

    private string $name;
    private Money $price;
    private ?string $description = null;

    public function __construct(private int $id, string $name, Money $price)
    {
        $this->name = $name;
        $this->price = $price;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function name()
    {
        return $this->name;
    }

    public function price(): Money
    {
        return $this->price;
    }

    public function sku()
    {
        return self::SKU_PREFIX . $this->id;
    }

    public function describe(?string $description): void
    {
        $this->description = $description;
    }

    public function description(): ?string
    {
        return $this->description;
    }
}
