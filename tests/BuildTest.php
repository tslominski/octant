<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Code;
use Octant\Edit\EditError;
use Octant\Octant;
use Octant\Selector\SelectorError;
use PHPUnit\Framework\TestCase;
use Octant\Selector\SelectorErrorCode;
use Octant\Edit\EditErrorCode;

/**
 * Zachowania budowniczego kodu (dokument 03, rozdział 13), których zestaw `build` nie obejmuje.
 */
final class BuildTest extends TestCase
{
    public function testExampleFromSpecificationRoundTrips(): void
    {
        $code = Code::class('Money')->addFlag('final')
            ->method('of', returns: 'self')->addFlag('public', 'static')
                ->append('return new self($amount, $currency);')
                ->param('amount', type: 'int')
                ->param('currency', type: 'string', default: "'EUR'");

        $workspace = Octant::fromFiles(['src/Old.php' => "<?php\nnamespace App\\Domain;\n\nclass Old\n{\n}\n"]);
        $workspace->find('namespace#App\Domain')->append($code);
        $workspace->create('src/Domain/Money.php', Code::namespace('App\Domain')->append($code));
        $workspace->commit();

        $selector = 'class#Money.final/method#of.public.static[returns=self]/param#currency[type=string]';
        self::assertSame(['src/Domain/Money.php', 'src/Old.php'], $workspace->find($selector)->pluck('file'));
    }

    public function testCreateMixesTextAndFragments(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\n"]);
        $workspace->create('b.php', Code::kind('declare', 'strict_types', value: '1'), "require __DIR__ . '/a.php';", Code::function('f'));
        $workspace->commit();

        self::assertSame("<?php\n\ndeclare (strict_types=1);\nrequire __DIR__ . '/a.php';\nfunction f()\n{\n}\n", $workspace->content('b.php'));
    }

    public function testWriteUnderAnotherRootIncludesCreatedFile(): void
    {
        $root = sys_get_temp_dir() . '/octant-build-root-' . bin2hex(random_bytes(6));
        try {
            $workspace = Octant::fromFiles(['a.php' => "<?php\nclass A\n{\n}\n"]);
            $workspace->create('deep/b.php', Code::class('B'));

            self::assertSame(['deep/b.php'], $workspace->write($root));
            self::assertSame("<?php\n\nclass B\n{\n}\n", file_get_contents($root . '/deep/b.php'));
        } finally {
            @unlink($root . '/deep/b.php');
            @rmdir($root . '/deep');
            @rmdir($root);
        }
    }

    public function testCreatedFileIsQueryableAndEditableAfterCommit(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\n"]);
        $workspace->create('b.php', Code::class('B'));
        $workspace->commit();
        $workspace->find('class#B')->addFlag('final');

        self::assertSame(['b.php' => "<?php\n\nfinal class B\n{\n}\n"], $workspace->dump());
    }

    public function testStringOutsideRoleDictionaryIsText(): void
    {
        $function = Code::function('f')->append('$a = 1;', '$b = 2;', 'return $a + $b;');

        self::assertSame(['$a = 1;', '$b = 2;', 'return $a + $b;'], $function->children('body'));
    }

    public function testLastStringEqualToRoleNameIsRole(): void
    {
        $method = Code::method('f')->append('/** Opis. */', 'doc');

        self::assertSame(['/** Opis. */'], $method->children('doc'));
        self::assertSame([], $method->children('body'));
    }

    public function testFirstStringEqualToRoleNameIsText(): void
    {
        self::assertSame(['body'], Code::function('f')->append('body')->children('body'));
        self::assertSame(['doc'], Code::function('f')->append('doc', \Octant\Role::Body)->children('body'));
    }

    public function testRenderForLanguageWithoutPluginIsNotApplicable(): void
    {
        try {
            Code::class('A')->render('rust', '1.80');
            self::fail('Oczekiwano błędu not-applicable.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::NotApplicable, $error->errorCode);
        }
    }

    public function testCreateInFileWithoutLanguagePluginAcceptsOnlyText(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\n"]);
        $workspace->create('notes.txt', "tekst\n");
        try {
            $workspace->create('other.txt', Code::class('A'));
            self::fail('Oczekiwano błędu not-applicable.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::NotApplicable, $error->errorCode);
        }
        $workspace->commit();

        self::assertSame("tekst\n", $workspace->content('notes.txt'));
    }
}
