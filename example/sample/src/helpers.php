<?php

declare(strict_types=1);

function format_price(int $amount, string $currency = 'EUR'): string
{
    return number_format($amount / 100, 2, ',', ' ') . ' ' . $currency;
}

function debug_value($value)
{
    var_dump($value);

    return $value;
}
