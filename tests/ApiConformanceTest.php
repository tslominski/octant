<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Octant;
use Octant\Q;
use Octant\Selection;
use Octant\Selector\SelectorError;
use Octant\Tests\Support\TreeNormalizer;
use Octant\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Zestaw `api` z tests/conformance/api (etap 4 z dokumentu 03, rozdział 11): łańcuch metod
 * buduje to samo drzewo selektora co zapis tekstowy.
 */
final class ApiConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        $data = Yaml::parseFile(__DIR__ . '/conformance/api/chains.yaml');
        foreach ($data['cases'] as $case) {
            yield $case['id'] => [$case];
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testChain(array $case): void
    {
        $workspace = Octant::fromFiles([]);

        if (isset($case['error'])) {
            try {
                $selection = self::chain($workspace, $case['chain']);
            } catch (SelectorError $error) {
                self::assertSame($case['error']['code'], $error->errorCode->value, $error->getMessage());

                return;
            }
            self::fail(sprintf('Oczekiwano błędu %s, łańcuch zbudował: %s', $case['error']['code'], $selection->selector()));
        }

        $selector = self::chain($workspace, $case['chain'])->selector();
        $expected = TreeNormalizer::fromAst($workspace->compiler()->compile($case['selector'])->tree());
        self::assertSame($expected, TreeNormalizer::fromAst($selector->tree()), (string) $selector);
        self::assertSame(
            $expected,
            TreeNormalizer::fromAst($workspace->compiler()->compile((string) $selector)->tree()),
            sprintf('drzewo po zapisie tekstowym "%s"', $selector),
        );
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
        self::assertInstanceOf(Selection::class, $target);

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
