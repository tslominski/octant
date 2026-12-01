<?php

declare(strict_types=1);

namespace App\Domain;

final class Money
{
    public const DEFAULT_CURRENCY = 'EUR';

    public function __construct(
        private int $amount,
        private string $currency = self::DEFAULT_CURRENCY,
    ) {
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function add(Money $other): Money
    {
        return new Money($this->amount + $other->amount, $this->currency);
    }

    public function multiply(int $factor): Money
    {
        return new Money($this->amount * $factor, $this->currency);
    }
}
