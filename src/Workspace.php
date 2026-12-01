<?php

declare(strict_types=1);

namespace Octant;

use Octant\Build\Fragment;
use Octant\Edit\ChangeSet;
use Octant\Edit\CommitReport;
use Octant\Edit\Directive;
use Octant\Edit\EditBatch;
use Octant\Edit\EditError;
use Octant\Edit\EditMerger;
use Octant\Edit\SourceText;
use Octant\Edit\Template;
use Octant\Edit\TextEdit;
use Octant\Edit\TreeMutator;
use Octant\Edit\UnifiedDiff;
use Octant\Index\FileIndex;
use Octant\Language\Language;
use Octant\Language\LanguageRegistry;
use Octant\Match\Matcher;
use Octant\Rules\ReportEntry;
use Octant\Rules\RuleError;
use Octant\Rules\RuleReport;
use Octant\Rules\RuleSet;
use Octant\Schema\SchemaSet;
use Octant\Semantic\RenameFailure;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Value;
use Octant\Selector\SelectorCompiler;
use Octant\Selector\SelectorError;
use Octant\Tree\TreeNode;
use Octant\Workspace\DirectorySource;
use Octant\Workspace\FileNode;
use Octant\Workspace\FileSource;
use Octant\Workspace\SnapshotSource;
use Octant\Workspace\WorkspaceTree;
use Octant\Edit\EditErrorCode;
use Octant\Edit\Op;

/**
 * Obszar roboczy: korzeń, filtry plików, wtyczki, wersje języków (dokument 03, rozdziały 2 i 3.1).
 *
 * Metody rodzajów (`class()`, `method()`, `enumCase()`) obsługuje `__call`; na obszarze roboczym
 * przeszukują cały zakres, jak pierwszy krok selektora.
 *
 * @method Selection class(?string $name = null)
 * @method Selection interface(?string $name = null)
 * @method Selection trait(?string $name = null)
 * @method Selection enum(?string $name = null)
 * @method Selection function(?string $name = null)
 * @method Selection method(?string $name = null)
 * @method Selection namespace(?string $name = null)
 * @method Selection file(?string $name = null)
 * @method Selection dir(?string $name = null)
 * @method Selection call(?string $name = null)
 * @method Selection variable(?string $name = null)
 */
final class Workspace
{
    /** @var array<string, Language> */
    private array $languages;
    /** @var list<array{lang: string, version: string, paths: ?string}> */
    private array $versions = [];
    /** @var list<string> */
    private array $includes = [];
    /** @var list<string> */
    private array $excludes = [];
    /** @var array<string, float> */
    private array $mtimes = [];
    private ?\DateTimeZone $timezone = null;
    private ?float $now = null;
    private bool $strict = false;
    /** @var array<string, array{\Closure, list<string>, int}> funkcja testu, typy argumentów, liczba opcjonalnych */
    private array $pseudos = [];
    /** @var array<string, string> */
    private array $aliases = [];

    private bool $prefilter = true;
    private ?FileIndex $index = null;
    private Stats $stats;

    private ?WorkspaceTree $tree = null;
    private ?SelectorCompiler $compiler = null;
    /** @var ?array<string, SelectorList> */
    private ?array $aliasTrees = null;

    /** Bieżąca migawka: treść plików po zatwierdzonych zmianach (dokument 03, rozdział 4.3). */
    private SnapshotSource $source;
    private ChangeSet $changes;

    public function __construct(FileSource $source)
    {
        $this->source = new SnapshotSource($source);
        $this->changes = new ChangeSet();
        $this->languages = LanguageRegistry::create();
        $this->stats = new Stats();
    }

    /**
     * Katalog pamięci podręcznej z indeksem poziomu 1 (dokument 03, rozdziały 3.1 i 9); null wyłącza
     * indeks. Indeks jest domyślnie wyłączony.
     */
    public function cache(?string $directory): self
    {
        $this->index = $directory === null ? null : new FileIndex(rtrim($directory, '/'));
        $this->tree = null;

        return $this;
    }

