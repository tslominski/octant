<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Tests\Support\SemanticCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zestaw `semantic` z tests/conformance/semantic (etap 8 z dokumentu 03, rozdział 11; poziom S2, rozdział 7.1).
 */
final class SemanticConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        yield from SemanticCases::all();
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $config
     */
    #[DataProvider('cases')]
    public function testSemantic(array $case, array $config): void
    {
        $result = SemanticCases::run($case, $config);

        if (isset($case['error'])) {
            self::assertSame($case['error'], $result['error'] ?? null, sprintf('selektor: %s', $case['selector']));

            return;
        }
        if (isset($case['hits'])) {
            self::assertArrayNotHasKey('error', $result, sprintf('selektor: %s', $case['selector']));
            $actual = [];
            foreach ($result['hits'] as $index => $hit) {
                $actual[] = self::project($hit, $case['hits'][$index] ?? $case['hits'][0] ?? ['file' => '', 'line' => 0, 'kind' => '']);
            }
            self::assertSame(array_map(self::sorted(...), $case['hits']), $actual, sprintf('selektor: %s', $case['selector']));
            foreach ($result['equivalent'] as $selector => $nodes) {
                self::assertSame($result['nodes'], $nodes, sprintf('selektor równoważny: %s', $selector));
            }

            return;
        }

        $expect = $case['expect'];
        $failure = $result['failure'];
        if (isset($expect['error'])) {
            self::assertNotNull($failure, sprintf('Oczekiwano błędu %s w kroku %d.', $expect['error']['code'], $expect['error']['step']));
            self::assertSame([$expect['error']['code'], $expect['error']['step']], [$failure['code'], $failure['step']], $failure['message']);
        } else {
            self::assertNull($failure, sprintf('Nieoczekiwany błąd w kroku %d: %s', $failure['step'] ?? 0, $failure['message'] ?? ''));
        }
        $input = SemanticCases::files($config);
        $listed = [];
        foreach ($expect['files'] ?? [] as $path => $content) {
            $listed[(string) $path] = true;
            self::assertSame(SemanticCases::encode((string) $content, $config), $result['files'][$path], sprintf('treść pliku %s po zmianie', $path));
        }
        foreach ($expect['unchanged'] ?? [] as $path) {
            $listed[(string) $path] = true;
            self::assertSame($input[$path], $result['files'][$path], sprintf('plik %s miał zostać bez zmian', $path));
        }
        self::assertSame(array_keys($input), array_keys(array_intersect_key($input, $listed)), 'każdy plik obszaru roboczego stoi w expect.files albo expect.unchanged');
    }

    /**
     * Opis dopasowania ograniczony do pól obecnych w oczekiwaniu.
     *
     * @param array<string, mixed> $hit
     * @param array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private static function project(array $hit, array $expected): array
    {
        $out = [];
        foreach (array_keys(self::sorted($expected)) as $field) {
            $out[$field] = match ($field) {
                'file', 'line', 'kind', 'name', 'text' => $hit[$field],
                'head' => substr($hit['text'], 0, strlen((string) $expected['head'])),
                'attrs' => ['refs' => $hit['refs']],
                default => null,
            };
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $row): array
    {
        ksort($row);

        return $row;
    }
}
