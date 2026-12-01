<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Cli\Application;
use Octant\Code;
use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Octant;
use Octant\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * Poprawki po pierwszym użyciu biblioteki poza zestawem zgodności (katalog `example/`).
 */
final class FixesTest extends TestCase
{
    private const MODIFIERS = "<?php\nclass A {\n    private function f(): int { return 1; }\n    function g() {}\n    public static function h() {}\n    public static \$p;\n}\n";

    private static function modifiers(): Workspace
    {
        return Octant::fromFiles(['a.php' => self::MODIFIERS]);
    }

    private static function line(Workspace $workspace, int $line): string
    {
        return explode("\n", $workspace->dump()['a.php'] ?? self::MODIFIERS)[$line - 1];
    }

    // --- kilka zmian modyfikatorów jednego węzła ------------------------------------------------

    public function testRemoveThenAddVisibilityReplacesModifier(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#f')->removeFlag('private')->addFlag('protected');

        self::assertSame('    protected function f(): int { return 1; }', self::line($workspace, 3));
    }

    public function testAddThenRemoveVisibilityGivesSameResult(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#f')->addFlag('protected');
        $workspace->find('method#f')->removeFlag('private');

        self::assertSame('    protected function f(): int { return 1; }', self::line($workspace, 3));
    }

    public function testTwoAddedModifiersAreBothWritten(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#f')->addFlag('static')->addFlag('final');

        self::assertSame('    final private static function f(): int { return 1; }', self::line($workspace, 3));
    }

    public function testTwoRemovedModifiersAreBothRemoved(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#h')->removeFlag('static')->removeFlag('public');

        self::assertSame('    function h() {}', self::line($workspace, 5));
    }

    public function testRepeatedSameChangeCountsOnce(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#g')->addFlag('static')->addFlag('static');

        self::assertSame('    static function g() {}', self::line($workspace, 4));
    }

    public function testVisibilityAttrAndFlagOnOneNode(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#f')->attr('visibility', 'public')->addFlag('static');

        self::assertSame('    public static function f(): int { return 1; }', self::line($workspace, 3));
    }

    public function testTwoVisibilitiesAreConflict(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#f')->addFlag('protected')->addFlag('public');

        self::assertSame(EditErrorCode::EditConflict, self::commitError($workspace));
    }

    public function testAddAndRemoveOfSameModifierIsConflict(): void
    {
        $workspace = self::modifiers();
        $workspace->find('method#h')->removeFlag('static')->addFlag('static');

        self::assertSame(EditErrorCode::EditConflict, self::commitError($workspace));
    }

    public function testRemovingEveryModifierOfPropertyIsNotApplicable(): void
    {
        $workspace = self::modifiers();
        $workspace->find('property#p')->removeFlag('static')->removeFlag('public');

        self::assertSame(EditErrorCode::NotApplicable, self::commitError($workspace));
    }

    private static function commitError(Workspace $workspace): ?EditErrorCode
    {
        try {
            $workspace->commit();
        } catch (EditError $error) {
            return $error->errorCode;
        }

        return null;
    }

    // --- attr('extends'), attr('implements') ----------------------------------------------------

    public function testExtendsAndImplementsOnExistingDeclarations(): void
    {
        $source = "<?php\nclass A {}\nclass B extends Base implements I, J\n{\n}\ninterface K {}\ninterface L extends K {}\nenum E: string implements I { case X = 'x'; }\nenum F {}\n";
        $cases = [
            ['class#A', 'implements', ['I', '\App\J'], 'class A implements I, \App\J {}'],
            ['class#A', 'extends', 'Base', 'class A extends Base {}'],
            ['class#B', 'implements', null, 'class B extends Base'],
            ['class#B', 'extends', null, 'class B implements I, J'],
            ['class#B', 'implements', 'X', 'class B extends Base implements X'],
            ['class#B', 'extends', 'Other', 'class B extends Other implements I, J'],
            ['interface#K', 'extends', ['M', 'N'], 'interface K extends M, N {}'],
            ['interface#L', 'extends', null, 'interface L {}'],
            ['enum#E', 'implements', ['I', 'J'], "enum E: string implements I, J { case X = 'x'; }"],
            ['enum#F', 'implements', 'I', 'enum F implements I {}'],
            ['enum#E', 'implements', null, "enum E: string { case X = 'x'; }"],
        ];
        foreach ($cases as [$selector, $key, $value, $expected]) {
            $workspace = Octant::fromFiles(['a.php' => $source]);
            $workspace->find($selector)->attr($key, $value);
            self::assertStringContainsString("\n" . $expected . "\n", $workspace->dump()['a.php'], sprintf('%s %s', $selector, $key));
        }

        $workspace = Octant::fromFiles(['a.php' => $source]);
        $workspace->find('class#B')->attr('implements', ['I', 'J']);
        self::assertSame('', $workspace->diff(), 'stan docelowy równy faktycznemu nie tworzy edycji');

        $workspace = Octant::fromFiles(['a.php' => $source]);
        $workspace->find('class#A')->attr('implements', 'I')->attr('extends', 'Base');
        self::assertStringContainsString('class A extends Base implements I {}', $workspace->dump()['a.php']);
        self::assertSame(1, count($workspace->find('class#A[extends=Base][implements~=I]')->get()));
    }