    /**
     * Odsiew plików przed parsowaniem (dokument 03, rozdział 8.2): po ścieżce, języku, literałach
     * nazw i zbiorach z indeksu. Domyślnie włączony; wyłączenie służy pomiarom i testom równoważności.
     */
    public function prefilter(bool $enabled = true): self
    {
        $this->prefilter = $enabled;
        $this->tree = null;

        return $this;
    }

    /**
     * Uzupełnia indeks poziomu 1: parsuje pliki bez ważnego wpisu i zapisuje ich wpisy. Drzewa
     * sparsowanych plików nie zostają w pamięci obszaru roboczego.
     *
     * @return int liczba sparsowanych plików
     */
    public function buildIndex(): int
    {
        if ($this->index === null) {
            throw new \LogicException('Indeks jest wyłączony; ustaw katalog metodą cache().');
        }
        // Osobne drzewo: węzły plików sparsowanych tylko dla indeksu nie obciążają bieżącej migawki.
        $tree = $this->newTree($this->source);
        $before = $this->stats->parsed;
        $pending = [$tree->root()];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof FileNode) {
                if ($tree->indexEntry($node) === null) {
                    $node->roleLists();
                    $node->release();
                }
                continue;
            }
            foreach ($node->roles as $list) {
                foreach ($list as $child) {
                    $pending[] = $child;
                }
            }
        }

        return $this->stats->parsed - $before;
    }

    /**
     * Liczniki sparsowanych i pominiętych plików oraz użycia indeksu od otwarcia obszaru roboczego
     * albo od ostatniego `Stats::reset()`.
     */
    public function stats(): Stats
    {
        return $this->stats;
    }

    public function include(string ...$globs): self
    {
        $this->includes = [...$this->includes, ...array_values($globs)];
        $this->tree = null;

        return $this;
    }

    public function exclude(string ...$globs): self
    {
        $this->excludes = [...$this->excludes, ...array_values($globs)];
        $this->tree = null;

        return $this;
    }

    /**
     * Nadpisuje wykrytą wersję języka dla całego obszaru roboczego albo dla ścieżek pasujących
     * do globa (dokument 03, rozdział 6.3, punkty 1 i 2).
     */
    public function language(string $id, string $version, ?string $paths = null): self
    {
        $this->versions[] = ['lang' => $id, 'version' => $version, 'paths' => $paths];
        $this->tree = null;

        return $this;
    }

    public function plugin(Language $language): self
    {
        $this->languages[$language->id()] = $language;
        $this->tree = null;
        $this->compiler = null;

        return $this;
    }

    /**
     * Strefa dat zapisanych w selektorze bez strefy (dokument 02, rozdział 3.4).
     */
    public function timezone(string|\DateTimeZone $timezone): self
    {
        $this->timezone = is_string($timezone) ? new \DateTimeZone($timezone) : $timezone;

        return $this;
    }

    /**
     * Chwila uruchomienia zapytania dla dat względnych; domyślnie bieżący czas w chwili zapytania.
     */
    public function now(string|\DateTimeInterface $now): self
    {
        $this->now = (float) (is_string($now) ? new \DateTimeImmutable($now) : $now)->format('U.u');

        return $this;
    }

    /**
     * Czasy modyfikacji używane zamiast odczytu z systemu plików.
     *
     * @param array<string, string|\DateTimeInterface> $mtimes ścieżka względna → chwila
     */
    public function mtimes(array $mtimes): self
    {
        foreach ($mtimes as $path => $time) {
            $this->mtimes[(string) $path] = (float) (is_string($time) ? new \DateTimeImmutable($time) : $time)->format('U.u');
        }
        $this->tree = null;

        return $this;
    }

    /**
     * Tryb ścisły: rodzaj albo flaga niedostępna w języku lub wersji pliku z kontekstu jest błędem.
     */
    public function strict(bool $strict = true): self
    {
        $this->strict = $strict;

        return $this;
    }

    /**
     * Pseudoklasa użytkownika (dokument 03, rozdział 6.4). Funkcja dostaje węzeł i argumenty jako napisy.
     *
     * @param \Closure(Node, string...): bool $test
     * @param list<string>                    $types    typy argumentów z PseudoDecl::USER_TYPES
     * @param int                             $optional liczba argumentów opcjonalnych, liczona od końca
     */
    public function pseudo(string $name, \Closure $test, array $types = [], int $optional = 0): self
    {
        $this->pseudos[$name] = [$test, $types, $optional];
        $this->compiler = null;

        return $this;
    }

    /**
     * Alias selektora: pseudoklasa bez argumentów o treści rozwijanej jak argument `:is()`.
     */
    public function alias(string $name, string $selector): self
    {
        $this->aliases[$name] = $selector;
        $this->compiler = null;
        $this->aliasTrees = null;

        return $this;
    }

    public function find(string|Q|Selector $selector): Selection
    {
        return (new Selection($this))->find($selector);
    }

    public function members(string|Q|Selector $selector): Selection
    {
        return (new Selection($this))->members($selector);
    }

    public function children(string|Q|Selector $selector): Selection
    {
        return (new Selection($this))->children($selector);
    }

    public function kind(string $kind, ?string $name = null): Selection
    {
        return (new Selection($this))->kind($kind, $name);
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public function __call(string $method, array $arguments): Selection
    {
        return (new Selection($this))->$method(...$arguments);
    }

    public function compiler(): SelectorCompiler
    {
        if ($this->compiler === null) {
            $schemas = [];
            foreach ($this->languages as $language) {
                $schemas[] = $language->schema();
            }
            $compiler = new SelectorCompiler(new SchemaSet(...$schemas));
            foreach ($this->pseudos as $name => [, $types, $optional]) {
                $compiler = $compiler->withPseudo($name, $types, $optional);
            }
            foreach ($this->aliases as $name => $selector) {
                $compiler = $compiler->withAlias($name, $selector);
            }
            $this->compiler = $compiler;
        }

        return $this->compiler;
    }

    public function root(): TreeNode
    {
        $this->tree ??= $this->newTree($this->source);

        return $this->tree->root();
    }

    private function newTree(SnapshotSource $source): WorkspaceTree
    {
        return new WorkspaceTree($source, $this->languages, $this->versions, $this->mtimes, $this->includes, $this->excludes, $this->prefilter, $this->index, $this->stats);
    }

    /**
     * Wykonuje selektor względem węzłów kontekstu (dokument 03, rozdziały 8.3 i 8.5).
     *
     * @param list<TreeNode>  $contexts
     * @param ?list<TreeNode> $strictScope węzły, których pliki sprawdza tryb ścisły; domyślnie węzły kontekstu
     *
     * @return list<Hit>
     */
    public function run(SelectorList $tree, array $contexts, bool $strict = false, ?array $strictScope = null): array
    {
        $hits = $this->matcher()->run($this->root(), $tree, $contexts, $strict, $strictScope);
        foreach ($hits as $hit) {
            $hit->attach($this);
        }

        return $hits;
    }

    /**
     * Dopisuje do zbioru zmian edycje dyrektywy dla wszystkich dopasowań. Błąd dla jednego węzła
     * odrzuca dyrektywę dla całej selekcji (dokument 03, rozdział 4.1).
     *
     * @param list<Hit> $hits
     *
     * @throws EditError kody `not-applicable`, `bad-template`, `stale-node`, `version`
     */
    public function directive(array $hits, Directive $directive): void
    {
        $this->root();
        if ($directive->op === Op::RenameSymbol) {
            if (!is_string($directive->value) || $directive->value === '') {
                throw new EditError(EditErrorCode::NotApplicable, 'Dyrektywa "renameSymbol" wymaga nowej nazwy.');
            }
            $this->renameSymbol($hits, $directive->value, Unresolved::from($directive->key ?? Unresolved::Fail->value));

            return;
        }
        $batch = new EditBatch();
        $eols = [];
        foreach ($hits as $hit) {
            $node = $hit->node;
            $file = $node->file;
            if ($file === null) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Dyrektywa "%s" nie ma zastosowania do węzła "%s".', $directive->op->value, $node->kind));
            }
            if ($file->tree() !== $this->tree) {
                throw new EditError(EditErrorCode::StaleNode, 'Węzeł pochodzi z migawki sprzed zatwierdzenia zmian; wykonaj zapytanie ponownie.', $file->path);
            }
            $eols[$file->path] ??= SourceText::eol($file->content());
            if ($directive->op === Op::Text) {
                // Podmiana tekstu bez interpretacji nie zależy od języka pliku.
                $batch->replace($node, $node->range()->startByte, $node->range()->endByte, (string) $directive->value);
                continue;
            }
            $file->resolveLanguage();
            $editor = $file->language?->editor();
            if ($editor === null) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Plik nie ma wtyczki języka z edytorem; dyrektywa "%s" nie ma zastosowania.', $directive->op->value), $file->path);
            }
            $editor->translate($hit, $directive, $batch);
        }
        $this->changes->add($batch, $eols);
    }

    /**
     * Wykonuje domknięcie na węzłach natywnych kopii drzew plików (dokument 03, rozdział 4.5).
     * Węzeł bez węzła natywnego odrzuca wywołanie dla całej selekcji, zanim wykona się jakiekolwiek
     * domknięcie; wyjątek domknięcia cofa zmiany tego wywołania we wszystkich plikach.
     *
     * @param list<Hit>             $hits
     * @param \Closure(mixed): mixed $callback
     *
     * @throws EditError kody `not-applicable` i `stale-node`
     */
    /**
     * `renameSymbol()` (dokument 03, rozdział 7.1): edycje deklaracji i odwołań trafiają do zbioru zmian.
     *
     * @param list<Hit> $hits
     *
     * @throws EditError kody `not-applicable`, `stale-node`, `symbol-exists`, `ambiguous-reference`
     */
    public function renameSymbol(array $hits, string $name, Unresolved $unresolved = Unresolved::Fail): void
    {
        $this->root();
        if ($hits === []) {
            return;
        }
        $tree = $this->tree ?? throw new \LogicException('Brak drzewa obszaru roboczego.');
        $table = $tree->symbols();
        $keys = [];
        foreach ($hits as $hit) {
            $node = $hit->node;
            $file = $node->file;
            if ($file !== null && $file->tree() !== $tree) {
                throw new EditError(EditErrorCode::StaleNode, 'Węzeł pochodzi z migawki sprzed zatwierdzenia zmian; wykonaj zapytanie ponownie.', $file->path);
            }
            $keys[] = $file === null || $node === $file ? null : $table->keyOf($file->path, $node->range()->startByte, $node->kind);
        }
        try {
            $edits = $table->rename($keys, $name, $unresolved->value);
        } catch (RenameFailure $failure) {
            throw new EditError(EditErrorCode::from($failure->errorCode), $failure->getMessage());
        }
        // Kontrola przekierowania odwołań obejmuje zmiany nazw czekające w zbiorze zmian.
        $all = [...$this->changes->renames(), ...$edits];
        $contents = self::renamed($all, fn (string $path): string => $this->source->read($path));
        if ($contents !== null) {
            $after = $tree->symbolsWith($contents);
            if ($after === null || !$table->sameReferences($after)) {
                throw new EditError(
                    EditErrorCode::SymbolExists,
                    sprintf('Po zmianie nazwy na "%s" odwołanie w obszarze roboczym wskazywałoby inny symbol albo dwa symbole miałyby tę samą nazwę.', $name),
                );
            }
        }
        $batch = new EditBatch();
        $eols = [];
        foreach ($edits as [$path, $start, $end, $text]) {
            $batch->edits[] = new TextEdit($path, $start, $end, $text);
            $eols[$path] = "\n";
        }
        $this->changes->add($batch, $eols);
        $this->changes->addRenames($edits);
    }

    /**
     * Treść plików po nałożeniu edycji zmian nazw; null, gdy edycje zachodzą na siebie z różnym
     * tekstem — taki zbiór odrzuci zatwierdzenie kodem `edit-conflict`.
     *
     * @param list<array{string, int, int, string}> $edits
     * @param \Closure(string): string             $read
     *
     * @return ?array<string, string>
     */
    private static function renamed(array $edits, \Closure $read): ?array
    {
        $byFile = [];
        foreach ($edits as $edit) {
            $byFile[$edit[0]][$edit[1] . ':' . $edit[2] . ':' . $edit[3]] = $edit;
        }
        $out = [];
        foreach ($byFile as $path => $list) {
            $list = array_values($list);
            usort($list, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            for ($index = 1; $index < count($list); $index++) {
                if ($list[$index][1] < $list[$index - 1][2]) {
                    return null;
                }
            }
            $content = $read((string) $path);
            foreach (array_reverse($list) as [, $start, $end, $text]) {
                $content = substr($content, 0, $start) . $text . substr($content, $end);
            }
            $out[(string) $path] = $content;
        }

        return $out;
    }

    public function mutate(array $hits, \Closure $callback): void
    {
        $this->root();
        /** @var array<string, array{\Octant\Workspace\FileNode, TreeMutator, list<TreeNode>}> $byFile */
        $byFile = [];
        foreach ($hits as $hit) {
            $node = $hit->node;
            $file = $node->file;
            if ($file === null || $node->native === null) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Węzeł "%s" nie ma węzła natywnego parsera; mutate() nie ma zastosowania.', $node->kind), $file?->path);
            }
            if ($file->tree() !== $this->tree) {
                throw new EditError(EditErrorCode::StaleNode, 'Węzeł pochodzi z migawki sprzed zatwierdzenia zmian; wykonaj zapytanie ponownie.', $file->path);
            }
            if (!isset($byFile[$file->path])) {
                $file->resolveLanguage();
                $editor = $file->language?->editor();
                if (!$editor instanceof TreeMutator) {
                    throw new EditError(EditErrorCode::NotApplicable, 'Wtyczka języka pliku nie obsługuje mutate().', $file->path);
                }
                $byFile[$file->path] = [$file, $editor, []];
            }
            $byFile[$file->path][2][] = $node;
        }
        $sessions = [];
        try {
            foreach ($byFile as [$file, $editor, $nodes]) {
                $session = $this->changes->mutation($file, $editor);
                $sessions[] = $session;
                $session->attempt($nodes, $callback);
            }
        } catch (\Throwable $error) {
            foreach ($sessions as $session) {
                $session->discard();
            }

            throw $error;
        }
        foreach ($sessions as $session) {
            $session->accept();
        }
    }

    /**
     * Dodaje do zbioru zmian utworzenie pliku z fragmentów albo z tekstu (dokument 03, rozdział 13.4).
     * Plik pojawia się w migawce po `commit()`, na dysku po `write()`. Sam tekst jest zapisywany
     * bez zmian; fragmenty drukuje wtyczka języka wynikającego ze ścieżki, z nagłówkiem pliku.
     *
     * @throws EditError kody `file-exists`, `not-applicable`, `version`
     */
    public function create(string $path, Fragment|string ...$content): self
    {
        $this->root();
        if ($this->source->has($path) || isset($this->changes->creations()[$path])) {
            throw new EditError(EditErrorCode::FileExists, 'Plik już istnieje w migawce albo w zbiorze zmian.', $path);
        }
        $items = array_values($content);
        $fragments = array_filter($items, static fn (Fragment|string $item): bool => $item instanceof Fragment);
        if ($fragments === []) {
            $this->changes->create($path, implode('', $items));

            return $this;
        }
        assert($this->tree !== null);
        // Węzeł pliku spoza drzewa: język i wersja wynikają ze ścieżki i manifestów, tak jak dla plików istniejących.
        $file = new FileNode($path, $this->tree);
        $this->tree->assignLanguage($file);
        $editor = $file->language?->editor();
        if ($editor === null || $file->langVersion === null) {
            throw new EditError(EditErrorCode::NotApplicable, 'Ścieżka nie wskazuje języka z wtyczką; fragmentu nie da się wydrukować.', $path);
        }
        $this->changes->create($path, $editor->renderFile($items, $file->langVersion));

        return $this;
    }

    /**
     * Czy plik istnieje w bieżącej migawce.
     */
    public function has(string $path): bool
    {
        return $this->source->has($path);
    }

    /**
     * Nakłada zbiór zmian i tworzy nową migawkę (dokument 03, rozdział 5.3). Błąd w jednym pliku
     * zostawia starą migawkę i pełny zbiór zmian.
     *
     * @throws EditError kody `edit-conflict`, `mutate-conflict`, `file-changed`, `version`, `syntax-after-edit`
     */
    public function commit(): CommitReport
    {
        if ($this->changes->isEmpty()) {
            return new CommitReport();
        }
        /** @var array<string, list<TextEdit>> $byFile */
        $byFile = [];
        $resolved = $this->changes->resolved(
            static fn (TreeNode $node, array $add, array $remove): array => $node->file?->language?->editor()?->flagEdits($node, $add, $remove) ?? [],
        );
        foreach ($resolved as $edit) {
            $byFile[$edit->file][] = $edit;
        }
        /** @var array<string, list<TreeNode>> $removals */
        $removals = [];
        foreach ($this->changes->listRemovals() as $node) {
            if ($node->file !== null) {
                $removals[$node->file->path][] = $node;
            }
        }
        foreach ($removals as $path => $nodes) {
            $editor = $nodes[0]->file?->language?->editor();
            foreach ($editor?->listRemovals($nodes) ?? [] as [$start, $end]) {
                $byFile[$path][] = new TextEdit($path, $start, $end, '', $this->changes->nextOrder());
            }
        }
        foreach ($this->changes->mutations() as $path => $session) {
            $mutated = $session->edits();
            if ($mutated === []) {
                // Mutacja, która nie zmienia wydruku pliku, nie tworzy edycji ani konfliktu.
                continue;
            }
            if (isset($byFile[$path])) {
                throw new EditError(EditErrorCode::MutateConflict, 'Plik ma w jednym zatwierdzeniu mutate() i edycje z dyrektyw.', $path, $byFile[$path]);
            }
            foreach ($mutated as [$start, $end, $text]) {
                $byFile[$path][] = new TextEdit($path, $start, $end, $text, $this->changes->nextOrder());
            }
        }

        $contents = [];
        $inserted = [];
        $skipped = [];
        foreach ($byFile as $path => $edits) {
            $path = (string) $path;
            $before = $this->source->read($path);
            [$after, $ranges, $ignored] = EditMerger::apply($path, $before, $edits);
            $skipped = [...$skipped, ...$ignored];
            if ($after === $before) {
                continue;
            }
            if ($this->source->changedOutside($path)) {
                throw new EditError(EditErrorCode::FileChanged, 'Plik zmienił się na dysku od odczytu do migawki.', $path, $edits);
            }
            $contents[$path] = $after;
            $inserted[$path] = $ranges;
        }

        foreach ($this->changes->creations() as $path => $content) {
            $path = (string) $path;
            if ($this->source->has($path)) {
                throw new EditError(EditErrorCode::FileExists, 'Plik już istnieje w migawce.', $path);
            }
            $contents[$path] = $content;
            // Cała treść nowego pliku jest tekstem wstawionym.
            $inserted[$path] = [[0, strlen($content)]];
            $byFile[$path] ??= [];
        }

        if ($contents === []) {
            // Żadna edycja nie zmieniła treści: migawka i jej węzły zostają.
            $this->changes->clear();

            return new CommitReport([], $skipped);
        }

        $source = $this->source->with($contents);
        $tree = $this->newTree($source);
        foreach ($contents as $path => $content) {
            $file = $tree->file($path);
            if ($file === null) {
                continue;
            }
            $file->resolveLanguage();
            try {
                $file->language?->editor()?->check($file, $inserted[$path]);
            } catch (EditError $error) {
                throw new EditError($error->errorCode, $error->getMessage(), null, $byFile[$path]);
            }
        }

        $this->source = $source;
        $this->tree = $tree;
        $this->changes->clear();

        return new CommitReport(array_keys($contents), $skipped);
    }

    /**
     * Wykonuje plik reguł (dokument 03, rozdział 4.2): kompiluje wszystkie selektory, potem wykonuje
     * reguły w kolejności z pliku, z `commit()` po każdej regule z `do`. Niczego nie zapisuje na dysk.
     * Niezatwierdzony zbiór zmian jest zatwierdzany przed pierwszą regułą.
     *
     * @throws RuleError kod błędu kompilacji selektora albo błędu modyfikacji, z `id` reguły; po błędzie
     *                   wykonania obszar roboczy wraca do migawki sprzed pierwszej reguły
     */
    public function applyRules(RuleSet $rules): RuleReport
    {
        $compiler = $this->compiler();
        foreach ($rules->rules as $rule) {
            try {
                $compiler->compile($rule->select);
            } catch (SelectorError $error) {
                throw new RuleError($error->errorCode, $error->getMessage(), $rule->id, $error);
            }
        }
        $this->commit();
        $source = $this->source;
        $tree = $this->tree;
        $before = $this->source->changed();
        $entries = [];
        foreach ($rules->rules as $rule) {
            try {
                $selection = $this->find($rule->select);
                if ($rule->message !== null) {
                    foreach ($selection->get() as $hit) {
                        $located = $hit->node->kind !== 'file' && $hit->node->kind !== 'dir';
                        $entries[] = new ReportEntry($rule->id, $rule->severity, $hit->file, $located ? $hit->line : null, Template::expand($rule->message, $hit, '', true));
                    }
                }
                if ($rule->do !== null) {
                    $selection->apply($rule->do);
                    $this->commit();
                }
            } catch (EditError|SelectorError $error) {
                $this->changes->clear();
                $this->source = $source;
                $this->tree = $tree;

                throw new RuleError($error->errorCode, $error->getMessage(), $rule->id, $error);
            }
        }
        $files = [];
        foreach ($this->source->changed() as $path => $content) {
            if (($before[$path] ?? null) !== $content) {
                $files[] = $path;
            }
        }

        return new RuleReport($entries, $files);
    }

    /**
     * Edycje czekające na zatwierdzenie.
     */
    public function changes(): ChangeSet
    {
        return $this->changes;
    }

    /**
     * Porzuca niezatwierdzony zbiór zmian.
     */
    public function reset(): self
    {
        $this->changes->clear();

        return $this;
    }

    /**
     * Zunifikowany diff wszystkich zmienionych plików względem treści w źródle; niczego nie zapisuje.
     */
    public function diff(): string
    {
        $this->commit();
        $out = '';
        foreach ($this->source->changed() as $path => $content) {
            $out .= UnifiedDiff::of($path, $this->source->original($path), $content);
        }

        return $out;
    }

    /**
     * @return array<string, string> ścieżka → nowa treść zmienionych plików; niczego nie zapisuje
     */
    public function dump(): array
    {
        $this->commit();

        return $this->source->changed();
    }

    /**
     * Zapisuje zmienione pliki w miejscu albo pod innym korzeniem z zachowaniem ścieżek względnych
     * (dokument 03, rozdział 4.4).
     *
     * @param bool $all pod innym korzeniem zapisuje także pliki niezmienione
     *
     * @return list<string> zapisane ścieżki względne
     */
    public function write(?string $root = null, bool $all = false): array
    {
        $this->commit();
        if ($root === null) {
            $paths = array_keys($this->source->changed());
            $this->source->flush();

            return $paths;
        }
        $paths = $all ? $this->source->files() : array_keys($this->source->changed());
        foreach ($paths as $path) {
            DirectorySource::writeFile(rtrim($root, '/') . '/' . $path, $this->source->read($path));
        }

        return $paths;
    }

    /**
     * Treść pliku w bieżącej migawce.
     */
    public function content(string $path): string
    {
        return $this->source->read($path);
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    public function matcher(): Matcher
    {
        if ($this->aliasTrees === null) {
            $this->aliasTrees = [];
            $compiler = $this->compiler();
            foreach ($this->aliases as $name => $selector) {
                $this->aliasTrees[$name] = $compiler->parseAs($selector, Value::MODE_NESTED);
            }
        }
        $tests = [];
        foreach ($this->pseudos as $name => [$test]) {
            $tests[$name] = $test;
        }

        return new Matcher(
            $this->now ?? microtime(true),
            $this->timezone ?? new \DateTimeZone(date_default_timezone_get()),
            $tests,
            $this->aliasTrees,
        );
    }
}
