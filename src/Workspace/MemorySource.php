<?php

declare(strict_types=1);

namespace Octant\Workspace;

final class MemorySource implements WritableSource
{
    private float $created;

    /**
     * @param array<string, string> $files ścieżka → treść
     */
    public function __construct(
        private array $files,
    ) {
        $this->created = (float) time();
    }

    public function files(): array
    {
        return array_map(strval(...), array_keys($this->files));
    }

    public function dirs(): array
    {
        $dirs = [];
        foreach (array_keys($this->files) as $path) {
            $dir = dirname((string) $path);
            while ($dir !== '.' && $dir !== '' && !isset($dirs[$dir])) {
                $dirs[$dir] = true;
                $dir = dirname($dir);
            }
        }

        return array_map(strval(...), array_keys($dirs));
    }

    public function has(string $path): bool
    {
        return isset($this->files[$path]);
    }

    public function read(string $path): string
    {
        return $this->files[$path] ?? throw new \RuntimeException(sprintf('Brak pliku "%s" w obszarze roboczym.', $path));
    }

    public function write(string $path, string $content): void
    {
        $this->files[$path] = $content;
    }

    public function size(string $path): int
    {
        return strlen($this->read($path));
    }

    public function mtime(string $path): float
    {
        return $this->created;
    }

    public function ctime(string $path): float
    {
        return $this->created;
    }

    public function stamp(string $path): ?string
    {
        return null;
    }

    public function executable(string $path): bool
    {
        return false;
    }
}
