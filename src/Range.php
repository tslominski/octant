<?php

declare(strict_types=1);

namespace Octant;

/**
 * Zakres półotwarty w bajtach; linie i kolumny od 1, kolumny w bajtach (dokument 03, rozdział 3.4).
 * `endLine` to linia ostatniego bajtu zakresu (dokument 02, rozdział 2.2).
 */
final readonly class Range
{
    public function __construct(
        public int $startByte,
        public int $endByte,
        public int $startLine,
        public int $startColumn,
        public int $endLine,
        public int $endColumn,
    ) {
    }

    /**
     * @return array{startLine: int, startColumn: int, endLine: int, endColumn: int, startByte: int, endByte: int}
     */
    public function toArray(): array
    {
        return [
            'startLine' => $this->startLine,
            'startColumn' => $this->startColumn,
            'endLine' => $this->endLine,
            'endColumn' => $this->endColumn,
            'startByte' => $this->startByte,
            'endByte' => $this->endByte,
        ];
    }
}