    public function testExtendsAndImplementsNotApplicable(): void
    {
        $source = "<?php\nclass A {}\ninterface K {}\nenum F {}\ntrait T {}\n";
        foreach ([['trait#T', 'implements', 'I'], ['interface#K', 'implements', 'I'], ['enum#F', 'extends', 'I'], ['class#A', 'extends', ['X', 'Y']]] as [$selector, $key, $value]) {
            try {
                Octant::fromFiles(['a.php' => $source])->find($selector)->attr($key, $value);
                self::fail(sprintf('Oczekiwano not-applicable: %s %s.', $selector, $key));
            } catch (EditError $error) {
                self::assertSame(EditErrorCode::NotApplicable, $error->errorCode);
            }
        }
    }

    // --- parametr promowany we fragmencie -------------------------------------------------------

    public function testPromotedParameter(): void
    {
        $build = static fn () => Code::class('Money')
            ->method('__construct')->addFlag('public')
                ->param('amount', type: 'int')->addFlag('private', 'readonly')
                ->param('currency', type: 'string', default: "'EUR'", visibility: 'protected');

        self::assertStringContainsString(
            "public function __construct(private readonly int \$amount, protected string \$currency = 'EUR')",
            $build()->render('php', '8.2'),
        );
        self::assertSame(EditErrorCode::Version, self::renderError($build(), '8.0'), 'readonly od 8.1');
        self::assertSame(
            EditErrorCode::Version,
            self::renderError(Code::class('M')->method('__construct')->param('a')->addFlag('public'), '7.4'),
        );
        self::assertNull(self::renderError(Code::class('M')->method('__construct')->param('a')->addFlag('public'), '8.0'));
        self::assertSame(
            EditErrorCode::NotApplicable,
            self::renderError(Code::class('M')->method('of')->param('a')->addFlag('public'), '8.2'),
        );
        self::assertSame(EditErrorCode::NotApplicable, self::renderError(Code::function('f')->param('a')->addFlag('private'), '8.2'));
        self::assertSame(
            EditErrorCode::NotApplicable,
            self::renderError(Code::class('M')->method('__construct')->param('a')->addFlag('readonly'), '8.2'),
            'readonly wymaga typu',
        );

        $workspace = Octant::fromFiles(['a.php' => "<?php\n"]);
        $workspace->create('Money.php', $build());
        $workspace->commit();
        self::assertSame(['amount', 'currency'], $workspace->find('method#__construct/param.promoted')->pluck('name'));
    }

    private static function renderError(\Octant\Build\Fragment $fragment, string $version): ?EditErrorCode
    {
        try {
            $fragment->render('php', $version);
        } catch (EditError $error) {
            return $error->errorCode;
        }

        return null;
    }

    // --- puste linie w wydruku fragmentu --------------------------------------------------------

    public function testFragmentPrintSeparatesMembers(): void
    {
        $code = Code::namespace('App')->append(Code::import('A\B'), Code::import('A\C'))
            ->class('X')
                ->kind('trait-use', 'T')->end()
                ->const('A', value: '1')->end()
                ->const('B', value: '2')->end()
                ->property('p', type: 'int')->end()
                ->method('f')->append('return 1;')->end()
                ->method('g');

        self::assertSame(<<<'PHP'
            namespace App;

            use A\B;
            use A\C;

            class X
            {
                use T;

                const A = 1;
                const B = 2;

                public int $p;

                function f()
                {
                    return 1;
                }

                function g()
                {
                }
            }
            PHP, $code->render('php', '8.2'));
    }

