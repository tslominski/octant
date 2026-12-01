<?php

declare(strict_types=1);

namespace Octant\Index;

/**
 * Nośnik indeksu poziomu 1 (dokument 03, rozdział 9, zasada 8): katalog pamięci podręcznej
 * z jednym plikiem wpisu na plik źródłowy. Wpis jest tablicą wartości skalarnych; ważność wpisu
 * względem treści i wersji sprawdza obszar roboczy.
 */
final class FileIndex
{
    /** Zmiana kształtu wpisu wymaga zwiększenia numeru; wpisy ze starszym numerem są odrzucane. */
    public const FORMAT = 1;

    public function __construct(
        public readonly string $directory,
    ) {
    }

    /**
     * @return ?array<string, mixed> wpis albo null, gdy pliku wpisu nie ma lub nie da się go odczytać
     */
    public function load(string $path): ?array
    {
        $file = $this->file($path);
        if (!is_file($file)) {
            return null;
        }
        $data = @file_get_contents($file);
        if ($data === false || $data === '') {
            return null;
        }
        // Uszkodzony plik wpisu oznacza brak wpisu: indeks jest wyłącznie przyspieszeniem.
        $entry = @unserialize($data, ['allowed_classes' => false]);
        if (!is_array($entry) || ($entry['format'] ?? null) !== self::FORMAT || ($entry['path'] ?? null) !== $path) {
            return null;
        }

        return $entry;
    }

    /**
     * Zapis przez plik tymczasowy i `rename()`: inny proces widzi stary albo nowy wpis, nigdy częściowy.
     *
     * @param array<string, mixed> $entry
     */
    public function store(string $path, array $entry): void
    {
        $entry['format'] = self::FORMAT;
        $entry['path'] = $path;
        $file = $this->file($path);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return;
        }
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, serialize($entry)) === false) {
            return;
        }
        if (!@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }

    private function file(string $path): string
    {
        $hash = sha1($path);

        return $this->directory . '/' . substr($hash, 0, 2) . '/' . $hash . '.idx';
    }
}
