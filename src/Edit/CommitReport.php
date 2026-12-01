<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Raport zatwierdzenia (dokument 03, rozdział 5.3).
 */
final readonly class CommitReport
{
    /**
     * @param list<string>   $files   pliki zmienione przez zatwierdzenie
     * @param list<TextEdit> $skipped edycje pominięte, bo leżały wewnątrz zakresu innej edycji
     */
    public function __construct(
        public array $files = [],
        public array $skipped = [],
    ) {
    }
}
