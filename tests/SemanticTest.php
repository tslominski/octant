<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Attr;
use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Edit\Op;
use Octant\Octant;
use Octant\Rules\RuleError;
use Octant\Rules\RuleSet;
use Octant\Unresolved;
use Octant\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * Zachowania poziomu S2, których zestaw `semantic` nie obejmuje: API, postać danych, plik reguł, komunikaty.
 */
final class SemanticTest extends TestCase
{
    private static function workspace(): Workspace
    {
        return Octant::fromFiles([
            'src/repos.php' => "<?php\nclass UserRepo {\n    public function save(): void {}\n    public function load(): void {}\n}\n",
            'src/main.php' => "<?php\nfunction store(\$repo): void {\n    \$repo->save();\n}\n\n(new UserRepo())->load();\n",
        ]);
    }

    public function testRefsIsAvailableInPluckFormatAndWhere(): void
    {
        $workspace = self::workspace();

        self::assertSame([['name' => 'save', 'refs' => 1], ['name' => 'load', 'refs' => 1]], $workspace->find('method')->pluck('name', Attr::Refs));
        self::assertSame(['UserRepo: 1'], $workspace->find('class')->format('{{name}}: {{refs}}'));
        self::assertSame(['store'], $workspace->function()->where(Attr::Refs, '=', 0)->pluck('name'));
        self::assertNull($workspace->find('param')->get()[0]->node->attr('refs'));
    }

    public function testAmbiguousReferenceMessageListsPlaces(): void
    {
        try {
            self::workspace()->find('method#save')->renameSymbol('persist');
            self::fail('Oczekiwano błędu ambiguous-reference.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::AmbiguousReference, $error->errorCode);
            self::assertStringContainsString('src/main.php:3', $error->getMessage());
        }
    }

    public function testUnresolvedEnumAndDataFormsAreEquivalent(): void
    {
        $expected = self::workspace();
        $expected->find('method#save')->renameSymbol('persist', Unresolved::Rename);

        $short = self::workspace();
        $short->find('method#save')->apply([['renameSymbol' => ['name' => 'persist', 'unresolved' => 'rename']]]);
        $withOp = self::workspace();
        $withOp->find('method#save')->apply([['op' => Op::RenameSymbol, 'name' => 'persist', 'unresolved' => Unresolved::Rename]]);

        self::assertStringContainsString('$repo->persist();', $expected->diff());
        self::assertSame($expected->diff(), $short->diff());
        self::assertSame($expected->diff(), $withOp->diff());
    }

    public function testRulesFileAcceptsRenameSymbol(): void
    {
        $rules = RuleSet::fromYaml(<<<'YAML'
            rules:
              - id: rename-save
                select: 'method#save'
                do:
                  - renameSymbol: { name: persist, unresolved: skip }
              - id: rename-store
                select: 'function#store'
                do:
                  - renameSymbol: keep
            YAML);
        $workspace = self::workspace();
        $workspace->applyRules($rules);

        self::assertStringContainsString('function persist()', $workspace->content('src/repos.php'));
        self::assertStringContainsString('function keep($repo)', $workspace->content('src/main.php'));
        // Odwołanie możliwe zostaje przy unresolved: skip.
        self::assertStringContainsString('$repo->save();', $workspace->content('src/main.php'));
    }

    public function testRulesFileRejectsUnknownUnresolvedValue(): void
    {
        $this->expectException(RuleError::class);
        RuleSet::fromYaml("rules:\n  - id: r\n    select: 'method#save'\n    do:\n      - renameSymbol: { name: persist, unresolved: maybe }\n");
    }

    public function testRenameSymbolOnStaleSelectionIsStaleNode(): void
    {
        $workspace = self::workspace();
        $selection = $workspace->find('method#load');
        $selection->get();
        $workspace->find('class#UserRepo')->renameSymbol('Repo');
        $workspace->commit();

        try {
            $selection->renameSymbol('fetch');
            self::fail('Oczekiwano błędu stale-node.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::StaleNode, $error->errorCode);
        }
    }

    public function testRenameSymbolOnEmptySelectionDoesNothing(): void
    {
        $workspace = self::workspace();
        $workspace->find('method#missing')->renameSymbol('x');

        self::assertSame('', $workspace->diff());
    }

    public function testResetDropsPendingRenames(): void
    {
        $workspace = Octant::fromFiles([
            'a.php' => "<?php\nnamespace App;\nclass User {}\nclass Admin {}\n",
        ]);
        $workspace->find('class#User')->renameSymbol('Customer');
        $workspace->reset();
        // Po reset() poprzednia zmiana nazwy nie czeka, więc nazwa Customer jest wolna.
        $workspace->find('class#Admin')->renameSymbol('Customer');

        self::assertStringContainsString('+class Customer {}', $workspace->diff());
        self::assertStringContainsString(' class User {}', $workspace->diff());
    }
}
