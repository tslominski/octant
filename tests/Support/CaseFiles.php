<?php

declare(strict_types=1);

namespace Octant\Tests\Support;

use Octant\Workspace;
use Symfony\Component\Yaml\Yaml;

/**
 * Wspólne czynności runnerów zestawów zgodności: odczyt przypadków, kodowanie plików, katalogi tymczasowe.
 */
final class CaseFiles
{
    public const DIR = __DIR__ . '/../conformance/';
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(string $directory, string $suite): iterable
    {
        $files = glob(self::DIR . $directory . '/*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            if (($data['suite'] ?? null) !== $suite) {
                throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "%s".', $file, $suite));
            }
            foreach ($data['cases'] as $case) {
                yield $case['id'] => [$case];
            }
        }
    }

    /**
     * Opcje `eol: crlf` i `bom: true` dotyczą plików wejściowych i oczekiwanych.
     *
     * @param array<string, mixed> $config
     */
    public static function encode(string $content, array $config): string
    {
        if (($config['eol'] ?? 'lf') === 'crlf') {
            $content = str_replace("\n", "\r\n", $content);
        }

        return ($config['bom'] ?? false) ? self::BOM . $content : $content;
    }

    /**
     * @param array<string, mixed> $config opis obszaru roboczego przypadku
     *
     * @return array<string, string> ścieżka → treść wejściowa
     */
    public static function input(array $config): array
    {
        $input = [];
        foreach ($config['files'] ?? [] as $path => $content) {
            $input[(string) $path] = self::encode((string) $content, $config);
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function configure(Workspace $workspace, array $config): void
    {
        foreach ($config['languages'] ?? [] as $language => $version) {
            $workspace->language((string) $language, (string) $version);
        }
        foreach ($config['overrides'] ?? [] as $override) {
            foreach ($override as $language => $version) {
                if ($language !== 'paths') {
                    $workspace->language((string) $language, (string) $version, $override['paths']);
                }
            }
        }
    }

    /**
     * Obszar roboczy zestawu `match`: katalog fixtures albo pliki w pamięci, z opcjami z pola `workspace`.
     *
     * @param array<string, mixed> $config
     */
    public static function matchWorkspace(array $config): Workspace
    {
        $workspace = isset($config['root'])
            ? \Octant\Octant::open(self::DIR . 'fixtures/' . $config['root'])
            : \Octant\Octant::fromFiles($config['files'] ?? []);
        self::configure($workspace, $config);
        if (isset($config['now'])) {
            $workspace->now((string) $config['now']);
        }
        if (isset($config['timezone'])) {
            $workspace->timezone((string) $config['timezone']);
        }
        $workspace->mtimes($config['mtime'] ?? []);

        return $workspace;
    }

    public static function temporaryDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);

        return $dir;
    }

    /**
     * @param array<string, string> $files
     */
    public static function directory(array $files): string
    {
        $dir = sys_get_temp_dir() . '/octant-case-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        foreach ($files as $path => $content) {
            $target = $dir . '/' . $path;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }
            file_put_contents($target, $content);
        }

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? self::removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
