<?php

declare(strict_types=1);

namespace Octant\Workspace;

use Octant\Index\FileIndex;
use Octant\Index\Indexer;
use Octant\Language\Language;
use Octant\Language\ProjectContext;
use Octant\Language\VersionSpan;
use Octant\Match\Glob;
use Octant\Octant;
use Octant\Range;
use Octant\Semantic\SymbolSource;
use Octant\Semantic\SymbolTable;
use Octant\Stats;
use Octant\Tree\TreeNode;

/**
 * Drzewo `dir`/`file` jednej migawki obszaru roboczego oraz usługi, z których korzystają
 * węzły plików: odczyt, język i wersja, parsowanie.
 */
final class WorkspaceTree
{
    public const ROOT_KIND = 'workspace';

    private ?TreeNode $root = null;
    private ProjectContext $context;
    public readonly Stats $stats;
    /** @var array<string, FileNode> */
    private array $files = [];
    private ?SymbolTable $symbols = null;

    /**
     * @param array<string, Language>                                $languages
     * @param list<array{lang: string, version: string, paths: ?string}> $versions nadpisania wersji; `paths` to glob albo null
     * @param array<string, float>                                   $mtimes    nadpisane czasy modyfikacji
     * @param list<string>                                           $includes
     * @param list<string>                                           $excludes
     */
    public function __construct(
        public readonly FileSource $source,
        private readonly array $languages,
        private readonly array $versions,
        private readonly array $mtimes,
        private readonly array $includes,
        private readonly array $excludes,
        public readonly bool $prefilter = false,
        public readonly ?FileIndex $index = null,
        ?Stats $stats = null,
    ) {
        $this->stats = $stats ?? new Stats();
        $this->context = new ProjectContext($source);
    }

    public function root(): TreeNode
    {
        return $this->root ??= $this->build();
    }

    public function file(string $path): ?FileNode
    {
        $this->root();

        return $this->files[$path] ?? null;
    }

    public function mtime(string $path): float
    {
        return $this->mtimes[$path] ?? $this->source->mtime($path);
    }

    public function assignLanguage(FileNode $file): void
    {
        foreach ($this->languages as $language) {
            if (!$language->detect($file)) {
                continue;
            }
            $span = $this->overriddenVersion($language->id(), $file->path)
                ?? $language->resolveVersion($file, $this->context)
                ?? VersionSpan::exact($language->versions()->max);
            $file->language = $language;
            $file->lang = $language->id();
            $file->langVersion = $span->min;
            $file->langVersionMax = $span->max;

            return;
        }
    }

    public function parseInto(FileNode $file): void
    {
        $language = $file->language;
        if ($language === null || $file->langVersion === null || $file->langVersionMax === null) {
            return;
        }
        $result = $language->parse($file, new VersionSpan($file->langVersion, $file->langVersionMax));
        $this->stats->parsed++;
        $file->parseErrors = $result->errors;
        $file->reparsed = $result->reparsed;
        foreach ($result->roles as $role => $nodes) {
            foreach ($nodes as $node) {
                $file->append($role, $node);
            }
        }
        if ($this->index !== null && $this->indexEntry($file) === null) {
            $this->storeEntry($file);
        }
    }

