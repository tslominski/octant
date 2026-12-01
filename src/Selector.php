<?php

declare(strict_types=1);

namespace Octant;

use Octant\Selector\Ast\SelectorList;

/**
 * Skompilowany, niezmienny selektor (dokument 03, rozdział 2).
 */
final readonly class Selector implements \Stringable
{
    public function __construct(
        private SelectorList $tree,
    ) {
    }

    public function tree(): SelectorList
    {
        return $this->tree;
    }

    /**
     * Zapis tekstowy w formie podstawowej; ponowna kompilacja daje to samo drzewo.
     */
    public function __toString(): string
    {
        return (string) $this->tree;
    }
}
