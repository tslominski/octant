<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Octant;
use Octant\Rules\RuleError;
use Octant\Rules\RuleSet;
use Octant\Tests\Support\CaseFiles;
use Octant\Workspace\PathOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zestaw `rules` z tests/conformance/rules (etap 6 z dokumentu 03, rozdział 11).
 */
final class RulesConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        return CaseFiles::cases('rules', 'rules');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testRules(array $case): void
    {
        $config = $case['workspace'];
        $input = CaseFiles::input($config);
        $workspace = Octant::fromFiles($input);
        CaseFiles::configure($workspace, $config);

        $failure = null;
        $reports = [];
        try {
            $reports = $workspace->applyRules(RuleSet::fromArray($case['file']))->toArray();
        } catch (RuleError $error) {
            $failure = ['code' => $error->errorCode->value] + ($error->rule !== null ? ['rule' => $error->rule] : []);
            $message = $error->getMessage();
        }

        $expect = $case['expect'];
        if (isset($expect['error'])) {
            self::assertNotNull($failure, sprintf('Oczekiwano błędu %s.', $expect['error']['code']));
            self::assertEquals($expect['error'], $failure, $message ?? '');
        } else {
            self::assertNull($failure, sprintf('Nieoczekiwany błąd: %s', $message ?? ''));
            self::assertSame($expect['reports'] ?? [], $reports, 'wpisy raportu');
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
        // Pole `files` wymienia każdy zmieniony plik; po błędzie obszar roboczy nie ma zmian.
        self::assertSame(array_keys(PathOrder::sortKeys($expectedFiles)), array_keys($workspace->dump()), 'zmienione pliki migawki');
    }
}
