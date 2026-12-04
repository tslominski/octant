<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Attr;
use Octant\Code;
use Octant\Edit\Directive;
use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Edit\Op;
use Octant\ErrorCode;
use Octant\Flag;
use Octant\Octant;
use Octant\Role;
use Octant\Rules\RuleError;
use Octant\Rules\RuleErrorCode;
use Octant\Rules\RuleSet;
use Octant\Rules\Severity;
use Octant\Schema\CommonSchema;
use Octant\Selector\SelectorError;
use Octant\Selector\SelectorErrorCode;
use Octant\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * Enumy słownika wspólnego, operacji dyrektyw, wag raportu i kodów błędów.
 */
final class EnumTest extends TestCase
{
    private const SOURCE = <<<'PHP'
        <?php
        class A
        {
            private function f(int $a, $b)
            {
                return $a;
            }

            public static function g(): void
            {
            }
        }

        PHP;

    private static function workspace(): Workspace
    {
        return Octant::fromFiles(['a.php' => self::SOURCE]);
    }

    public function testDictionaryEqualsReferenceTool(): void
    {
        $tools = __DIR__ . '/conformance/tools';
        $code = 'import sys, json; sys.path.insert(0, sys.argv[1]); import selector as s; '
            . 'print(json.dumps({"attrs": sorted(s.ATTRS), "flags": sorted(s.FLAGS), "roles": sorted(s.ROLES)}))';
        $output = shell_exec(sprintf('python3 -B -c %s %s', escapeshellarg($code), escapeshellarg($tools)));
        self::assertIsString($output, 'Nie udało się uruchomić python3.');
        /** @var array{attrs: list<string>, flags: list<string>, roles: list<string>} $reference */
        $reference = json_decode($output, true, 8, JSON_THROW_ON_ERROR);

        foreach (['attrs' => Attr::values(), 'flags' => Flag::values(), 'roles' => Role::values()] as $name => $values) {
            sort($values);
            self::assertSame($reference[$name], $values, $name);
        }
    }

    public function testSchemaListsComeFromEnums(): void
    {
        self::assertSame(Attr::values(), CommonSchema::attrs());
        self::assertSame(Flag::values(), CommonSchema::flags());
        self::assertSame(Role::values(), CommonSchema::roles());
        self::assertSame('lang-version', Attr::LangVersion->value);
        self::assertSame('class', Attr::ClassName->value);
        self::assertSame('namespace', Attr::NamespaceName->value);
        self::assertSame('by-ref', Flag::ByRef->value);
        foreach (CommonSchema::KIND_ATTRS as $kind => $attrs) {
            self::assertSame([], array_diff($attrs, Attr::values()), $kind);
        }
    }

    public function testSelectorChainAcceptsEnums(): void
    {
        $workspace = self::workspace();

        self::assertSame(
            (string) $workspace->method()->is('static')->selector(),
            (string) $workspace->method()->is(Flag::Static)->selector(),
        );
        self::assertSame(
            (string) $workspace->method()->is('static', 'private')->selector(),
            (string) $workspace->method()->is(Flag::Static, Flag::Private)->selector(),
        );
        self::assertSame(
            (string) $workspace->method()->where('params', '>=', 2)->selector(),
            (string) $workspace->method()->where(Attr::Params, '>=', 2)->selector(),
        );
        self::assertSame(
            (string) $workspace->method()->children('*')->role('params')->selector(),
            (string) $workspace->method()->children('*')->role(Role::Params)->selector(),
        );
    }

    public function testReadersAcceptEnums(): void
    {
        $selection = self::workspace()->find('class:as(c)/method');

        self::assertSame($selection->pluck('name'), $selection->pluck(Attr::Name));
        self::assertSame($selection->pluck('name', 'line'), $selection->pluck(Attr::Name, Attr::Line));
        $hit = $selection->get()[0];
        self::assertSame($hit->field('name'), $hit->field(Attr::Name));
        self::assertSame('f', $hit->node->attr(Attr::Name));
        self::assertSame($hit->node->attr('params'), $hit->node->attr(Attr::Params));
        self::assertSame($hit->node->child('params', 1)?->text(), $hit->node->child(Role::Params, 1)?->text());
        self::assertSame('$b', $hit->node->child(Role::Params, 1)?->text());
    }

