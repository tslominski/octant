<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Octant;
use Octant\Tests\Support\CaseFiles;
use Octant\Tests\Support\SemanticCases;
use Octant\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Poziom S2 a tryby obszaru roboczego (dokument 03, rozdziały 7.1 i 9): wynik bez odsiewu, z odsiewem,
 * z zimnym i z ciepłym indeksem jest ten sam; wpis indeksu poziomu 2 zależy tylko od treści swojego pliku.
 */
final class SemanticIndexTest extends TestCase
{
    private const FILES = [
        'src/Model.php' => "<?php\nnamespace App;\nabstract class Model {\n    public function save(): void { \$this->touch(); }\n    private function touch(): void {}\n}\n",
        'src/User.php' => "<?php\nnamespace App;\nclass User extends Model {\n    private function dead(): void {}\n}\n",
        'src/main.php' => "<?php\nuse App\\User;\n\$user = new User();\n",
    ];

    private string $root = '';
    private string $cache = '';

    protected function setUp(): void
    {
        $this->root = CaseFiles::directory(self::FILES);
        $this->cache = CaseFiles::temporaryDir('octant-symbols');
    }

    protected function tearDown(): void
    {
        CaseFiles::removeDir($this->root);
        CaseFiles::removeDir($this->cache);
    }

    private function open(): Workspace
    {
        return Octant::open($this->root)->cache($this->cache);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        yield from SemanticCases::all();
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $config
     */
    #[DataProvider('cases')]
    public function testCaseGivesTheSameResultInEveryMode(array $case, array $config): void
    {
        $plain = SemanticCases::run($case, $config, static fn (Workspace $workspace) => $workspace->prefilter(false));
        $cache = $this->cache . '/case';
        $modes = [
            'odsiew' => null,
            'indeks zimny' => static fn (Workspace $workspace) => $workspace->cache($cache),
            // Drugi przebieg na tym samym katalogu: wpisy plików wejściowych już istnieją.
            'indeks ciepły' => static fn (Workspace $workspace) => $workspace->cache($cache),
        ];
        foreach ($modes as $mode => $setup) {
            self::assertSame($plain, SemanticCases::run($case, $config, $setup), sprintf('tryb: %s', $mode));
        }
    }

    public function testWarmIndexGivesSymbolsWithoutParsingForThem(): void
    {
        $cold = $this->open();
        self::assertSame(['save', 'dead'], $cold->find('method:unused')->pluck('name'));
        self::assertSame(3, $cold->stats()->symbolsParsed);
        self::assertSame(0, $cold->stats()->symbolsCached);

        $warm = $this->open();
        self::assertSame(['save', 'dead'], $warm->find('method:unused')->pluck('name'));
        self::assertSame(0, $warm->stats()->symbolsParsed);
        self::assertSame(3, $warm->stats()->symbolsCached);
    }

    public function testChangedFileInvalidatesOnlyItsOwnEntry(): void
    {
        $this->open()->find('class:unused')->get();
        // Ta sama długość: zmianę rozpoznaje skrót treści.
        file_put_contents($this->root . '/src/main.php', "<?php\nuse App\\User;\n\$user = 'x' . 'User';\n");

        $workspace = $this->open();
        self::assertSame(['User'], $workspace->find('class:unused')->pluck('name'));
        self::assertSame(1, $workspace->stats()->symbolsParsed);
        self::assertSame(2, $workspace->stats()->symbolsCached);
    }

    public function testWithoutCacheEveryFileIsReadOncePerSnapshot(): void
    {
        $workspace = Octant::open($this->root);
        $workspace->find('class:subtype-of(Model)')->get();
        $workspace->find('method[refs=0]')->get();

        self::assertSame(3, $workspace->stats()->symbolsParsed);
        self::assertSame(0, $workspace->stats()->symbolsCached);
    }

    public function testSemanticSelectorDoesNotRunOnDeclarationListOrLiteralPrefilter(): void
    {
        $this->open()->buildIndex();
        $workspace = $this->open();
        // Bez poziomu S2 ten selektor wykonałby się na liście deklaracji z indeksu poziomu 1.
        self::assertSame(['User'], $workspace->find('class#User:subtype-of(Model)')->pluck('name'));
        self::assertSame(0, $workspace->stats()->indexOnly);
    }

    public function testCommitMovesTheTableToTheNewSnapshot(): void
    {
        $workspace = $this->open();
        $workspace->find('class#User')->renameSymbol('Customer');
        $workspace->commit();

        self::assertSame(['Customer'], $workspace->find('class:subtype-of(Model)')->pluck('name'));
        self::assertSame([1], $workspace->find('class#Customer')->pluck('refs'));
        self::assertStringContainsString('new Customer()', $workspace->content('src/main.php'));
    }
}
