<?php

declare(strict_types=1);

namespace Octant\Language;

use Octant\Workspace\FileSource;

/**
 * Dostęp wtyczki do plików projektu przy szukaniu manifestu (dokument 03, rozdział 6.3).
 */
final class ProjectContext
{
    /** @var array<string, ?string> */
    private array $cache = [];

    public function __construct(
        private readonly FileSource $source,
    ) {
    }

    /**
     * Treść pliku o ścieżce względnej albo null, gdy pliku nie ma.
     */
    public function read(string $path): ?string
    {
        if (!array_key_exists($path, $this->cache)) {
            $this->cache[$path] = $this->source->has($path) ? $this->source->read($path) : null;
        }

        return $this->cache[$path];
    }

    /**
     * Pierwszy plik o podanej nazwie, szukany od katalogu pliku w górę do korzenia.
     *
     * @return ?array{string, string} ścieżka i treść
     */
    public function nearest(string $fromPath, string $fileName): ?array
    {
        $dir = dirname($fromPath);
        while (true) {
            $candidate = ($dir === '.' || $dir === '') ? $fileName : $dir . '/' . $fileName;
            $content = $this->read($candidate);
            if ($content !== null) {
                return [$candidate, $content];
            }
            if ($dir === '.' || $dir === '') {
                return null;
            }
            $dir = dirname($dir);
        }
    }
}
