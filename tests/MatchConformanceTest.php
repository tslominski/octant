<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Hit;
use Octant\Octant;
use Octant\Selector\SelectorError;
use Octant\Tree\CompositeValue;
use Octant\Workspace;
use Octant\Workspace\DirNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Zestaw `match` z tests/conformance/match (etapy 2 i 3 z dokumentu 03, rozdział 11).
 * Indeksu jeszcze nie ma, więc każdy przypadek wykonuje się raz, bez indeksu.
 */
final class MatchConformanceTest extends TestCase
{
    private const DIR = __DIR__ . '/conformance/';

    /** @var array<string, Workspace> */
    private static array $workspaces = [];

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        $files = glob(self::DIR . 'match/*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            if (($data['suite'] ?? null) !== 'match') {
                throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "match".', $file));
            }
            foreach ($data['cases'] as $case) {
                yield $case['id'] => [basename($file), $data['workspace'] ?? [], $case];
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testMatch(string $file, array $config, array $case): void
    {
        $workspace = self::workspace($file, $config)->strict((bool) ($case['strict'] ?? false));

        if (isset($case['error'])) {
            try {
                $hits = self::query($workspace, $case, $case['selector']);
            } catch (SelectorError $error) {
                self::assertSame($case['error']['code'], $error->errorCode->value, $error->getMessage());

                return;
            }
            self::fail(sprintf('Oczekiwano błędu %s, zapytanie zwróciło %d dopasowań.', $case['error']['code'], count($hits)));
        }

        $hits = self::query($workspace, $case, $case['selector']);
        $expected = $case['hits'];
        $actual = [];
        foreach ($hits as $index => $hit) {
            $actual[] = self::describe($hit, $expected[$index] ?? $expected[0] ?? ['kind' => '', 'line' => 0, 'text' => '']);
        }
        self::assertSame(
            array_map(self::normalizeExpected(...), $expected),
            $actual,
            sprintf('selektor: %s', $case['selector']),
        );

        $nodes = array_map(self::identity(...), $hits);
        foreach ($case['equivalent'] ?? [] as $equivalent) {
            self::assertSame(
                $nodes,
                array_map(self::identity(...), self::query($workspace, $case, $equivalent)),
                sprintf('selektor równoważny: %s', $equivalent),
            );
        }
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
     * @param array<string, mixed> $config
     */
    private static function workspace(string $file, array $config): Workspace
    {
        if (isset(self::$workspaces[$file])) {
            return self::$workspaces[$file];
        }
        $workspace = isset($config['root'])
            ? Octant::open(self::DIR . 'fixtures/' . $config['root'])
            : Octant::fromFiles($config['files'] ?? []);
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
        if (isset($config['now'])) {
            $workspace->now((string) $config['now']);
        }
        if (isset($config['timezone'])) {
            $workspace->timezone((string) $config['timezone']);
        }
        $workspace->mtimes($config['mtime'] ?? []);

        return self::$workspaces[$file] = $workspace;
    }

    /**
     * Opis dopasowania ograniczony do pól obecnych w oczekiwaniu.
     *
     * @param array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private static function describe(Hit $hit, array $expected): array
    {
        $node = $hit->node;
        $out = [];
        foreach (array_keys(self::normalizeExpected($expected)) as $field) {
            $out[$field] = match ($field) {
                'dir' => $node instanceof DirNode ? $hit->file : null,
                'file' => $node instanceof DirNode ? null : $hit->file,
                'kind' => $node->kind,
                'line' => $hit->line,
                'endLine' => $hit->range->endLine,
                'col' => $hit->range->startColumn,
                'name' => $node->name,
                'text' => $hit->text(),
                'head' => substr($hit->text(), 0, strlen((string) $expected['head'])),
                'flags' => array_values(array_intersect($expected['flags'], $node->flags())),
                'attrs' => self::attrs($hit, array_keys($expected['attrs'])),
                'captures' => self::captures($hit, $expected['captures']),
                'via' => $hit->selectorIndex,
                default => null,
            };
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private static function normalizeExpected(array $expected): array
    {
        ksort($expected);
        if (isset($expected['captures'])) {
            ksort($expected['captures']);
            foreach ($expected['captures'] as &$capture) {
                ksort($capture);
            }
        }
        if (isset($expected['attrs'])) {
            ksort($expected['attrs']);
        }

        return $expected;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    private static function attrs(Hit $hit, array $keys): array
    {
        $out = [];
        sort($keys);
        foreach ($keys as $key) {
            $value = $hit->node->attr((string) $key);
            $out[$key] = $value instanceof CompositeValue ? $value->text : $value;
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $expected
     *
     * @return array<string, mixed>
     */
    private static function captures(Hit $hit, array $expected): array
    {
        $out = [];
        ksort($expected);
        foreach ($expected as $name => $fields) {
            $node = $hit->capture((string) $name);
            if ($node === null) {
                $out[$name] = null;
                continue;
            }
            $capture = [];
            ksort($fields);
            foreach (array_keys($fields) as $field) {
                $capture[$field] = match ($field) {
                    'kind' => $node->kind(),
                    'line' => $node->range()->startLine,
                    'name' => $node->name(),
                    default => null,
                };
            }
            $out[$name] = $capture;
        }

        return $out;
    }

    /**
     * Tożsamość węzła dla porównania selektorów równoważnych: plik, rodzaj, zakres.
     */
    private static function identity(Hit $hit): string
    {
        return sprintf('%s %s %d-%d', $hit->file, $hit->node->kind, $hit->range->startByte, $hit->range->endByte);
    }
}
