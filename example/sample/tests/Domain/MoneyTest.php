<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(300, (new Money(100))->add(new Money(200))->amount());
    }
}
