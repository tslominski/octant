<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Selection;
use Octant\Tests\Support\CaseFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zestaw `mutate` z tests/conformance/mutate (etap 6 z dokumentu 03, rozdział 11).
 */
final class MutateConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        return CaseFiles::cases('mutate', 'mutate');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testMutate(array $case): void
    {
        /** @var array<string, \Closure> $mutations */
        $mutations = require CaseFiles::DIR . 'fixtures/mutations.php';
        $config = $case['workspace'];
        $input = CaseFiles::input($config);
        $workspace = Octant::fromFiles($input);
        CaseFiles::configure($workspace, $config);

        $steps = $case['steps'] ?? [array_intersect_key($case, ['selector' => 1, 'mutate' => 1, 'do' => 1])];
        /** @var array<int, Selection> $selections */
        $selections = [];
        $failure = null;
        foreach ($steps as $index => $step) {
            $number = $index + 1;
            $expected = $step['fails'] ?? null;
            try {
                $thrown = null;
                try {
                    $selection = isset($step['reuse']) ? $selections[(int) $step['reuse']] : $workspace->find($step['selector']);
                    $selections[$number] = $selection;
                    if (isset($step['mutate'])) {
                        $selection->mutate($mutations[$step['mutate']]);
                    } else {
                        $selection->apply($step['do']);
                    }
                } catch (EditError $error) {
                    if ($expected === null) {
                        throw $error;
                    }
                    $thrown = $error->errorCode->value;
                } catch (\Throwable $error) {
                    if ($expected !== 'exception') {
                        throw $error;
                    }
                    $thrown = 'exception';
                }
                if ($expected !== null) {
                    self::assertSame($expected, $thrown, sprintf('Krok %d: oczekiwany błąd wywołania (fails).', $number));
                }
                if (($step['commit'] ?? true) !== false) {
                    $workspace->commit();
                }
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
            $expectedFiles[(string) $path] = CaseFiles::encode((string) $content, $config);
        }
        foreach ($expectedFiles as $path => $content) {
            self::assertSame($content, $workspace->content($path), sprintf('treść pliku %s po zmianie', $path));
        }
        foreach ($expect['unchanged'] ?? [] as $path) {
            self::assertSame($input[$path], $workspace->content($path), sprintf('plik %s miał zostać bez zmian', $path));
        }
        // Pole `files` wymienia każdy zmieniony plik.
        self::assertSame(array_keys(\Octant\Workspace\PathOrder::sortKeys($expectedFiles)), array_keys($workspace->dump()), 'zmienione pliki migawki');
    }
}
