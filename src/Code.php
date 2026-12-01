<?php

declare(strict_types=1);

namespace Octant;

use Octant\Build\Fragment;

/**
 * Budowniczy nowego kodu (dokument 03, rozdział 13): `Code::class('Money')->method('of')…`.
 * Metody rodzajów mają te same nazwy co w wariancie funkcyjnym zapytań; argumenty nazwane
 * ustawiają atrybuty: `Code::param('amount', type: 'int')`.
 *
 * @method static Fragment namespace(?string $name = null, string|array|null ...$attributes)
 * @method static Fragment import(string $name, string|array|null ...$attributes)
 * @method static Fragment class(?string $name = null, string|array|null ...$attributes)
 * @method static Fragment interface(string $name, string|array|null ...$attributes)
 * @method static Fragment trait(string $name, string|array|null ...$attributes)
 * @method static Fragment enum(string $name, string|array|null ...$attributes)
 * @method static Fragment enumCase(string $name, string|array|null ...$attributes)
 * @method static Fragment function(string $name, string|array|null ...$attributes)
 * @method static Fragment method(string $name, string|array|null ...$attributes)
 * @method static Fragment param(string $name, string|array|null ...$attributes)
 * @method static Fragment property(string $name, string|array|null ...$attributes)
 * @method static Fragment const(string $name, string|array|null ...$attributes)
 */
final class Code
{
    /**
     * @param array<int|string, mixed> $arguments
     */
    public static function __callStatic(string $method, array $arguments): Fragment
    {
        return Fragment::create(Fragment::kindOfMethod($method), $arguments);
    }

    /**
     * Rodzaj podany napisem: `Code::kind('trait-use', 'Timestamps')`.
     */
    public static function kind(string $kind, mixed ...$arguments): Fragment
    {
        return Fragment::create($kind, $arguments);
    }
}
