<?php

declare(strict_types=1);

namespace Octant\Workspace;

use Octant\Index\Indexer;
use Octant\Index\StubNode;
use Octant\Language\Language;
use Octant\Range;
use Octant\Tree\TreeNode;
use Octant\Attr;
use Octant\Schema\Names;

/**
 * Węzeł pliku. Treść, język, wersję i węzły kodu ustala przy pierwszym użyciu
 * (dokument 03, rozdział 3.1: otwarcie obszaru roboczego nie czyta plików).
 */
final class FileNode extends TreeNode implements FileInfo
{
    public const LINES = 'lines';

    public ?string $lang = null;
    public ?Language $language = null;
    public ?string $langVersion = null;
    public ?string $langVersionMax = null;
    /** @var list<string> błędy składni; niepuste, gdy plik nie ma węzłów kodu z powodu błędu */
    public array $parseErrors = [];
    public bool $reparsed = false;

    /** @var ?array<string, mixed> ważny wpis indeksu poziomu 1; ustawia go drzewo obszaru roboczego */
    public ?array $entry = null;
    public bool $entryLoaded = false;

    /** @var ?list<StubNode> węzły wszystkich deklaracji pliku odtworzone z indeksu, w kolejności wierszy wpisu */
    private ?array $stubs = null;
    /** @var list<StubNode> */
    private array $stubRoots = [];
    private ?string $content = null;
    private bool $languageResolved = false;
    private bool $parsed = false;
    private ?Range $fileRange = null;
    /** @var ?list<LineNode> */
    private ?array $lines = null;

    public function __construct(
        public readonly string $path,
        private readonly WorkspaceTree $tree,
    ) {
        $name = basename($path);
        $dir = dirname($path);
        parent::__construct(
            'file',
            $name,
            str_starts_with($name, '.') ? ['hidden' => true] : [],
            [
                'path' => $path,
                'dir' => $dir === '.' ? '' : $dir,
                'depth' => substr_count($path, '/') + 1,
                'ext' => self::ext($name),
            ],
            new Range(0, 0, 1, 1, 1, 1),
        );
        $this->fullName = $path;
        $this->file = $this;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Drzewo migawki, do której należy plik; po zatwierdzeniu zmian obszar roboczy ma nowe drzewo.
     */
    public function tree(): WorkspaceTree
    {
        return $this->tree;
    }

    public function fileName(): string
    {
        return (string) $this->name;
    }

    public function extension(): string
    {
        return $this->attrs['ext'];
    }

    public function content(): string
    {
        return $this->content ??= $this->tree->source->read($this->path);
    }

    public function text(): string
    {
        return $this->content();
    }

    /**
     * Ustala język i wersję pliku; wynik jest potrzebny atrybutom `lang` i `lang-version`.
     */
    public function resolveLanguage(): void
    {
        if (!$this->languageResolved) {
            $this->languageResolved = true;
            $this->tree->assignLanguage($this);
        }
    }

    public function roleLists(): array
    {
        if (!$this->parsed) {
            $this->parsed = true;
            $this->resolveLanguage();
            if ($this->language !== null) {
                $this->tree->parseInto($this);
                $this->graftStubs();
            }
        }

        return $this->roles;
    }

    public function isParsed(): bool
    {
        return $this->parsed;
    }

    /**
     * Zwalnia drzewo i treść pliku sparsowanego wyłącznie po to, żeby zbudować wpis indeksu.
     * Nie wolno jej wywołać na pliku, którego węzły dostał użytkownik.
     *
     * @internal
     */
    public function release(): void
    {
        if ($this->stubs !== null) {
            return;
        }
        $this->roles = [];
        $this->parsed = false;
        $this->content = null;
        $this->lines = null;
        $this->fileRange = null;
    }

    /**
     * Deklaracje najwyższego poziomu odtworzone z wpisu indeksu, bez parsowania pliku; null, gdy pliku
     * nie da się obsłużyć z indeksu (brak ważnego wpisu albo wpis bez listy deklaracji).
     *
     * @return ?list<StubNode>
     */
    public function stubRoots(): ?array
    {
        if ($this->stubs !== null) {
            return $this->stubRoots;
        }
        $packed = $this->tree->indexEntry($this)['decls'] ?? null;
        if (!is_string($packed) || $this->parsed) {
            return null;
        }
        $rows = @unserialize($packed, ['allowed_classes' => false]);
        if (!is_array($rows)) {
            return null;
        }
        $this->stubs = [];
        foreach ($rows as $row) {
            $stub = new StubNode($this, $row);
            $this->stubs[] = $stub;
            if ($row[7] < 0) {
                $this->stubRoots[] = $stub;
            } else {
                $this->stubs[$row[7]]->stubChildren[] = $stub;
            }
        }

        return $this->stubRoots;
    }

    /**
     * Wstawia węzły odtworzone z indeksu do drzewa sparsowanego pliku, każdy w miejsce węzła
     * o tym samym numerze w kolejności deklaracji.
     */
    private function graftStubs(): void
    {
        if ($this->stubs === null) {
            return;
        }
        $real = Indexer::declarations($this->roles);
        if (count($real) !== count($this->stubs)) {
            throw new \RuntimeException(sprintf(
                'Wpis indeksu pliku "%s" nie odpowiada jego treści (%d deklaracji we wpisie, %d w pliku); usuń katalog pamięci podręcznej.',
                $this->path,
                count($this->stubs),
                count($real),
            ));
        }
        foreach ($real as $position => $node) {
            $this->stubs[$position]->graft($node);
        }
        $this->stubRoots = [];
    }

    public function roleList(string $role): array
    {
        return $role === self::LINES ? $this->lines() : parent::roleList($role);
    }

    /**
     * @return list<LineNode>
     */
    public function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }
        $this->lines = [];
        $content = $this->content();
        $length = strlen($content);
        $offset = 0;
        $number = 1;
        while ($offset < $length) {
            $eol = strpos($content, "\n", $offset);
            $end = $eol === false ? $length : $eol;
            $textEnd = ($end > $offset && $content[$end - 1] === "\r" && $eol !== false) ? $end - 1 : $end;
            $line = new LineNode('line', null, [], [], new Range($offset, $textEnd, $number, 1, $number, $textEnd - $offset + 1));
            $line->file = $this;
            $line->parent = $this;
            $line->role = self::LINES;
            $line->index = $number - 1;
            $this->lines[] = $line;
            $offset = $end + 1;
            $number++;
        }

