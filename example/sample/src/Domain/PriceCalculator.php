<?php

declare(strict_types=1);

namespace App\Domain;

use App\Infrastructure\Logger;

class PriceCalculator
{
    public function __construct(private Logger $logger)
    {
    }

    public function withTax(Money $net, int $taxPercent): Money
    {
        $gross = $this->round($net->amount() * (100 + $taxPercent) / 100);
        $this->logger->info('Cena brutto: ' . $gross);

        return new Money($gross, $net->currency());
    }

    private function round(float $value): int
    {
        return (int) round($value);
    }

    private function legacyRound(float $value): int
    {
        return (int) floor($value + 0.5);
    }
}
