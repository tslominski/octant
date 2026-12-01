<?php

declare(strict_types=1);

namespace Octant\Workspace;

/**
 * Dane pliku dostępne wtyczce języka przy wykrywaniu języka i wersji (dokument 03, rozdział 6.2).
 */
interface FileInfo
{
    /** Ścieżka względem korzenia obszaru roboczego. */
    public function path(): string;

    public function fileName(): string;

    /** Tekst po ostatniej kropce nazwy; pusty, gdy kropka jest pierwszym znakiem nazwy albo jej nie ma. */
    public function extension(): string;

    public function content(): string;
}