        return $this->lines;
    }

    public function range(): Range
    {
        if ($this->fileRange === null) {
            $content = $this->content();
            $lines = max(1, $this->lineCount());
            $lastStart = strrpos(rtrim($content, "\n"), "\n");
            $this->fileRange = new Range(0, strlen($content), 1, 1, $lines, strlen($content) - ($lastStart === false ? 0 : $lastStart + 1) + 1);
        }

        return $this->fileRange;
    }

    public function attr(Attr|string $key): mixed
    {
        $key = Names::of($key);
        switch ($key) {
            case 'size':
                return $this->content !== null ? strlen($this->content) : $this->tree->source->size($this->path);
            case 'mtime':
                return $this->tree->mtime($this->path);
            case 'ctime':
                return $this->tree->source->ctime($this->path);
            case 'lines':
                return $this->lineCount();
            case 'line':
                return 1;
            case 'lang':
                $this->resolveLanguage();

                return $this->lang;
            case 'lang-version':
                $this->resolveLanguage();

                return $this->langVersion;
            case 'lang-version-max':
                $this->resolveLanguage();

                return $this->langVersionMax;
            case 'encoding':
                return mb_check_encoding($this->content(), 'UTF-8') ? 'utf-8' : 'binary';
            default:
                return parent::attr($key);
        }
    }

    public function flags(): array
    {
        return array_keys($this->flagSet());
    }

    /**
     * Flagi `executable` i `generated` wymagają odczytu pliku, więc powstają dopiero na żądanie.
     *
     * @return array<string, true>
     */
    public function flagSet(): array
    {
        $flags = $this->flags;
        if ($this->tree->source->executable($this->path)) {
            $flags['executable'] = true;
        }
        if (str_contains(substr($this->content(), 0, 2048), '@generated')) {
            $flags['generated'] = true;
        }

        return $flags;
    }

    /**
     * Liczba znaków końca linii, powiększona o 1, gdy po ostatnim jest treść (dokument 02, rozdział 2.6).
     */
    private function lineCount(): int
    {
        $content = $this->content();
        $count = substr_count($content, "\n");

        return ($content !== '' && !str_ends_with($content, "\n")) ? $count + 1 : $count;
    }

    private static function ext(string $name): string
    {
        $dot = strrpos($name, '.');

        return ($dot === false || $dot === 0) ? '' : substr($name, $dot + 1);
    }
}
