<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\UnifiedDiff;
use Octant\Octant;
use Octant\Rules\RuleError;
use Octant\Rules\RuleSet;
use Octant\Workspace\PathOrder;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Function_;
use PHPUnit\Framework\TestCase;
use Octant\Rules\RuleErrorCode;

/**
 * Zachowania etapu 6, których zestaw zgodności nie obejmuje.
 */
final class RulesAndMutateTest extends TestCase
{
    public function testPathsSortSegmentBySegment(): void
    {
        $sorted = PathOrder::sortKeys(['b.php' => 1, 'a.php' => 1, 'a/z.php' => 1, 'a/b/c.php' => 1, 'a-1.php' => 1]);

        self::assertSame(['a/b/c.php', 'a/z.php', 'a-1.php', 'a.php', 'b.php'], array_keys($sorted));
    }

    public function testExceptionRollsBackMutationInEveryFile(): void
    {
        $workspace = Octant::fromFiles([
            'a.php' => "<?php\nfunction first() {}\n",
            'b.php' => "<?php\nfunction second() {}\n",
        ]);

        try {
            $workspace->find('function')->mutate(static function (Function_ $node): void {
                if ($node->name->toString() === 'second') {
                    throw new \DomainException('stop');
                }
                $node->name = new Identifier('renamed');
            });
            self::fail('Wyjątek domknięcia miał przejść do wywołującego.');
        } catch (\DomainException $error) {
            self::assertSame('stop', $error->getMessage());
        }

        self::assertSame([], $workspace->dump());
    }

    public function testMutationEditsCoverSelectedNodesOnly(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nfunction first() {}\n\nfunction second() {}\n"]);
        $workspace->find('function#second')->mutate(static function (Function_ $node): void {
            $node->name = new Identifier('renamed');
        });

        $session = $workspace->changes()->mutations()['a.php'];

        self::assertSame([[27, 47, 'function renamed() {}']], $session->edits());
    }

    public function testDuplicateKeyInRulesFileIsBadRules(): void
    {
        try {
            RuleSet::fromYaml("rules:\n  - id: r\n    select: 'class'\n    select: 'method'\n    message: m\n");
            self::fail('Powtórzony klucz miał dać błąd bad-rules.');
        } catch (RuleError $error) {
            self::assertSame(RuleErrorCode::BadRules, $error->errorCode);
        }
    }

    public function testRulesErrorRestoresSnapshotFromBeforeFirstRule(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nfunction sum(int \$a) { return \$a; }\n"]);
        $workspace->find('function#sum')->rename('total');
        $rules = RuleSet::fromArray(['rules' => [
            ['id' => 'ok', 'select' => 'param#a', 'do' => [['attr' => ['type' => 'float']]]],
            ['id' => 'bad', 'select' => 'return', 'do' => [['rename' => 'x']]],
        ]]);

        try {
            $workspace->applyRules($rules);
            self::fail('Reguła "bad" miała zgłosić błąd.');
        } catch (RuleError $error) {
            self::assertSame(['not-applicable', 'bad'], [$error->errorCode->value, $error->rule]);
        }

        // Zbiór zmian sprzed pliku reguł jest zatwierdzony; zmiana reguły "ok" znika.
        self::assertSame(['a.php' => "<?php\nfunction total(int \$a) { return \$a; }\n"], $workspace->dump());
    }

    public function testRulesReportListsChangedFiles(): void
    {
        $workspace = Octant::fromFiles([
            'a.php' => "<?php\nfunction sum(int \$a) {}\n",
            'b.php' => "<?php\nfunction other() {}\n",
        ]);
        $report = $workspace->applyRules(RuleSet::fromYaml("rules:\n  - id: r\n    select: 'param#a'\n    message: 'param {{name}}'\n    severity: error\n    do:\n      - attr: { type: float }\n"));

        self::assertSame(['a.php'], $report->files);
        self::assertTrue($report->hasErrors());
        self::assertSame('a.php:2: error [r] param a', (string) $report->entries[0]);
    }

    public function testDiffJoinsHunksSeparatedBySixLines(): void
    {
        $old = implode('', array_map(static fn (int $n): string => "l$n\n", range(1, 20)));
        $new = str_replace(["l3\n", "l10\n"], ["x3\n", "x10\n"], $old);

        self::assertSame(1, substr_count(UnifiedDiff::of('a.txt', $old, $new), '@@ -'));
        self::assertStringContainsString('@@ -1,13 +1,13 @@', UnifiedDiff::of('a.txt', $old, $new));
    }
}