    /**
     * Ważny wpis indeksu pliku albo null (dokument 03, rozdział 9, zasada 1). Wpis jest ważny, gdy
     * zgadza się język, wersja języka, wersja biblioteki i wtyczki oraz treść pliku. Treść potwierdza
     * znacznik rozmiaru i czasu, o ile plik jest starszy od wpisu o więcej niż sekundę; inaczej skrót.
     *
     * @return ?array<string, mixed>
     */
    public function indexEntry(FileNode $file): ?array
    {
        if ($this->index === null) {
            return null;
        }
        if ($file->entryLoaded) {
            return $file->entry;
        }
        $file->entryLoaded = true;
        $file->resolveLanguage();
        if ($file->language === null) {
            return null;
        }
        $entry = $this->index->load($file->path);
        if ($entry !== null) {
            $entry = $this->validated($file, $entry);
        }
        if ($entry === null) {
            $this->stats->indexMisses++;

            return null;
        }
        $this->stats->indexHits++;
        $file->parseErrors = $entry['errors'];
        $file->reparsed = $entry['reparsed'];

        return $file->entry = $entry;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return ?array<string, mixed> wpis ważny dla bieżącej treści pliku albo null
     */
    private function validated(FileNode $file, array $entry): ?array
    {
        foreach ($this->entryKey($file) as $key => $value) {
            if (($entry[$key] ?? null) !== $value) {
                return null;
            }
        }
        foreach (['stamp', 'mtime', 'written', 'hash', 'errors', 'reparsed', 'kinds', 'flags', 'names', 'decls'] as $key) {
            if (!array_key_exists($key, $entry)) {
                return null;
            }
        }
        $stamp = $this->source->stamp($file->path);
        if ($stamp !== null && $stamp === $entry['stamp'] && $entry['mtime'] + 1 < $entry['written']) {
            return $entry;
        }
        if (hash('xxh128', $file->content()) !== $entry['hash']) {
            return null;
        }
        $this->stats->hashed++;
        if ($stamp !== null) {
            // Treść potwierdzona skrótem: nowy znacznik pozwala następnym razem nie czytać pliku.
            $entry['stamp'] = $stamp;
            $entry['mtime'] = (int) $this->source->mtime($file->path);
            $entry['written'] = time();
            $this->index?->store($file->path, $entry);
        }

        return $entry;
    }

    /**
     * @return array<string, string>
     */
    private function entryKey(FileNode $file): array
    {
        return [
            'library' => Octant::VERSION,
            'lang' => (string) $file->lang,
            'plugin' => (string) $file->language?->fingerprint(),
            'min' => (string) $file->langVersion,
            'max' => (string) $file->langVersionMax,
        ];
    }

    private function storeEntry(FileNode $file): void
    {
        if ($this->index === null) {
            return;
        }
        $entry = $this->entryKey($file) + Indexer::build($file->roles) + [
            'stamp' => $this->source->stamp($file->path),
            'mtime' => (int) $this->source->mtime($file->path),
            'written' => time(),
            'hash' => hash('xxh128', $file->content()),
            'errors' => $file->parseErrors,
            'reparsed' => $file->reparsed,
        ];
        $this->index->store($file->path, $entry);
        $file->entry = $entry;
        $file->entryLoaded = true;
    }

    /**
     * Tablica symboli migawki (dokument 03, rozdział 7.1); powstaje przy pierwszym użyciu z plików
     * obszaru roboczego po `include()` i `exclude()`.
     */
    public function symbols(): SymbolTable
    {
        if ($this->symbols !== null) {
            return $this->symbols;
        }
        $this->root();
        $facts = [];
        $sources = [];
        foreach ($this->files as $path => $file) {
            $file->resolveLanguage();
            $language = $file->language;
            if (!$language instanceof SymbolSource) {
                continue;
            }
            $rows = $this->fileSymbols($file, $language);
            if ($rows !== null) {
                $facts[$path] = $rows;
                $sources[$path] = $language;
            }
        }

        return $this->symbols = new SymbolTable($facts, $sources, fn (string $path): string => (string) $this->file($path)?->content());
    }

    /**
     * Tablica symboli tej migawki z podmienioną treścią podanych plików; null, gdy któraś treść
     * nie daje się odczytać (błąd składni albo nazw). Służy kontroli `renameSymbol()`.
     *
     * @param array<string, string> $contents
     */
    public function symbolsWith(array $contents): ?SymbolTable
    {
        $table = $this->symbols();
        $facts = $table->facts();
        foreach ($contents as $path => $content) {
            $file = $this->file($path);
            $language = $file?->language;
            if ($file === null || !$language instanceof SymbolSource || !isset($facts[$path])) {
                continue;
            }
            $rows = $this->readSymbols($file, $language, $content);
            if ($rows === null) {
                return null;
            }
            $facts[$path] = $rows;
        }

        return new SymbolTable($facts, $table->sources());
    }

    /** Liczba odwołań do deklaracji symbolu albo null, gdy węzeł nie jest deklaracją symbolu. */
    public function refsOf(TreeNode $node): ?int
    {
        $path = $node->file?->path;
        if ($path === null || $node === $node->file) {
            return null;
        }
        $table = $this->symbols();
        $key = $table->keyOf($path, $node->range()->startByte, $node->kind);

        return $table->isSymbol($key) ? $table->refs((string) $key) : null;
    }

    /**
     * Wiersze symboli pliku z indeksu poziomu 2 albo z wtyczki. Wpis indeksu jest ważny dla treści
     * pliku, więc zmiana innego pliku go nie unieważnia (dokument 03, rozdział 7.1).
     *
     * @return ?array<string, mixed>
     */
    private function fileSymbols(FileNode $file, SymbolSource $language): ?array
    {
        if ($this->index === null) {
            return $this->readSymbols($file, $language, $file->content());
        }
        // Osobny wpis obok wpisu poziomu 1: klucz nie jest ścieżką żadnego pliku źródłowego.
        $name = "symbols\0" . $file->path;
        $key = $this->entryKey($file);
        $entry = $this->index->load($name);
        $stamp = $this->source->stamp($file->path);
        if ($entry !== null && array_key_exists('symbols', $entry) && array_intersect_key($entry, $key) === $key) {
            $fresh = $stamp !== null && $stamp === ($entry['stamp'] ?? null) && ($entry['mtime'] ?? 0) + 1 < ($entry['written'] ?? 0);
            if ($fresh || hash('xxh128', $file->content()) === ($entry['hash'] ?? null)) {
                $this->stats->symbolsCached++;

                return $entry['symbols'];
            }
        }
        $rows = $this->readSymbols($file, $language, $file->content());
        $this->index->store($name, $key + [
            'stamp' => $stamp,
            'mtime' => (int) $this->source->mtime($file->path),
            'written' => time(),
            'hash' => hash('xxh128', $file->content()),
            'symbols' => $rows,
        ]);

        return $rows;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function readSymbols(FileNode $file, SymbolSource $language, string $content): ?array
    {
        $this->stats->symbolsParsed++;
        foreach (array_unique([(string) $file->langVersion, (string) $file->langVersionMax]) as $version) {
            $rows = $language->symbols($file->path, $content, $version);
            if ($rows !== null) {
                return $rows;
            }
        }

        return null;
    }

    /**
     * Nadpisanie na glob ścieżek stoi przed nadpisaniem na cały obszar roboczy (dokument 03, rozdział 6.3).
     */
    private function overriddenVersion(string $lang, string $path): ?VersionSpan
    {
        $general = null;
        foreach ($this->versions as $override) {
            if ($override['lang'] !== $lang) {
                continue;
            }
            if ($override['paths'] === null) {
                $general = $override['version'];
            } elseif (Glob::matchesPath($override['paths'], $path)) {
                return VersionSpan::exact($override['version']);
            }
        }

        return $general === null ? null : VersionSpan::exact($general);
    }

    private function build(): TreeNode
    {
        $root = new TreeNode(self::ROOT_KIND, null, [], [], new Range(0, 0, 0, 0, 0, 0));
        $files = array_values(array_filter($this->source->files(), $this->included(...)));
        $filtered = $this->includes !== [] || $this->excludes !== [];

        /** @var array<string, array<string, true>> $entries katalog → nazwy wpisów */
        $entries = ['' => []];
        $isDir = [];
        $addDir = static function (string $dir) use (&$entries, &$isDir): void {
            while ($dir !== '' && !isset($isDir[$dir])) {
                $isDir[$dir] = true;
                $entries[$dir] ??= [];
                $parent = dirname($dir);
                $parent = $parent === '.' ? '' : $parent;
                $entries[$parent][basename($dir)] = true;
                $dir = $parent;
            }
        };
        if (!$filtered) {
            foreach ($this->source->dirs() as $dir) {
                $addDir($dir);
            }
        }
        foreach ($files as $path) {
            $dir = dirname($path);
            $dir = $dir === '.' ? '' : $dir;
            $addDir($dir);
            $entries[$dir][basename($path)] = true;
        }
        $this->attach($root, '', $entries, $isDir);

        return $root;
    }

    /**
     * @param array<string, array<string, true>> $entries
     * @param array<string, true>                $isDir
     */
    private function attach(TreeNode $parent, string $dir, array $entries, array $isDir): void
    {
        $names = array_map(strval(...), array_keys($entries[$dir]));
        // Kolejność dokumentu: segmenty ścieżki bajt po bajcie (dokument 02, rozdział 3.8).
        usort($names, strcmp(...));
        foreach ($names as $name) {
            $path = $dir === '' ? $name : $dir . '/' . $name;
            if (isset($isDir[$path])) {
                $node = new DirNode($path);
                $parent->append(DirNode::ENTRIES, $node);
                $this->attach($node, $path, $entries, $isDir);
            } else {
                $parent->append(DirNode::ENTRIES, $this->files[$path] = new FileNode($path, $this));
            }
        }
    }

    private function included(string $path): bool
    {
        foreach ($this->excludes as $glob) {
            if (Glob::matchesPath($glob, $path)) {
                return false;
            }
        }
        if ($this->includes === []) {
            return true;
        }
        foreach ($this->includes as $glob) {
            if (Glob::matchesPath($glob, $path)) {
                return true;
            }
        }

        return false;
    }
}
