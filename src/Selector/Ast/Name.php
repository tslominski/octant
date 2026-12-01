<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

/**
 * Nazwa flagi albo roli z pozycją w tekście selektora.
 */
final readonly class Name
{
    public function __construct(
        public string $text,
        public int $pos = 0,
    ) {
    }
}
