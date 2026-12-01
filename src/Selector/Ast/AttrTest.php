<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

/**
 * Test atrybutu węzła: sam klucz albo klucz, operator i wartość.
 */
final readonly class AttrTest
{
    public function __construct(
        public string $key,
        public ?string $operator = null,
        public ?Value $value = null,
        public int $pos = 0,
    ) {
    }
}
