<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Q;
use Octant\Selection;
use Octant\Selector\SelectorError;
use Octant\Tests\Support\CaseFiles;
use Octant\Tests\Support\Modes;
use Octant\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Odsiew plików i indeks poziomu 1 nie zmieniają wyniku (dokument 03, rozdziały 8.2 i 9, zasada 2):
 * każdy przypadek zestawów `match`, `api` i `edit` wykonuje się w czterech trybach, a wynik trybów
 * z odsiewem i indeksem musi być równy wynikowi trybu bez optymalizacji.
 */
final class EquivalenceTest extends TestCase
{
    private string $cache = '';

    protected function setUp(): void
    {
        $this->cache = CaseFiles::temporaryDir('octant-equivalence');
    }

    protected function tearDown(): void
    {
        CaseFiles::removeDir($this->cache);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function matchCases(): iterable
    {
        $files = glob(CaseFiles::DIR . 'match/*.yaml') ?: [];
        sort($files);
        foreach ($files as $file) {
            $data = Yaml::parseFile($file);
            foreach ($data['cases'] as $case) {
                yield $case['id'] => [$data['workspace'] ?? [], $case];
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $case
     */
    #[DataProvider('matchCases')]
    public function testMatchCaseGivesTheSameHitsInEveryMode(array $config, array $case): void
    {
        $selectors = [$case['selector'], ...($case['equivalent'] ?? [])];
        $reference = null;
        foreach (Modes::ALL as $mode) {
            $workspace = Modes::open($mode, static fn (): Workspace => CaseFiles::matchWorkspace($config), $this->cache)
                ->strict((bool) ($case['strict'] ?? false));
            $result = [];
            foreach ($selectors as $selector) {
                $result[] = self::outcome(static fn (): Selection => isset($case['context'])
                    ? $workspace->find($case['context'])->find($selector)
                    : $workspace->find($selector));
            }
            $reference ??= $result;
            self::assertSame($reference, $result, sprintf('tryb "%s", selektor: %s', $mode, $case['selector']));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function chainCases(): iterable
    {
        $data = Yaml::parseFile(CaseFiles::DIR . 'api/chains.yaml');
        foreach ($data['cases'] as $case) {
            if (!isset($case['error'])) {
                yield $case['id'] => [$case];
            }
        }
    }

    /**
     * Łańcuchy zestawu `api` wykonane na obszarze roboczym `shop`.
     *
     * @param array<string, mixed> $case
     */
    #[DataProvider('chainCases')]
    public function testChainGivesTheSameHitsInEveryMode(array $case): void
    {
        $reference = null;
        foreach (Modes::ALL as $mode) {
            $workspace = Modes::open($mode, static fn (): Workspace => Octant::open(CaseFiles::DIR . 'fixtures/shop'), $this->cache);
            $result = self::outcome(static fn (): Selection => self::chain($workspace, $case['chain']));
            $reference ??= $result;
            self::assertSame($reference, $result, sprintf('tryb "%s", selektor: %s', $mode, $case['selector']));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function editCases(): iterable
    {
        foreach (CaseFiles::cases('edit', 'edit') as $id => [$case]) {
            $steps = $case['steps'] ?? [];
            // Przypadki z polem `touch` zmieniają pliki na dysku między krokami; sprawdza je runner zestawu.
            if (array_filter($steps, static fn (array $step): bool => isset($step['touch'])) === []) {
                yield $id => [$case];
            }
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('editCases')]
    public function testEditCaseGivesTheSameFilesInEveryMode(array $case): void
    {
        $config = $case['workspace'];
        $input = CaseFiles::input($config);
        $steps = $case['steps'] ?? [['selector' => $case['selector'], 'do' => $case['do']]];
        $reference = null;
        foreach (Modes::ALL as $mode) {
            $workspace = Modes::open($mode, static function () use ($input, $config): Workspace {
                $workspace = Octant::fromFiles($input);
                CaseFiles::configure($workspace, $config);

                return $workspace;
            }, $this->cache);
            $failure = null;
            $selections = [];
            foreach ($steps as $index => $step) {
                try {
                    $selection = isset($step['reuse']) ? $selections[(int) $step['reuse']] : $workspace->find($step['selector']);
                    $selections[$index + 1] = $selection;
                    $selection->apply($step['do']);
                    $workspace->commit();
                } catch (EditError $error) {
                    $failure = [$error->errorCode->value, $index + 1];
                    $workspace->reset();
                    break;
                }
            }
            $result = ['failure' => $failure, 'files' => $workspace->dump()];
            $reference ??= $result;
            self::assertSame($reference, $result, sprintf('tryb "%s"', $mode));
        }
    }

    /**
     * Wynik zapytania: opis dopasowań i ich położenia w drzewie albo kod błędu.
     *
     * @param \Closure(): Selection $query
     *
     * @return array<string, mixed>
     */
    private static function outcome(\Closure $query): array
    {
        try {
            $hits = $query()->get();
        } catch (SelectorError $error) {
            return ['error' => $error->errorCode->value];
        }

        // Kolejność ma znaczenie: opis powstaje przed odczytem pól, które parsują plik.
        return ['hits' => Modes::describe($hits), 'structure' => Modes::structure($hits)];
    }

    /**
     * @param list<list<mixed>> $chain
     */
    private static function chain(Workspace $workspace, array $chain): Selection
    {
        $target = $workspace;
        foreach ($chain as $call) {
            $method = (string) array_shift($call);
            $target = $target->$method(...array_map(self::argument(...), $call));
        }
        assert($target instanceof Selection);

        return $target;
    }

    private static function argument(mixed $argument): mixed
    {
        if (!is_array($argument) || !isset($argument['q'])) {
            return $argument;
        }
        $q = null;
        foreach ($argument['q'] as $call) {
            $method = (string) array_shift($call);
            $q = $q === null ? Q::$method(...$call) : $q->$method(...$call);
        }

        return $q;
    }
}
