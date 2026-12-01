<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Index\StubNode;
use Octant\Octant;
use Octant\Tests\Support\CaseFiles;
use Octant\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * Odsiew plików i indeks poziomu 1 (dokument 03, rozdziały 8.2 i 9): licznik sparsowanych plików,
 * unieważnianie wpisów, odporność na uszkodzony wpis, węzły odtworzone z indeksu.
 */
final class IndexTest extends TestCase
{
    private const FILES = [
        'src/UserFactory.php' => "<?php\nnamespace App;\nfinal class UserFactory {\n    public static function create(int \$id): User { return new User(\$id); }\n    public function plain(): void { log_call('plain'); }\n}\n",
        'src/User.php' => "<?php\nnamespace App;\nclass User {\n    public function __construct(private int \$id) {}\n    public function id(): int { return \$this->id; }\n}\n",
        'src/helpers.php' => "<?php\nfunction log_call(string \$name): void { echo sprintf('%s', \$name); }\n",
        'README.md' => "Opis\n",
    ];

    private string $root = '';
    private string $cache = '';

    protected function setUp(): void
    {
        $this->root = CaseFiles::directory(self::FILES);
        $this->cache = CaseFiles::temporaryDir('octant-index');
    }

    protected function tearDown(): void
    {
        CaseFiles::removeDir($this->root);
        CaseFiles::removeDir($this->cache);
    }

    private function open(?string $root = null): Workspace
    {
        return Octant::open($root ?? $this->root)->cache($this->cache);
    }

    public function testIndexIsOffByDefault(): void
    {
        $workspace = Octant::fromFiles(self::FILES);
        $workspace->find('class')->get();

        self::assertSame(0, $workspace->stats()->indexHits + $workspace->stats()->indexMisses);
        self::assertSame(3, $workspace->stats()->parsed);
    }

    public function testLiteralSelectorParsesOnlyFilesContainingTheLiteral(): void
    {
        $workspace = Octant::open($this->root);
        $names = $workspace->find('sprintf()')->pluck('file');

        self::assertSame(['src/helpers.php'], $names);
        self::assertSame(1, $workspace->stats()->parsed);

        $plain = Octant::open($this->root)->prefilter(false);
        self::assertSame($names, $plain->find('sprintf()')->pluck('file'));
        self::assertSame(3, $plain->stats()->parsed);
    }

    public function testLiteralIsSearchedWithoutAsciiCase(): void
    {
        $workspace = Octant::fromFiles(['a.php' => "<?php\nSPRINTF('x');\n", 'b.php' => "<?php\necho 1;\n"]);

        self::assertSame(['a.php'], $workspace->find('sprintf()')->pluck('file'));
        self::assertSame(1, $workspace->stats()->parsed);
    }

    public function testPathStepKeepsOtherFilesUnparsed(): void
    {
        $workspace = Octant::open($this->root);

        self::assertSame(['log_call'], $workspace->find('file#"helpers.php"//function')->pluck('name'));
        self::assertSame(1, $workspace->stats()->parsed);
    }

    public function testAlternativesAndNegationDoNotDropFiles(): void
    {
        $workspace = Octant::open($this->root);

        self::assertSame(['User', 'UserFactory'], $workspace->find('class:is(#UserFactory, #User)')->pluck('name'));
        self::assertSame(['User'], Octant::open($this->root)->find('class:not(#UserFactory)')->pluck('name'));
        self::assertSame(['User', 'UserFactory'], Octant::open($this->root)->find('class#r"^User"')->pluck('name'));
    }

    public function testIndexableSelectorOnWarmIndexParsesNoFile(): void
    {
        self::assertSame(3, $this->open()->buildIndex());

        $workspace = $this->open();
        $hits = $workspace->find('class.final#*Factory/method.static')->get();

        self::assertSame(0, $workspace->stats()->parsed);
        self::assertCount(1, $hits);
        self::assertInstanceOf(StubNode::class, $hits[0]->node);
        self::assertSame('create', $hits[0]->node->name());
        self::assertSame('App\UserFactory::create', $hits[0]->node->attr('fqn'));
        self::assertSame('public static function create(int $id): User { return new User($id); }', $hits[0]->text());
        self::assertSame(0, $workspace->stats()->parsed, 'tekst węzła powstaje z zakresu i treści pliku');
    }

