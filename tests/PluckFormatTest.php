<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Selector\SelectorError;
use Octant\Workspace;
use PHPUnit\Framework\TestCase;
use Octant\Edit\EditErrorCode;

/**
 * `Selection::get()`, `pluck()` i `format()` (dokument 03, rozdziały 3.4 i 4.1).
 */
final class PluckFormatTest extends TestCase
{
    private static function workspace(): Workspace
    {
        return Octant::fromFiles(['test.php' => <<<'PHP'
            <?php
            namespace App;
            class A implements I, J {
                function f(?int $x, $y) {}
                static function g(): void {}
            }
            class B { function h(): void {} }

            PHP]);
    }

    public function testGetReturnsHitsInDocumentOrder(): void
    {
        $hits = self::workspace()->find('method')->get();

        self::assertSame(['f', 'g', 'h'], array_map(static fn ($hit) => $hit->node->name(), $hits));
    }

    public function testPluckOneFieldReturnsValues(): void
    {
        $workspace = self::workspace();

        self::assertSame(['f', 'g', 'h'], $workspace->find('method')->pluck('name'));
        self::assertSame(['App\A::f', 'App\A::g', 'App\B::h'], $workspace->find('method')->pluck('fqn'));
        self::assertSame(['?int', null], $workspace->find('param')->pluck('type'));
        self::assertSame(['test.php', 'test.php'], $workspace->find('class')->pluck('file'));
        self::assertSame(['class', 'class'], $workspace->find('class')->pluck('kind'));
    }

    public function testPluckSeveralFieldsReturnsRows(): void
    {
        $rows = self::workspace()->find('class:as(c)/method')->pluck('c.name', 'name', 'line');

        self::assertSame([
            ['c.name' => 'A', 'name' => 'f', 'line' => 4],
            ['c.name' => 'A', 'name' => 'g', 'line' => 5],
            ['c.name' => 'B', 'name' => 'h', 'line' => 7],
        ], $rows);
    }

    public function testPluckMissingCaptureGivesNull(): void
    {
        self::assertSame([null, null, null], self::workspace()->find('method')->pluck('c.name'));
    }

    public function testPluckUnknownFieldIsError(): void
    {
        $this->expectException(SelectorError::class);
        $this->expectExceptionMessage('Nieznany atrybut "bogus"');
        self::workspace()->find('method')->pluck('name', 'bogus');
    }

    public function testFormatExpandsAttributesAndCaptureAttributes(): void
    {
        $lines = self::workspace()->find('class:as(c)/method')->format('{{c.name}}::{{name}} linia {{line}} [{{c.implements}}]');

        self::assertSame(['A::f linia 4 [App\I, App\J]', 'A::g linia 5 [App\I, App\J]', 'B::h linia 7 []'], $lines);
    }

    public function testFormatCaptureTextWinsOverAttribute(): void
    {
        $lines = self::workspace()->find('class#B:as(line)/method')->format('{{line}}');

        self::assertSame(['class B { function h(): void {} }'], $lines);
    }

    public function testFormatMissingAttributeIsBadTemplate(): void
    {
        try {
            self::workspace()->find('method')->format('{{returns}}');
            self::fail('Oczekiwano błędu bad-template.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::BadTemplate, $error->errorCode);
        }
    }

    public function testFormatUnknownCaptureIsBadTemplate(): void
    {
        try {
            self::workspace()->find('method')->format('{{x.name}}');
            self::fail('Oczekiwano błędu bad-template.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::BadTemplate, $error->errorCode);
        }
    }
}
