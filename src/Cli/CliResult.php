<?php

declare(strict_types=1);

namespace Octant\Cli;

/**
 * Wynik polecenia: standardowe wyjście, wyjście błędów i kod wyjścia (dokument 03, rozdział 6.5).
 */
final readonly class CliResult
{
    public const OK = 0;
    /** Brak dopasowań (`find`, `apply`) albo wpis raportu `severity: error` (`run`). */
    public const NEGATIVE = 1;
    public const ERROR = 2;

    public function __construct(
        public int $exit,
        public string $stdout = '',
        public string $stderr = '',
    ) {
    }
}