    public function testDirectivesAcceptEnums(): void
    {
        $withStrings = self::workspace();
        $withStrings->find('param#a')->attr('type', 'float');
        $withStrings->find('method#g')->removeFlag('static');
        $withStrings->find('method#g')->append('return;', 'body');
        $withStrings->find('method#f')->prepend('string $first', 'params');
        $withStrings->find('class#A')->addFlag('final');
        $withStrings->find('function-like#f')->toggleFlag('static');

        $withEnums = self::workspace();
        $withEnums->find('param#a')->attr(Attr::Type, 'float');
        $withEnums->find('method#g')->removeFlag(Flag::Static);
        $withEnums->find('method#g')->append('return;', Role::Body);
        $withEnums->find('method#f')->prepend('string $first', Role::Params);
        $withEnums->find('class#A')->addFlag(Flag::Final);
        $withEnums->find('function-like#f')->toggleFlag(Flag::Static);

        $diff = $withStrings->diff();
        self::assertNotSame('', $diff);
        self::assertSame($diff, $withEnums->diff());
    }

    public function testFragmentAcceptsEnums(): void
    {
        $withStrings = Code::class('Money')->addFlag('final')
            ->method('of')->addFlag('public', 'static')->attr('returns', 'self')
                ->param('amount')->attr('type', 'int')
            ->root()->append('use Timestamps;', 'body');
        $withEnums = Code::class('Money')->addFlag(Flag::Final)
            ->method('of')->addFlag(Flag::Public, Flag::Static)->attr(Attr::Returns, 'self')
                ->param('amount')->attr(Attr::Type, 'int')
            ->root()->append('use Timestamps;', Role::Body);

        self::assertSame($withStrings->render('php', '8.2'), $withEnums->render('php', '8.2'));
    }

    public function testDataFormOfDirectiveAcceptsStringAndEnum(): void
    {
        self::assertSame(Op::Attr, Directive::fromArray(['op' => 'attr', 'key' => 'type', 'value' => 'float'])[0]->op);
        self::assertSame(Op::Attr, Directive::fromArray(['op' => Op::Attr, 'key' => Attr::Type, 'value' => 'float'])[0]->op);
        self::assertSame('type', Directive::fromArray(['op' => Op::Attr, 'key' => Attr::Type, 'value' => 'float'])[0]->key);
        self::assertSame(Op::RemoveFlag, Directive::fromArray(['removeFlag' => 'static'])[0]->op);
        self::assertSame(16, count(Op::cases()));
    }

    public function testErrorCodesAreEnums(): void
    {
        try {
            self::workspace()->find('metod');
            self::fail('Oczekiwano błędu unknown-kind.');
        } catch (SelectorError $error) {
            self::assertSame(SelectorErrorCode::UnknownKind, $error->errorCode);
            self::assertSame('unknown-kind', $error->errorCode->value);
        }
        try {
            self::workspace()->find('class#A')->attr(Attr::Returns, 'int');
            self::fail('Oczekiwano błędu not-applicable.');
        } catch (EditError $error) {
            $label = match ($error->errorCode) {
                EditErrorCode::NotApplicable => 'nie dotyczy',
                EditErrorCode::BadTemplate, EditErrorCode::StaleNode, EditErrorCode::Version,
                EditErrorCode::EditConflict, EditErrorCode::MutateConflict, EditErrorCode::FileChanged,
                EditErrorCode::SyntaxAfterEdit, EditErrorCode::FileExists,
                EditErrorCode::SymbolExists, EditErrorCode::AmbiguousReference => 'inny',
            };
            self::assertSame('nie dotyczy', $label);
        }
        self::assertSame(16, count(SelectorErrorCode::cases()));
        self::assertSame(11, count(EditErrorCode::cases()));
        self::assertInstanceOf(ErrorCode::class, RuleErrorCode::BadRules);
    }

    public function testSeverityIsEnum(): void
    {
        $rules = RuleSet::fromArray(['rules' => [
            ['id' => 'a', 'select' => 'method.static', 'message' => '{{name}}', 'severity' => 'error'],
            ['id' => 'b', 'select' => 'method.private', 'message' => '{{name}}'],
            ['id' => 'c', 'select' => 'class', 'message' => '{{name}}', 'severity' => Severity::Info],
        ]]);
        $report = self::workspace()->applyRules($rules);

        self::assertSame([Severity::Error, Severity::Warning, Severity::Info], array_map(static fn ($entry) => $entry->severity, $report->entries));
        self::assertSame('error', $report->toArray()[0]['severity']);
        self::assertTrue($report->hasErrors());

        try {
            RuleSet::fromArray(['rules' => [['id' => 'a', 'select' => 'class', 'message' => 'x', 'severity' => 'fatal']]]);
            self::fail('Oczekiwano błędu bad-rules.');
        } catch (RuleError $error) {
            self::assertSame(RuleErrorCode::BadRules, $error->errorCode);
        }
    }
}
