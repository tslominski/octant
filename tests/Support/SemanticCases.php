<?php

declare(strict_types=1);

namespace Octant\Tests\Support;

use Octant\Edit\EditError;
use Octant\Hit;
use Octant\Octant;
use Octant\Selector\SelectorError;
use Octant\Workspace;
use Symfony\Component\Yaml\Yaml;

/**
 * Wczytanie i wykonanie przypadków zestawu `semantic` (tests/conformance/README.md).
 * Wynik wykonania jest tablicą porównywalną między trybami obszaru roboczego.
 */
final class SemanticCases
{
    private const DIR = __DIR__ . '/../conformance/semantic/';

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}> przypadek i jego obszar roboczy
     */
    public static function all(): iterable
    {
        $files = glob(self::DIR . '*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            if (($data['suite'] ?? null) !== 'semantic') {
                throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "semantic".', $file));
            }
            $default = $data['workspace'] ?? [];
            foreach ($data['cases'] as $case) {
                $config = $case['workspace'] ?? $default;
                if (!isset($config['files'])) {
                    $config['files'] = $default['files'] ?? [];
                }
                yield $case['id'] => [$case, $config];
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, string> pliki wejściowe po zastosowaniu opcji `eol`
     */
    public static function files(array $config): array
    {
        $files = [];
        foreach ($config['files'] as $path => $content) {
            $files[(string) $path] = self::encode((string) $content, $config);
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function encode(string $content, array $config): string
    {
        return ($config['eol'] ?? 'lf') === 'crlf' ? str_replace("\n", "\r\n", $content) : $content;
    }

    /**
     * @param array<string, mixed>           $config
     * @param ?\Closure(Workspace): void     $setup dodatkowa konfiguracja (pamięć podręczna, odsiew)
     */
    public static function workspace(array $config, ?\Closure $setup = null): Workspace
    {
        $workspace = Octant::fromFiles(self::files($config));
        if (($config['include'] ?? []) !== []) {
            $workspace->include(...$config['include']);
        }
        if (($config['exclude'] ?? []) !== []) {
            $workspace->exclude(...$config['exclude']);
        }
        if ($setup !== null) {
            $setup($workspace);
        }

        return $workspace;
    }

    /**
     * Wykonuje przypadek i opisuje wynik: błąd kompilacji, dopasowania albo pliki po krokach.
     *
     * @param array<string, mixed> $case
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function run(array $case, array $config, ?\Closure $setup = null): array
    {
        $workspace = self::workspace($config, $setup);
        if (isset($case['hits']) || isset($case['error'])) {
            try {
                $hits = self::query($workspace, $case, $case['selector']);
            } catch (SelectorError $error) {
                return ['error' => ['code' => $error->errorCode->value, 'column' => $error->column]];
            }
            $equivalent = [];
            foreach ($case['equivalent'] ?? [] as $selector) {
                $equivalent[$selector] = array_map(self::identity(...), self::query($workspace, $case, $selector));
            }

            return ['hits' => array_map(self::describe(...), $hits), 'nodes' => array_map(self::identity(...), $hits), 'equivalent' => $equivalent];
        }

        $steps = $case['steps'] ?? [['selector' => $case['selector'], 'do' => $case['do']]];
        $failure = null;
        foreach ($steps as $index => $step) {
            try {
                $workspace->find($step['selector'])->apply($step['do']);
                if (($step['commit'] ?? true) !== false) {
                    $workspace->commit();
                }
            } catch (EditError $error) {
                $failure = ['code' => $error->errorCode->value, 'step' => $index + 1, 'message' => $error->getMessage()];
                $workspace->reset();
                break;
            }
        }
        $files = [];
        foreach (array_keys($config['files']) as $path) {
            $files[(string) $path] = $workspace->content((string) $path);
        }

        return ['failure' => $failure, 'files' => $files];
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return list<Hit>
     */
    private static function query(Workspace $workspace, array $case, string $selector): array
    {
        return isset($case['context'])
            ? $workspace->find($case['context'])->find($selector)->get()
            : $workspace->find($selector)->get();
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(Hit $hit): array
    {
        return [
            'file' => $hit->file,
            'line' => $hit->line,
            'kind' => $hit->node->kind,
            'name' => $hit->node->name,
            'text' => $hit->text(),
            'refs' => $hit->node->attr('refs'),
        ];
    }

    private static function identity(Hit $hit): string
    {
        return sprintf('%s %s %d-%d', $hit->file, $hit->node->kind, $hit->range->startByte, $hit->range->endByte);
    }
}
