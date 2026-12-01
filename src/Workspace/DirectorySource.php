<?php

declare(strict_types=1);

namespace Octant\Workspace;

final class DirectorySource implements WritableSource
{
    private readonly string $root;
    /** @var ?list<string> */
    private ?array $files = null;
    /** @var list<string> */
    private array $dirs = [];

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException(sprintf('Katalog "%s" nie istnieje.', $root));
        }
        $this->root = $real;
    }

    public function files(): array
    {
        if ($this->files === null) {
            $this->files = [];
            $this->scan('');
        }

        return $this->files;
    }

    public function dirs(): array
    {
        $this->files();

        return $this->dirs;
    }

    public function has(string $path): bool
    {
        return is_file($this->root . '/' . $path);
    }

    public function read(string $path): string
    {
        $content = @file_get_contents($this->root . '/' . $path);
        if ($content === false) {
            throw new \RuntimeException(sprintf('Nie można odczytać pliku "%s".', $path));
        }

        return $content;
    }

    public function write(string $path, string $content): void
    {
        self::writeFile($this->root . '/' . $path, $content);
    }

    /**
     * Plik tymczasowy w katalogu docelowym, potem `rename()`: czytelnik nie zobaczy pliku zapisanego w połowie.
     */
    public static function writeFile(string $target, string $content): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Nie można utworzyć katalogu "%s".', $dir));
        }
        $temporary = tempnam($dir, '.octant-');
        if ($temporary === false || file_put_contents($temporary, $content) === false) {
            throw new \RuntimeException(sprintf('Nie można zapisać pliku "%s".', $target));
        }
        // tempnam() tworzy plik z uprawnieniami 0600; nowy plik dostaje uprawnienia według umask.
        chmod($temporary, is_file($target) ? (int) fileperms($target) & 0o7777 : 0o666 & ~umask());
        if (!rename($temporary, $target)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('Nie można zapisać pliku "%s".', $target));
        }
    }

    public function size(string $path): int
    {
        return (int) filesize($this->root . '/' . $path);
    }

    public function mtime(string $path): float
    {
        return (float) filemtime($this->root . '/' . $path);
    }

    public function ctime(string $path): float
    {
        return (float) filectime($this->root . '/' . $path);
    }

    public function stamp(string $path): ?string
    {
        $stat = @stat($this->root . '/' . $path);

        return $stat === false ? null : $this->root . "\0" . $stat['size'] . "\0" . $stat['mtime'];
    }

    public function executable(string $path): bool
    {
        return ((int) fileperms($this->root . '/' . $path) & 0o111) !== 0;
    }

    private function scan(string $relative): void
    {
        $absolute = $relative === '' ? $this->root : $this->root . '/' . $relative;
        foreach (scandir($absolute) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $relative === '' ? $name : $relative . '/' . $name;
            $full = $this->root . '/' . $path;
            if (is_link($full)) {
                // Dowiązanie może wskazywać przodka; drzewo obszaru roboczego nie może mieć cykli.
                continue;
            }
            if (is_dir($full)) {
                $this->dirs[] = $path;
                $this->scan($path);
            } elseif (is_file($full)) {
                $this->files[] = $path;
            }
        }
    }
}
