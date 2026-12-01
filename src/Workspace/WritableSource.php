<?php

declare(strict_types=1);

namespace Octant\Workspace;

/**
 * Źródło plików, do którego `write()` zapisuje zmienione pliki w miejscu (dokument 03, rozdział 4.4).
 */
interface WritableSource extends FileSource
{
    /**
     * Zapis zachowuje uprawnienia pliku.
     */
    public function write(string $path, string $content): void;
}
