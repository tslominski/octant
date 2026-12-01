<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Code;
use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Octant;
use Octant\Php\PhpSchema;
use Octant\Rules\RuleSet;
use Octant\Schema\SchemaSet;
use Octant\Selector\Printer;
use Octant\Selector\SelectorCompiler;
use Octant\Tests\Support\TreeNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * Sekwencja `\\` w selektorze, kilka tekstów w `append()` fragmentu, `addImport()`, przestrzeń
 * nazw bez klamr jako cel wstawienia i łamanie długich sygnatur (dokument 02, rozdział 3.3;
 * dokument 03, rozdziały 4.1, 13.3 i 13.5).
 */
final class Fixes2Test extends TestCase
{
    private const NAMESPACED = "<?php\nnamespace App\\Domain;\n\nclass Order {}\n";

    public function testDoubleBackslashInSelectorIsOneBackslash(): void
    {
        $workspace = Octant::fromFiles(['a.php' => self::NAMESPACED]);

        foreach ([
            'class#"App\\\\Domain\\\\Order"',
            'class#"App\\Domain\\Order"',
            'class#App\\\\Domain\\\\Order',
            'class[fqn^="App\\\\Domain\\\\"]',
            'class[fqn^="App\\Domain\\"]',
            'class[fqn=App\\\\Domain\\\\Order]',
        ] as $selector) {
            self::assertSame(['Order'], $workspace->find($selector)->pluck('name'), $selector);
        }
        self::assertSame([], $workspace->find('class#"App\\\\\\\\Domain\\\\\\\\Order"')->pluck('name'));
    }

    public function testRegexBodyKeepsDoubleBackslash(): void
    {
        $workspace = Octant::fromFiles(['a.php' => self::NAMESPACED]);

        self::assertSame(['Order'], $workspace->find('class#r"^App\\\\Domain\\\\Order$"')->pluck('name'));
    }

    public function testPrinterDoublesRunsOfBackslashes(): void
    {
        $compiler = new SelectorCompiler(new SchemaSet(new PhpSchema()));
        foreach (['class#"a\\\\\\\\b"', 'class#"App\\Domain\\"', 'class[fqn="a\\\\\\\\\\\\b"]', 'string:contains("C:\\\\\\\\x")'] as $selector) {
            $tree = $compiler->parse($selector);
            $text = Printer::selectorList($tree);

            self::assertSame(TreeNormalizer::fromAst($tree), TreeNormalizer::fromAst($compiler->parse($text)), $selector . ' → ' . $text);
        }
        // Pojedynczy znak zostaje pojedynczy, ciąg dwóch znaków jest podwajany.
        self::assertSame('class#App\\Domain\\Order', Printer::selectorList($compiler->parse('class#App\\\\Domain\\\\Order')));
        self::assertSame('class#a\\\\\\\\b', Printer::selectorList($compiler->parse('class#"a\\\\\\\\b"')));
    }

    public function testFragmentAppendTakesSeveralTexts(): void
    {
        $text = Code::function('sum')->append('$a = 1;', '$b = 2;', 'return $a + $b;')->render('php', '8.2');

        self::assertSame("function sum()\n{\n    \$a = 1;\n    \$b = 2;\n    return \$a + \$b;\n}", $text);
    }

    public function testAddImportPlacesUseStatement(): void
    {
        $workspace = Octant::fromFiles([
            'a.php' => "<?php\nnamespace App;\n\nuse X\\Y;\n\nclass A {}\n",
            'b.php' => "<?php\nnamespace App;\nclass B {}\n",
            'c.php' => "<?php\nclass C {}\n",
        ]);
        $workspace->find('class')->addImport('Vendor\\Tool');

        self::assertSame([
            'a.php' => "<?php\nnamespace App;\n\nuse X\\Y;\nuse Vendor\\Tool;\n\nclass A {}\n",
            'b.php' => "<?php\nnamespace App;\n\nuse Vendor\\Tool;\n\nclass B {}\n",
            'c.php' => "<?php\n\nuse Vendor\\Tool;\n\nclass C {}\n",
        ], $workspace->dump());
    }

    public function testAddImportIsIdempotentAcrossCalls(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nnamespace App;\n\nclass A {}\nclass B {}\n"]);
        $workspace->find('class#A')->addImport('Vendor\\Tool');
        $workspace->find('class#B')->addImport('Vendor\\Tool')->addImport('Vendor\\Other', 'O');

        self::assertSame("<?php\nnamespace App;\n\nuse Vendor\\Tool;\nuse Vendor\\Other as O;\n\nclass A {}\nclass B {}\n", $workspace->dump()['a.php']);
        $existing = Octant::fromFiles(['a.php' => "<?php\nuse Vendor\\Tool;\nclass A {}\n"]);
        $existing->find('class')->addImport('\\Vendor\\Tool');
        self::assertSame([], $existing->dump());
    }

    public function testAddImportCollisionIsSymbolExists(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nnamespace App;\n\nuse Other\\Tool;\n\nclass A {}\n"]);
        try {
            $workspace->find('class#A')->addImport('Vendor\\Tool');
            self::fail('Oczekiwano błędu symbol-exists.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::SymbolExists, $error->errorCode);
        }
        self::assertSame([], $workspace->dump());
    }

    public function testAddImportInRuleFile(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nnamespace App;\n\nclass A {}\n"]);
        $workspace->applyRules(RuleSet::fromArray(['rules' => [
            ['id' => 'import', 'select' => 'class#A', 'do' => [['addImport' => ['fqn' => 'Vendor\\Tool', 'alias' => 'T']]]],
        ]]));

        self::assertSame("<?php\nnamespace App;\n\nuse Vendor\\Tool as T;\n\nclass A {}\n", $workspace->dump()['a.php']);
    }

    public function testAppendToUnbracedNamespace(): void
    {
        $workspace = Octant::fromFiles([
            'a.php' => "<?php\nnamespace App;\n",
            'b.php' => "<?php\nnamespace A;\nclass P {}\nnamespace B;\nclass Q {}\n",
        ]);
        $workspace->find('namespace#App')->append(Code::class('Z'));
        $workspace->find('namespace#A')->append('function f() {}');

        self::assertSame("<?php\nnamespace App;\n\nclass Z\n{\n}\n", $workspace->dump()['a.php']);
        self::assertSame("<?php\nnamespace A;\nclass P {}\nfunction f() {}\nnamespace B;\nclass Q {}\n", $workspace->dump()['b.php']);
    }

    public function testLongSignatureIsWrapped(): void
    {
        $build = static fn (string $name) => Code::function($name)
            ->param('alpha', type: 'int')
            ->param('beta', type: 'array', default: "['a' => 1, 'b' => f(1, 2)]")
            ->param('gamma', type: 'string', default: "'x, y)'");
        $fixed = strlen(explode("\n", $build('f')->render('php', '8.2'))[0]) - 1;

        $short = $build(str_repeat('f', 120 - $fixed))->render('php', '8.2');
        self::assertSame(120, strlen(explode("\n", $short)[0]));
        self::assertStringEndsWith(")\n{\n}", $short);

        $name = str_repeat('f', 121 - $fixed);
        self::assertSame(
            "function {$name}(\n    int \$alpha,\n    array \$beta = ['a' => 1, 'b' => f(1, 2)],\n    string \$gamma = 'x, y)',\n) {\n}",
            $build($name)->render('php', '8.2'),
        );
        self::assertStringContainsString("    string \$gamma = 'x, y)'\n) {", $build($name)->render('php', '7.4'));
    }
}
