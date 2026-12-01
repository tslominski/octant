<?php

declare(strict_types=1);

namespace Octant\Schema;

use Octant\Attr;
use Octant\Flag;
use Octant\Role;

/**
 * Nazwa atrybutu, flagi albo roli podana enumem słownika wspólnego albo napisem.
 */
final class Names
{
    public static function of(Attr|Flag|Role|string $name): string
    {
        return is_string($name) ? $name : $name->value;
    }

    public static function ofNullable(Attr|Flag|Role|string|null $name): ?string
    {
        return $name === null ? null : self::of($name);
    }
}
