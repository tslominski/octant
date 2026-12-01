<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Build\Fragment;
use Octant\Code;
use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Selector\SelectorError;
use Octant\Workspace;
use Octant\Workspace\PathOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Zestaw `build` z tests/conformance/build (etap 10 z dokumentu 03, rozdział 11): budowniczy
 * `Code`, wydruk fragmentu, fragment w dyrektywach i `Workspace::create()`.
 */
final class BuildConformanceTest extends TestCase
{
    private const DIR = __DIR__ . '/conformance/';
    private const BOM = "\xEF\xBB\xBF";
    private const CHAIN_METHODS = ['kind', 'addFlag', 'attr', 'append', 'prepend', 'end', 'root'];

    /** @var list<string> katalogi tymczasowe przypadków z `write: true` */
    private array $temporary = [];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        $files = glob(self::DIR . 'build/*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            if (($data['suite'] ?? null) !== 'build') {
                throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "build".', $file));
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
    public function testBuild(array $case): void
    {
        if (isset($case['build'])) {
            $this->checkRender($case);
        } else {
            $this->checkUse($case);
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkRender(array $case): void
    {
        $language = (string) ($case['render']['lang'] ?? 'php');
        $version = (string) ($case['render']['version'] ?? '8.3');
        $expect = $case['expect'];
        $chains = [$case['build'], ...($case['equivalent'] ?? [])];
        foreach ($chains as $index => $chain) {
            $text = null;
            $code = null;
            try {
                $text = self::chain($chain, [])->render($language, $version);
            } catch (EditError|SelectorError $error) {
                $code = $error->errorCode->value;
            }
            if (isset($expect['error'])) {
                self::assertSame($expect['error']['code'], $code, sprintf('łańcuch %d: kod błędu', $index));
                continue;
            }
            self::assertNull($code, sprintf('łańcuch %d: nieoczekiwany błąd %s', $index, (string) $code));
            self::assertSame($expect['text'], $text, sprintf('łańcuch %d: wydruk', $index));
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkUse(array $case): void
    {
        $config = $case['workspace'];
        $input = [];
        foreach ($config['files'] as $path => $content) {
            $input[(string) $path] = self::encode((string) $content, $config);
        }
        $onDisk = (bool) ($case['write'] ?? false);
        $directory = $onDisk ? $this->directory($input) : null;
        $workspace = $directory !== null ? Octant::open($directory) : Octant::fromFiles($input);
        self::configure($workspace, $config);

        $fragments = [];
        foreach ($case['fragments'] ?? [] as $name => $chain) {
            $fragments[(string) $name] = self::chain($chain, $fragments);
        }
        $stepKeys = ['selector', 'use', 'code', 'role', 'create', 'items', 'text', 'extend', 'calls', 'reset', 'commit'];
        $steps = $case['steps'] ?? [array_intersect_key($case, array_flip($stepKeys))];
        $expect = $case['expect'];
        $failure = null;
        $diff = null;
        $last = count($steps) - 1;
        foreach ($steps as $index => $step) {
            try {
                $this->step($workspace, $step, $fragments);
                if (($step['commit'] ?? true) === false) {
                    continue;
                }
                if ($index === $last && isset($expect['diff'])) {
                    $diff = $workspace->diff();
                } else {
                    $workspace->commit();
                }
            } catch (EditError|SelectorError $error) {
                $failure = ['code' => $error->errorCode->value, 'step' => $index + 1, 'message' => $error->getMessage()];
                break;
            }
        }

        if (isset($expect['error'])) {
            self::assertNotNull($failure, sprintf('Oczekiwano błędu %s w kroku %d.', $expect['error']['code'], $expect['error']['step']));
            self::assertSame([$expect['error']['code'], $expect['error']['step']], [$failure['code'], $failure['step']], $failure['message']);
            $workspace->reset();
        } else {
            self::assertNull($failure, sprintf('Nieoczekiwany błąd w kroku %d: %s', $failure['step'] ?? 0, $failure['message'] ?? ''));
        }
        if (isset($expect['diff'])) {
            self::assertSame($expect['diff'], $diff, 'diff()');
        }

        $expectedFiles = [];
        foreach ($expect['files'] ?? [] as $path => $content) {
            $expectedFiles[(string) $path] = self::encode((string) $content, $config);
        }
        if ($onDisk) {
            assert($directory !== null);
            self::assertSame($expect['written'] ?? [], $workspace->write(), 'ścieżki zwrócone przez write()');
            foreach ($expectedFiles as $path => $content) {
                self::assertFileExists($directory . '/' . $path);
                self::assertSame($content, file_get_contents($directory . '/' . $path), sprintf('treść pliku %s na dysku', $path));
            }
        } else {
            // Pole `files` wymienia każdy plik zmieniony albo utworzony, więc jest równe wynikowi dump().
            self::assertSame(PathOrder::sortKeys($expectedFiles), $workspace->dump(), 'pliki zmienione i utworzone w migawce');
        }
        foreach ($expectedFiles as $path => $content) {
            self::assertSame($content, $workspace->content($path), sprintf('treść pliku %s w migawce', $path));
        }
        foreach ($expect['unchanged'] ?? [] as $path) {
            self::assertSame($input[$path], $workspace->content($path), sprintf('plik %s miał zostać bez zmian', $path));
        }
        foreach ($expect['absent'] ?? [] as $path) {
            self::assertFalse($workspace->has($path), sprintf('pliku %s nie powinno być w migawce', $path));
        }
        foreach ($expect['find'] ?? [] as $find) {
            self::assertSame($find['count'], $workspace->find($find['selector'])->count(), sprintf('liczba dopasowań selektora %s', $find['selector']));
        }
    }

    /**
     * @param array<string, mixed>    $step
     * @param array<string, Fragment> $fragments fragmenty nazwane; krok `extend` przesuwa ich pozycję
     */
    private function step(Workspace $workspace, array $step, array &$fragments): void
    {
        if (isset($step['use'])) {
            $fragment = self::fragment($step['code'], $fragments);
            $selection = $workspace->find($step['selector']);
            $method = (string) $step['use'];
            if (isset($step['role'])) {
                $selection->{$method}($fragment, (string) $step['role']);
            } else {
                $selection->{$method}($fragment);
            }

            return;
        }
        if (isset($step['create'])) {
            if (array_key_exists('text', $step)) {
                $workspace->create((string) $step['create'], (string) $step['text']);

                return;
            }
            $items = array_map(static fn (mixed $item): Fragment => self::fragment($item, $fragments), $step['items']);
            $workspace->create((string) $step['create'], ...$items);

            return;
        }
        if (isset($step['extend'])) {
            $name = (string) $step['extend'];
            $fragments[$name] = self::chain($step['calls'], $fragments, $fragments[$name]);

            return;
        }
        if (($step['reset'] ?? false) === true) {
            $workspace->reset();

            return;
        }

        throw new \RuntimeException('Krok bez pola use, create, extend ani reset.');
    }

    /**
     * @param array<string, Fragment> $fragments
     */
    private static function fragment(mixed $code, array $fragments): Fragment
    {
        if (is_array($code) && array_keys($code) === ['ref']) {
            return $fragments[(string) $code['ref']];
        }

        return self::chain($code, $fragments);
    }

    /**
     * Łańcuch `[[metoda, argument, …], …]`; pierwsze wywołanie jest statyczne (`Code::…`), chyba że
     * podano fragment początkowy. Zwraca miejsce, w którym łańcuch się skończył.
     *
     * @param list<list<mixed>>       $calls
     * @param array<string, Fragment> $fragments
     */
    private static function chain(array $calls, array $fragments, ?Fragment $cursor = null): Fragment
    {
        foreach ($calls as $call) {
            $method = (string) array_shift($call);
            $arguments = [];
            foreach ($call as $argument) {
                if (is_array($argument) && array_keys($argument) === ['code']) {
                    $arguments[] = self::chain($argument['code'], $fragments);
                } elseif (is_array($argument) && array_keys($argument) === ['ref']) {
                    $arguments[] = $fragments[(string) $argument['ref']];
                } elseif (is_array($argument) && !array_is_list($argument) && !in_array($method, self::CHAIN_METHODS, true)) {
                    // Mapa na końcu wywołania metody rodzaju to argumenty nazwane PHP.
                    foreach ($argument as $key => $value) {
                        $arguments[(string) $key] = $value;
                    }
                } elseif (is_array($argument) && !array_is_list($argument) && $method === 'kind') {
                    foreach ($argument as $key => $value) {
                        $arguments[(string) $key] = $value;
                    }
                } else {
                    $arguments[] = $argument;
                }
            }
            if ($cursor === null) {
                $cursor = $method === 'kind' ? Code::kind(...$arguments) : Code::{$method}(...$arguments);
            } else {
                $cursor = $cursor->{$method}(...$arguments);
            }
        }
        if ($cursor === null) {
            throw new \RuntimeException('Pusty łańcuch budowniczego.');
        }

        return $cursor;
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
        $dir = sys_get_temp_dir() . '/octant-build-' . bin2hex(random_bytes(6));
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