    public function testNodeFromIndexBecomesTreeNodeOnDemand(): void
    {
        $this->open()->buildIndex();
        $workspace = $this->open();
        $hit = $workspace->find('method#create')->get()[0];
        self::assertSame(0, $workspace->stats()->parsed);

        self::assertInstanceOf(\PhpParser\Node\Stmt\ClassMethod::class, $hit->native());
        self::assertSame(1, $workspace->stats()->parsed, 'węzeł natywny wymaga sparsowania jednego pliku');
        self::assertSame('class', $hit->node->parent()?->kind());
        self::assertSame('body', $hit->node->role());
        self::assertSame(['id'], array_map(static fn ($node) => $node->name(), $hit->node->roleList('params')));

        // Ten sam obiekt stoi teraz w drzewie pliku: zapytanie wymagające drzewa zwraca go jako rodzica.
        $param = $workspace->find('method#create>param')->get()[0];
        self::assertSame($hit->node, $param->node->parent());
        self::assertSame(1, $workspace->stats()->parsed);
    }

    public function testDirectiveWorksOnNodesFromIndex(): void
    {
        $this->open()->buildIndex();
        $workspace = $this->open();
        $workspace->find('class#User/method#id')->rename('identifier');

        self::assertSame(
            ['src/User.php' => str_replace('function id()', 'function identifier()', self::FILES['src/User.php'])],
            $workspace->dump(),
        );
    }

    public function testCommitMakesTheIndexFollowTheNewSnapshot(): void
    {
        $this->open()->buildIndex();
        $workspace = $this->open();
        // Nowa nazwa ma tę samą długość: rozmiar i czas pliku w źródle się nie zmieniają.
        $workspace->find('class#User/method#id')->rename('xy');
        $workspace->commit();

        self::assertSame([], $workspace->find('class#User/method#id')->pluck('name'));
        self::assertSame(['xy'], $workspace->find('class#User/method#xy')->pluck('name'));
    }

    public function testChangedContentInvalidatesTheEntry(): void
    {
        $this->open()->buildIndex();
        // Ta sama długość i ta sama sekunda: zmianę rozpoznaje dopiero skrót treści.
        file_put_contents($this->root . '/src/User.php', str_replace('function id()', 'function no()', self::FILES['src/User.php']));

        $workspace = $this->open();
        self::assertSame(['__construct', 'no'], $workspace->find('class#User/method')->pluck('name'));
        self::assertSame(1, $workspace->stats()->parsed);
        self::assertSame(1, $workspace->stats()->indexMisses);

        $again = $this->open();
        self::assertSame(['__construct', 'no'], $again->find('class#User/method')->pluck('name'));
        self::assertSame(0, $again->stats()->parsed);
    }

    public function testChangedSizeInvalidatesTheEntry(): void
    {
        $this->open()->buildIndex();
        file_put_contents($this->root . '/src/User.php', str_replace('function id()', 'function identifier()', self::FILES['src/User.php']));

        self::assertSame(['__construct', 'identifier'], $this->open()->find('class#User/method')->pluck('name'));
    }

    public function testOldEntryIsTrustedByStampWithoutReadingContent(): void
    {
        $this->open()->buildIndex();
        // Plik starszy od wpisu o więcej niż sekundę: wystarcza rozmiar i czas (rozdział 9, zasada 1).
        foreach (array_keys(self::FILES) as $path) {
            touch($this->root . '/' . $path, time() - 3600);
        }
        $first = $this->open();
        self::assertSame(0, $first->buildIndex(), 'zmiana czasu pliku unieważnia znacznik, a skrót potwierdza treść bez parsowania');
        self::assertSame(3, $first->stats()->hashed);

        $workspace = $this->open();
        self::assertSame(['User', 'UserFactory'], $workspace->find('class')->pluck('name'));
        self::assertSame(0, $workspace->stats()->parsed);
        self::assertSame(3, $workspace->stats()->indexHits);
        self::assertSame(0, $workspace->stats()->hashed);
    }

    public function testLanguageVersionChangeInvalidatesTheEntry(): void
    {
        $root = CaseFiles::directory(['a.php' => "<?php\nclass A {}\n"]);
        try {
            self::assertSame(1, $this->open($root)->buildIndex());
            $same = $this->open($root);
            self::assertSame(['A'], $same->find('class')->pluck('name'));
            self::assertSame(0, $same->stats()->parsed);

            $older = $this->open($root)->language('php', '7.4');
            self::assertSame(['A'], $older->find('file[lang-version=7.4]//class')->pluck('name'));
            self::assertSame(1, $older->stats()->indexMisses);
            self::assertSame(1, $older->stats()->parsed);
        } finally {
            CaseFiles::removeDir($root);
        }
    }

