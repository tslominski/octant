<?php

declare(strict_types=1);

namespace Octant\Language;

/**
 * Wersja minimalna i maksymalna (dokument 03, rozdział 6.3). Wersja dokładna ma obie równe.
 */
final readonly class VersionSpan
{
    public function __construct(
        public string $min,
        public string $max,
    ) {
    }

    public static function exact(string $version): self
    {
        return new self($version, $version);
    }
}
