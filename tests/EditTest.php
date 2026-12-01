<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Edit\EditError;
use Octant\Hit;
use Octant\Octant;
use PhpParser\Node\Identifier;
use PHPUnit\Framework\TestCase;
use Octant\Edit\EditErrorCode;

/**
 * Zbiór zmian, migawka i zapis (dokument 03, rozdziały 4.2–4.4) poza zakresem zestawu `edit`.
 */
final class EditTest extends TestCase
{
    private const CODE = "<?php\n\nfunction  keep( \$a ){ return  \$a ;}\n";

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/octant-edit-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/src', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testEmptyCommitLeavesFileByteIdentical(): void
    {
        file_put_contents($this->dir . '/src/a.php', "\xEF\xBB\xBF" . str_replace("\n", "\r\n", self::CODE));
        $before = (string) file_get_contents($this->dir . '/src/a.php');
        $workspace = Octant::open($this->dir);

        $report = $workspace->commit();
        $workspace->find('function#missing')->remove();
        $workspace->find('function#keep')->rename('keep');

        self::assertSame([], $report->files);
        self::assertSame([], $workspace->commit()->files);
        self::assertSame([], $workspace->write());
        self::assertSame('', $workspace->diff());
        self::assertSame($before, file_get_contents($this->dir . '/src/a.php'));
        self::assertSame($before, $workspace->content('src/a.php'));
    }

    public function testWriteInPlaceKeepsPermissionsAndAllowsNextCommit(): void
    {
        $path = $this->dir . '/src/a.php';
        file_put_contents($path, "<?php\nold(1);\n");
        chmod($path, 0o640);
        $workspace = Octant::open($this->dir);

        $workspace->find('old()')->rename('fresh');
        self::assertSame("<?php\nold(1);\n", file_get_contents($path), 'commit() i dump() nie zapisują plików');
        self::assertSame(['src/a.php' => "<?php\nfresh(1);\n"], $workspace->dump());
        self::assertSame(['src/a.php'], $workspace->write());
        self::assertSame("<?php\nfresh(1);\n", file_get_contents($path));
        self::assertSame(0o640, fileperms($path) & 0o777);
        self::assertSame([], $workspace->dump());

        $workspace->find('fresh()')->rename('newest');
        self::assertSame(['src/a.php'], $workspace->write());
        self::assertSame("<?php\nnewest(1);\n", file_get_contents($path));
    }

    public function testWriteUnderOtherRoot(): void
    {
        file_put_contents($this->dir . '/src/a.php', "<?php\nold(1);\n");
        file_put_contents($this->dir . '/src/b.php', "<?php\nother();\n");
        $workspace = Octant::open($this->dir . '/src');
        $workspace->find('old()')->rename('fresh');

        self::assertSame(['a.php'], $workspace->write($this->dir . '/out'));
        self::assertSame("<?php\nfresh(1);\n", file_get_contents($this->dir . '/out/a.php'));
        self::assertFileDoesNotExist($this->dir . '/out/b.php');
        self::assertSame("<?php\nold(1);\n", file_get_contents($this->dir . '/src/a.php'));

        self::assertSame(['a.php', 'b.php'], $workspace->write($this->dir . '/all', true));
        self::assertSame("<?php\nother();\n", file_get_contents($this->dir . '/all/b.php'));
    }

    public function testDiffIsUnified(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\na();\nb();\nc();\nd();\ne();\nold(1);\n"]);
        $workspace->find('old()')->rename('fresh');

        self::assertSame(
            "--- a/a.php\n+++ b/a.php\n@@ -4,4 +4,4 @@\n c();\n d();\n e();\n-old(1);\n+fresh(1);\n",
            $workspace->diff(),
        );
    }

    public function testFailedCommitKeepsChangeSetAndSnapshot(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\n\$a = compute(1);\n"]);
        $workspace->find('compute()')->text('compute(1');

        try {
            $workspace->commit();
            self::fail('Oczekiwano błędu syntax-after-edit.');
        } catch (EditError $error) {
            self::assertSame(EditErrorCode::SyntaxAfterEdit, $error->errorCode);
            self::assertCount(1, $error->edits);
        }
        self::assertCount(1, $workspace->changes());
        self::assertSame("<?php\n\$a = compute(1);\n", $workspace->content('a.php'));

        $workspace->reset();
        self::assertCount(0, $workspace->changes());
        self::assertSame([], $workspace->dump());
    }

    public function testDirectivesAsDataWithOpField(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nfunction sum(int \$a) {}\n"]);
        $workspace->find('function#sum/param[type=int]')->apply([
            ['op' => 'attr', 'key' => 'type', 'value' => 'float'],
            ['op' => 'rename', 'value' => 'x'],
        ]);

        self::assertSame(['a.php' => "<?php\nfunction sum(float \$x) {}\n"], $workspace->dump());
    }

    public function testReplaceWithClosureAndNativeNode(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nfunction sum(int \$a) { return iconv('a', 'b', \$a); }\n"]);
        $workspace->find('function#sum/param>@type')->replaceWith(new Identifier('float'));
        $workspace->find('iconv()')->replaceWith(
            static fn (Hit $hit): string => sprintf('convert(%s)', $hit->node->child('args', 2)?->text()),
        );

        self::assertSame(['a.php' => "<?php\nfunction sum(float \$a) { return convert(\$a); }\n"], $workspace->dump());
    }

    public function testQueryAfterCommitSeesNewSnapshot(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nfunction a() {}\n"]);
        $unmaterialized = $workspace->find('function#b');
        $workspace->find('function#a')->rename('b');

        self::assertCount(1, $workspace->find('function#a'), 'zapytanie przed commit() widzi kod sprzed zmian');
        $workspace->commit();
        self::assertCount(0, $workspace->find('function#a'));
        self::assertCount(1, $unmaterialized, 'selekcja niezmaterializowana wykonuje się na nowej migawce');
    }

    public function testDirectiveOnDirectoryIsNotApplicable(): void
    {
        $workspace = Octant::fromFiles(['src/a.php' => "<?php\n", 'notes.txt' => "x\n"]);

        foreach (['dir#src' => 'remove', '"notes.txt"' => 'unwrap'] as $selector => $method) {
            try {
                $workspace->find($selector)->$method();
                self::fail('Oczekiwano błędu not-applicable.');
            } catch (EditError $error) {
                self::assertSame(EditErrorCode::NotApplicable, $error->errorCode);
            }
        }
        $workspace->find('"notes.txt"')->text("y\n");
        self::assertSame(['notes.txt' => "y\n"], $workspace->dump());
    }
}
