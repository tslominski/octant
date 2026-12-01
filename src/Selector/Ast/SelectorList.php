<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

use Octant\Selector\Printer;

final readonly class SelectorList implements \Stringable
{
    /**
     * @param non-empty-list<ComplexSelector> $selectors
     */
    public function __construct(
        public array $selectors,
    ) {
    }

    /**
     * Zapis tekstowy; ponowne sparsowanie daje to samo drzewo (dokument 03, rozdział 3.3).
     */
    public function __toString(): string
    {
        return Printer::selectorList($this);
    }
}
