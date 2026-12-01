<?php

declare(strict_types=1);

namespace Octant;

use Octant\Workspace\DirectorySource;
use Octant\Workspace\MemorySource;

/**
 * Otwarcie obszaru roboczego (dokument 03, rozdział 3.1).
 */
final class Octant
{
    /** Wersja biblioteki; wchodzi do klucza wpisów indeksu (dokument 03, rozdział 9, zasada 1). */
    public const VERSION = '0.1.0';

    /**
     * Nie czyta plików; drzewo `dir`/`file` powstaje przy pierwszym zapytaniu.
     */
    public static function open(string $root): Workspace
    {
        return new Workspace(new DirectorySource($root));
    }

    /**
     * @param array<string, string> $files ścieżka względna → treść
     */
    public static function fromFiles(array $files): Workspace
    {
        return new Workspace(new MemorySource($files));
    }

    public static function fromString(string $code, string $lang = 'php'): Workspace
    {
        return new Workspace(new MemorySource(['input.' . $lang => $code]));
    }
}
