<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

final readonly class Pseudo
{
    /**
     * @param list<Value> $args
     * @param bool        $hasParens rozróżnia `:nth` od `:nth(…)`; potrzebne walidacji i zapisowi tekstowemu
     * @param int         $pos       pozycja znaku `:`
     */
    public function __construct(
        public string $name,
        public array $args = [],
        public bool $hasParens = false,
        public int $pos = 0,
    ) {
    }
}
