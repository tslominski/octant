<?php

declare(strict_types=1);

namespace Octant\Tree;

/**
 * Wartość atrybutu złożonego (`type`, `returns`): test `=` porównuje cały zapis,
 * test `~=` składowe (dokument 02, rozdział 3.4).
 */
final readonly class CompositeValue implements \Stringable
{
    /**
     * @param list<string> $parts
     */
    public function __construct(
        public string $text,
        public array $parts,
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
