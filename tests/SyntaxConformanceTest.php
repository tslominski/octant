<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Php\PhpSchema;
use Octant\Schema\SchemaSet;
use Octant\Selector\SelectorCompiler;
use Octant\Selector\SelectorError;
use Octant\Tests\Support\TreeNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Zestawy `parse`, `equivalence` i `errors` z tests/conformance/syntax (etap 1 z dokumentu 03, rozdział 11).
 */
final class SyntaxConformanceTest extends TestCase
{
    private const DIR = __DIR__ . '/conformance/syntax/';

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function parseCases(): iterable
    {
        return self::cases('parse.yaml', 'parse');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function equivalenceCases(): iterable
    {
        return self::cases('equivalence.yaml', 'equivalence');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function errorCases(): iterable
    {
        return self::cases('errors.yaml', 'errors');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('parseCases')]
    public function testParse(array $case): void
    {
        $compiler = self::compiler($case);
        $tree = $compiler->parse($case['selector']);
        $actual = TreeNormalizer::fromAst($tree);

        self::assertSame(TreeNormalizer::fromExpected($case['tree']), $actual, 'drzewo selektora');
        self::assertSame(
            $actual,
            TreeNormalizer::fromAst($compiler->parse((string) $tree)),
            sprintf('drzewo po zapisie tekstowym "%s"', (string) $tree),
        );
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('equivalenceCases')]
    public function testEquivalence(array $case): void
    {
        $compiler = self::compiler($case);
        $trees = [];
        foreach ($case['selectors'] as $selector) {
            $trees[] = TreeNormalizer::fromAst($compiler->parse($selector));
        }
        self::assertGreaterThan(1, count($trees));

        if ($case['equal'] ?? true) {
            foreach ($trees as $index => $tree) {
                self::assertSame($trees[0], $tree, sprintf('selektor %d: %s', $index, $case['selectors'][$index]));
            }

            return;
        }
        $distinct = array_unique(array_map(static fn (array $tree): string => json_encode($tree, JSON_THROW_ON_ERROR), $trees));
        self::assertGreaterThan(1, count($distinct), 'co najmniej jeden selektor ma inne drzewo');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('errorCases')]
    public function testError(array $case): void
    {
        try {
            $selector = self::compiler($case)->compile($case['selector']);
        } catch (SelectorError $error) {
            self::assertSame($case['error']['code'], $error->errorCode->value, $error->getMessage());
            if (isset($case['error']['column'])) {
                self::assertSame($case['error']['column'], $error->column, $error->getMessage());
            }

            return;
        }
        self::fail(sprintf('Oczekiwano błędu %s, selektor skompilowany jako: %s', $case['error']['code'], $selector));
    }

    /**
     * @param array<string, mixed> $case
     */
    private static function compiler(array $case): SelectorCompiler
    {
        $compiler = new SelectorCompiler(new SchemaSet(new PhpSchema()));
        foreach ($case['pseudos'] ?? [] as $name => $decl) {
            $types = array_is_list($decl) ? $decl : ($decl['args'] ?? []);
            $optional = array_is_list($decl) ? 0 : (int) ($decl['optional'] ?? 0);
            $compiler = $compiler->withPseudo($name, $types, $optional);
        }
        foreach ($case['aliases'] ?? [] as $name => $selector) {
            $compiler = $compiler->withAlias($name, $selector);
        }

        return $compiler;
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    private static function cases(string $file, string $suite): iterable
    {
        $data = Yaml::parseFile(self::DIR . $file);
        if (($data['suite'] ?? null) !== $suite) {
            throw new \RuntimeException(sprintf('Plik %s nie jest zestawem "%s".', $file, $suite));
        }
        foreach ($data['cases'] as $case) {
            yield $case['id'] => [$case];
        }
    }
}