    // --- remove() a puste linie -----------------------------------------------------------------

    public function testRemoveLeavesOneBlankLine(): void
    {
        $cases = [
            ["<?php\n\nnamespace App;\n\nuse A\\B;\n\nclass X {}\n", 'import', "<?php\n\nnamespace App;\n\nclass X {}\n"],
            ["<?php\r\n\r\nuse A\\B;\r\n\r\nclass X {}\r\n", 'import', "<?php\r\n\r\nclass X {}\r\n"],
            ["<?php\nclass A\n{\n    function a() {}\n\n    function b() {}\n\n    function c() {}\n}\n", 'method#b', "<?php\nclass A\n{\n    function a() {}\n\n    function c() {}\n}\n"],
            ["<?php\nclass A\n{\n    function a() {}\n\n    function c() {}\n}\n", 'method#c', "<?php\nclass A\n{\n    function a() {}\n}\n"],
            ["<?php\nfunction f() {\n    \$a = 1;\n    g();\n    return \$a;\n}\n", 'expression-statement:has(>call#g)', "<?php\nfunction f() {\n    \$a = 1;\n    return \$a;\n}\n"],
        ];
        foreach ($cases as [$source, $selector, $expected]) {
            $workspace = Octant::fromFiles(['a.php' => $source]);
            $workspace->find($selector)->remove();
            self::assertSame($expected, $workspace->dump()['a.php'], $selector);
        }

        $workspace = Octant::fromFiles(['a.php' => "<?php\nclass A\n{\n    function a() {}\n\n    function b() {}\n\n    function c() {}\n\n    function d() {}\n}\n"]);
        $workspace->find('method#b, method#c')->remove();
        self::assertSame("<?php\nclass A\n{\n    function a() {}\n\n    function d() {}\n}\n", $workspace->dump()['a.php']);
    }

    // --- zapytanie względem dopasowania ---------------------------------------------------------

    public function testHitQueriesRelativeToItsNode(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nclass A { function f(int \$x, \$y) { if (\$x) { return g(\$y); } } function h() {} }\nclass B { function k(\$z) {} }\n"]);
        $classes = $workspace->find('class')->get();

        self::assertSame(['f', 'h'], $classes[0]->members('method')->pluck('name'));
        self::assertSame(['k'], $classes[1]->members('method')->pluck('name'));
        $method = $classes[0]->members('method')->get()[0];
        self::assertSame(['x', 'y'], $method->children('param')->pluck('name'));
        self::assertSame(['g'], $method->find('call')->pluck('name'));
        self::assertSame([], $method->children('call')->pluck('name'));
        self::assertSame(['z'], $classes[1]->find('param')->pluck('name'));
        self::assertSame(['f', 'h'], $workspace->find('method#f')->parent()->get()[0]->find('method')->pluck('name'));

        $method->find('param#x')->attr('type', 'float');
        self::assertStringContainsString('function f(float $x, $y)', $workspace->dump()['a.php']);
    }

    // --- wiersz poleceń -------------------------------------------------------------------------

    public function testExplainAndSchemaArePolish(): void
    {
        $cli = new Application();
        $explain = $cli->run(['explain', 'file/class.final > method'], sys_get_temp_dir());

        self::assertSame(0, $explain->exit);
        self::assertStringContainsString('selektor: file/class.final>method', $explain->stdout);
        self::assertStringContainsString('krok 2: bezpośrednio w (bez przekraczania deklaracji): krok 1; rodzaj class', $explain->stdout);
        self::assertStringContainsString('krok 3: dziecko w drzewie składniowym: krok 2; rodzaj method', $explain->stdout);
        self::assertDoesNotMatchRegularExpression('/\b(step|kind|matching|declared|descendant)\b/', $explain->stdout);

        $schema = $cli->run(['schema', 'php'], sys_get_temp_dir());
        self::assertStringContainsString("rodzaje:\n", $schema->stdout);
        self::assertStringContainsString("atrybuty każdego węzła:\n", $schema->stdout);
    }
}