    public function testDeletedFileLeavesNoHits(): void
    {
        $this->open()->buildIndex();
        unlink($this->root . '/src/User.php');

        $workspace = $this->open();
        self::assertSame(['UserFactory'], $workspace->find('class')->pluck('name'));
        self::assertSame(0, $workspace->stats()->parsed);
    }

    public function testCorruptedEntryIsRebuilt(): void
    {
        $this->open()->buildIndex();
        $entries = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cache, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $entries[] = (string) $file;
        }
        self::assertCount(3, $entries);
        file_put_contents($entries[0], 'a:1:{s:6:"format";');
        file_put_contents($entries[1], serialize(['format' => 1, 'path' => 'inny.php']));
        file_put_contents($entries[2], '');

        $workspace = $this->open();
        self::assertSame(['User', 'UserFactory'], $workspace->find('class')->pluck('name'));
        self::assertSame(3, $workspace->stats()->parsed);
        self::assertSame(3, $workspace->stats()->indexMisses);
        self::assertSame(0, $this->open()->buildIndex(), 'zapytanie zapisało wpisy od nowa');

        $again = $this->open();
        self::assertSame(['User', 'UserFactory'], $again->find('class')->pluck('name'));
        self::assertSame(0, $again->stats()->parsed);
    }

    public function testEntryWithBrokenDeclarationListFallsBackToParsing(): void
    {
        $this->open()->buildIndex();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cache, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $entry = unserialize((string) file_get_contents((string) $file));
            $entry['decls'] = 'nie lista';
            file_put_contents((string) $file, serialize($entry));
        }

        $workspace = $this->open();
        self::assertSame(['User', 'UserFactory'], $workspace->find('class')->pluck('name'));
        self::assertSame(2, $workspace->stats()->parsed, 'plik bez klasy odpada na zbiorze rodzajów z indeksu');
    }

    public function testTwoWorkspacesShareOneCacheDirectory(): void
    {
        $other = CaseFiles::directory(['src/User.php' => "<?php\nnamespace Other;\nclass Account {}\nclass Owner {}\n"]);
        try {
            $this->open()->buildIndex();
            $this->open($other)->buildIndex();

            // Ta sama ścieżka względna w obu korzeniach: wpis należy do tego, kto zapisał go ostatni.
            self::assertSame(['User', 'UserFactory'], $this->open()->find('class')->pluck('name'));
            self::assertSame(['Account', 'Owner'], $this->open($other)->find('class')->pluck('name'));
            self::assertSame(['User', 'UserFactory'], $this->open()->find('class')->pluck('name'));
        } finally {
            CaseFiles::removeDir($other);
        }
    }

    public function testInterleavedWorkspacesOnOneCacheDirectoryStayCorrect(): void
    {
        $first = $this->open();
        $second = $this->open();
        self::assertSame(['create', 'plain'], $first->find('class#UserFactory/method')->pluck('name'));
        self::assertSame(['__construct', 'id'], $second->find('class#User/method')->pluck('name'));
        self::assertSame(['__construct', 'id'], $first->find('class#User/method')->pluck('name'));
        self::assertSame(['create', 'plain'], $second->find('class#UserFactory/method')->pluck('name'));
    }

    public function testBuildIndexRequiresCacheDirectory(): void
    {
        $this->expectException(\LogicException::class);
        Octant::open($this->root)->buildIndex();
    }

    public function testEveryNodeNameOccursInFileContent(): void
    {
        // Podstawa odsiewu po literałach: każdy ciąg znaków identyfikatora w nazwie węzła kodu
        // występuje w treści pliku, z dokładnością do wielkości liter ASCII.
        $workspace = Octant::open(CaseFiles::DIR . 'fixtures/shop')->prefilter(false);
        $checked = 0;
        foreach ($workspace->find('*')->get() as $hit) {
            $node = $hit->node;
            if ($node->file === null || $node->file === $node || $node->kind === 'line') {
                continue;
            }
            foreach ([$node->name, $node->shortName, $node->fullName] as $name) {
                preg_match_all('/[A-Za-z0-9_\x80-\xff]+/', (string) $name, $matches);
                foreach ($matches[0] as $run) {
                    self::assertNotFalse(stripos($node->file->content(), $run), sprintf('%s "%s" w %s', $node->kind, $name, $hit->file));
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(100, $checked);
    }
}
