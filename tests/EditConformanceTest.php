<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Selection;
use Octant\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Zestaw `edit` z tests/conformance/edit (etap 5 z dokumentu 03, rozdział 11).
 */
final class EditConformanceTest extends TestCase
{
    private const DIR = __DIR__ . '/conformance/';
    private const BOM = "\xEF\xBB\xBF";

    /** @var list<string> katalogi tymczasowe przypadków z polem `touch` */
    private array $temporary = [];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        $files = glob(self::DIR . 'edit/*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            if (($data['suite'] ?? null) !== 'edit') {
                throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "edit".', $file));
            }
            foreach ($data['cases'] as $case) {
                yield $case['id'] => [$case];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $dir) {
            self::removeDir($dir);
        }
        $this->temporary = [];
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testEdit(array $case): void
    {
        $config = $case['workspace'];
        $input = [];
        foreach ($config['files'] as $path => $content) {
            $input[(string) $path] = self::encode((string) $content, $config);
        }
        $steps = $case['steps'] ?? [['selector' => $case['selector'], 'do' => $case['do']]];
        $onDisk = array_filter($steps, static fn (array $step): bool => isset($step['touch'])) !== [];
        $workspace = $onDisk ? Octant::open($this->directory($input)) : Octant::fromFiles($input);
        self::configure($workspace, $config);

        /** @var array<int, Selection> $selections */
        $selections = [];
        $failure = null;
        $skipped = 0;
        foreach ($steps as $index => $step) {
            $number = $index + 1;
            try {
                $selection = isset($step['reuse']) ? $selections[(int) $step['reuse']] : $workspace->find($step['selector']);
                $selections[$number] = $selection;
                $selection->apply($step['do']);
                foreach ($step['touch'] ?? [] as $path => $content) {
                    file_put_contents(end($this->temporary) . '/' . $path, self::encode((string) $content, $config));
                }
                $skipped += count($workspace->commit()->skipped);
            } catch (EditError $error) {
                $failure = ['code' => $error->errorCode->value, 'step' => $number, 'message' => $error->getMessage()];
                break;
            }
        }

        $expect = $case['expect'];
        if (isset($expect['error'])) {
            self::assertNotNull($failure, sprintf('Oczekiwano błędu %s w kroku %d.', $expect['error']['code'], $expect['error']['step']));
            self::assertSame(
                [$expect['error']['code'], $expect['error']['step']],
                [$failure['code'], $failure['step']],
                $failure['message'],
            );
            $workspace->reset();
        } else {
            self::assertNull($failure, sprintf('Nieoczekiwany błąd w kroku %d: %s', $failure['step'] ?? 0, $failure['message'] ?? ''));
        }

        $expectedFiles = [];
        foreach ($expect['files'] ?? [] as $path => $content) {
            $expectedFiles[(string) $path] = self::encode((string) $content, $config);
        }
        foreach ($expectedFiles as $path => $content) {
            self::assertSame($content, $workspace->content($path), sprintf('treść pliku %s po zmianie', $path));
        }
        foreach ($expect['unchanged'] ?? [] as $path) {
            self::assertSame($input[$path], $workspace->content($path), sprintf('plik %s miał zostać bez zmian', $path));
        }
        if (isset($expect['skipped'])) {
            self::assertSame($expect['skipped'], $skipped, 'liczba edycji pominiętych przez zatwierdzenie');
        }
        // Pole `files` wymienia każdy zmieniony plik, więc lista zmienionych plików musi być mu równa.
        $changed = $workspace->dump();
        $expectedFiles = \Octant\Workspace\PathOrder::sortKeys($expectedFiles);
        self::assertSame($expectedFiles, $changed, 'zmienione pliki migawki');
        self::assertSame($changed === [], $workspace->diff() === '', 'diff jest pusty wtedy i tylko wtedy, gdy nie ma zmienionych plików');
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function configure(Workspace $workspace, array $config): void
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
     * Opcje `eol: crlf` i `bom: true` dotyczą plików wejściowych i oczekiwanych.
     *
     * @param array<string, mixed> $config
     */
    private static function encode(string $content, array $config): string
    {
        if (($config['eol'] ?? 'lf') === 'crlf') {
            $content = str_replace("\n", "\r\n", $content);
        }

        return ($config['bom'] ?? false) ? self::BOM . $content : $content;
    }

    /**
     * @param array<string, string> $files
     */
    private function directory(array $files): string
    {
        $dir = sys_get_temp_dir() . '/octant-edit-' . bin2hex(random_bytes(6));
        foreach ($files as $path => $content) {
            $target = $dir . '/' . $path;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }
            file_put_contents($target, $content);
        }
        $this->temporary[] = $dir;

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) ? self::removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
