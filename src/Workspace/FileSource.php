<?php

declare(strict_types=1);

namespace Octant\Workspace;

/**
 * Źródło plików obszaru roboczego: katalog albo pliki w pamięci (dokument 03, rozdział 3.1).
 * Ścieżki są względne wobec korzenia, z separatorem `/`.
 */
interface FileSource
{
    /** @return list<string> */
    public function files(): array;

    /** @return list<string> katalogi, także puste */
    public function dirs(): array;

    public function has(string $path): bool;

    public function read(string $path): string;

    public function size(string $path): int;

    /** Sekundy epoki Unix. */
    public function mtime(string $path): float;

    public function ctime(string $path): float;

    public function executable(string $path): bool;

    /**
     * Znacznik stanu pliku dla szybkiego testu wpisu indeksu (dokument 03, rozdział 9, zasada 1):
     * korzeń, rozmiar i czas modyfikacji. Null, gdy źródło nie pozwala rozpoznać zmiany bez
     * czytania treści; indeks porównuje wtedy skrót treści.
     */
    public function stamp(string $path): ?string;
}
