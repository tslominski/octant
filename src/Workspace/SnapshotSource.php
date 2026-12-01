<?php

declare(strict_types=1);

namespace Octant\Workspace;

/**
 * Migawka obszaru roboczego (dokument 03, rozdział 4.3): treść plików odczytana ze źródła
 * i treść nadana przez zatwierdzone zmiany. Źródła nie zmienia; robi to dopiero `flush()`.
 */
final class SnapshotSource implements FileSource
{
    /** @var array<string, string> treść odczytana ze źródła przy pierwszym użyciu pliku */
    private array $read = [];
    /** @var array<string, string> treść po zatwierdzonych zmianach */
    private array $committed = [];
    /** @var array<string, float> pliki utworzone w migawce, których nie ma w źródle: ścieżka → czas utworzenia */
    private array $created = [];

    public function __construct(
        private readonly FileSource $base,
    ) {
    }

    public function files(): array
    {
        return [...$this->base->files(), ...array_map(strval(...), array_keys($this->created))];
    }

    public function dirs(): array
    {
        $dirs = array_fill_keys($this->base->dirs(), true);
        foreach (array_keys($this->created) as $path) {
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
        return isset($this->committed[$path]) || $this->base->has($path);
    }

    public function read(string $path): string
    {
        return $this->committed[$path] ?? ($this->read[$path] ??= $this->base->read($path));
    }

    public function size(string $path): int
    {
        return isset($this->committed[$path]) ? strlen($this->committed[$path]) : $this->base->size($path);
    }

    public function mtime(string $path): float
    {
        return $this->created[$path] ?? $this->base->mtime($path);
    }

    public function ctime(string $path): float
    {
        return $this->created[$path] ?? $this->base->ctime($path);
    }

    public function stamp(string $path): ?string
    {
        // Treść nadana przez zatwierdzenie nie zmienia rozmiaru ani czasu pliku w źródle.
        return isset($this->committed[$path]) || isset($this->created[$path]) ? null : $this->base->stamp($path);
    }

    public function executable(string $path): bool
    {
        return !isset($this->created[$path]) && $this->base->executable($path);
    }

    /**
     * Nowa migawka z podaną treścią plików; bieżąca zostaje bez zmian.
     *
     * @param array<string, string> $contents
     */
    public function with(array $contents): self
    {
        $next = clone $this;
        foreach ($contents as $path => $content) {
            if (!$this->has($path)) {
                $next->created[$path] = microtime(true);
            } elseif (!isset($this->created[$path])) {
                $next->read[$path] ??= $this->read($path);
            }
            $next->committed[$path] = $content;
        }

        return $next;
    }

    /**
     * Strażnik zatwierdzenia: czy plik w źródle ma inną treść niż odczytana do migawki.
     */
    public function changedOutside(string $path): bool
    {
        if (isset($this->created[$path])) {
            // Plik utworzony w migawce nie ma treści odniesienia; plik, który pojawił się w źródle pod tą ścieżką, jest zmianą z zewnątrz.
            return $this->base->has($path);
        }
        if (!isset($this->read[$path])) {
            return false;
        }

        return !$this->base->has($path) || $this->base->read($path) !== $this->read[$path];
    }

    /**
     * Pliki, których treść w migawce różni się od treści w źródle.
     *
     * @return array<string, string> ścieżka → treść w migawce
     */
    public function changed(): array
    {
        $out = [];
        foreach ($this->committed as $path => $content) {
            if ($content !== ($this->read[$path] ?? null)) {
                $out[$path] = $content;
            }
        }
        return PathOrder::sortKeys($out);
    }

    /**
     * Treść pliku w źródle, od której liczy się zmiany migawki; null dla pliku utworzonego w migawce.
     */
    public function original(string $path): ?string
    {
        if (isset($this->created[$path])) {
            return null;
        }

        return $this->read[$path] ?? $this->base->read($path);
    }

    /**
     * Zapisuje zmienione pliki do źródła; od tej chwili migawka i źródło mają tę samą treść.
     */
    public function flush(): void
    {
        $changed = $this->changed();
        if ($changed === []) {
            return;
        }
        if (!$this->base instanceof WritableSource) {
            throw new \LogicException('Źródło plików obszaru roboczego nie obsługuje zapisu w miejscu.');
        }
        foreach ($changed as $path => $content) {
            $this->base->write($path, $content);
            $this->read[$path] = $content;
            unset($this->committed[$path], $this->created[$path]);
        }
    }
}
