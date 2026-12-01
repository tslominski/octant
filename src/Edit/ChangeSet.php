<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Tree\TreeNode;
use Octant\Workspace\FileNode;

/**
 * Niezatwierdzony zbiór zmian obszaru roboczego (dokument 03, rozdział 4.3).
 *
 * @implements \IteratorAggregate<int, TextEdit>
 */
final class ChangeSet implements \IteratorAggregate, \Countable
{
    /** @var list<TextEdit> */
    private array $edits = [];
    /** @var array<int, TreeNode> elementy list do usunięcia, według identyfikatora obiektu */
    private array $listRemovals = [];
    /**
     * Zmiany modyfikatorów według identyfikatora węzła.
     *
     * @var array<int, array{node: TreeNode, changes: list<array{string, bool}>, edits: list<int>, order: int}>
     */
    private array $flagChanges = [];
    private int $order = 0;
    /** @var array<string, MutationSession> kopie robocze drzew plików zmienianych przez mutate() */
    private array $mutations = [];
    /** @var array<string, string> pliki do utworzenia: ścieżka → treść */
    private array $creations = [];
    /** @var list<array{string, int, int, string}> edycje przyjętych dyrektyw renameSymbol(): plik, początek, koniec, tekst */
    private array $renames = [];

    /**
     * @param array<string, string> $eols znak końca linii pliku według ścieżki
     */
    public function add(EditBatch $batch, array $eols): void
    {
        $base = count($this->edits);
        foreach ($batch->edits as $edit) {
            $this->edits[] = $edit->with(SourceText::withEol($edit->text, $eols[$edit->file] ?? "\n"), $this->order++);
        }
        foreach ($batch->flagChanges as [$node, $flag, $add, $from, $to]) {
            $id = spl_object_id($node);
            $this->flagChanges[$id] ??= ['node' => $node, 'changes' => [], 'edits' => [], 'order' => $this->order++];
            $this->flagChanges[$id]['changes'][] = [$flag, $add];
            for ($index = $from; $index < $to; $index++) {
                $this->flagChanges[$id]['edits'][] = $base + $index;
            }
        }
        foreach ($batch->listRemovals as $node) {
            $this->listRemovals[spl_object_id($node)] = $node;
        }
    }

    /**
     * Edycje jawne; usunięcia elementów list dochodzą przy zatwierdzeniu.
     *
     * @return list<TextEdit>
     */
    public function edits(): array
    {
        return $this->edits;
    }

    /**
     * Edycje do zatwierdzenia. Węzeł z kilkoma zmianami modyfikatorów dostaje edycje policzone
     * łącznie: osobne edycje `removeFlag('private')` i `addFlag('protected')` zachodzą na siebie
     * i zatwierdzenie pominęłoby jedną z nich.
     *
     * @param \Closure(TreeNode, list<string>, list<string>): list<array{int, int, string}> $joint węzeł, modyfikatory dodawane, usuwane
     *
     * @return list<TextEdit>
     *
     * @throws EditError kod `edit-conflict` dla zmian nie do pogodzenia
     */
    public function resolved(\Closure $joint): array
    {
        $edits = $this->edits;
        $extra = [];
        foreach ($this->flagChanges as $entry) {
            if (count($entry['changes']) < 2) {
                continue;
            }
            $add = [];
            $remove = [];
            foreach ($entry['changes'] as [$flag, $adding]) {
                if ($adding) {
                    $add[$flag] = true;
                } else {
                    $remove[$flag] = true;
                }
            }
            $node = $entry['node'];
            $path = (string) $node->file?->path;
            foreach ($entry['edits'] as $index) {
                unset($edits[$index]);
            }
            foreach ($joint($node, array_keys($add), array_keys($remove)) as [$start, $end, $text]) {
                $extra[] = new TextEdit($path, $start, $end, $text, $entry['order']);
            }
        }

        return [...array_values($edits), ...$extra];
    }

    /**
     * @return list<TreeNode>
     */
    public function listRemovals(): array
    {
        return array_values($this->listRemovals);
    }

    public function isEmpty(): bool
    {
        return $this->edits === [] && $this->listRemovals === [] && $this->mutations === [] && $this->creations === [];
    }

    public function clear(): void
    {
        $this->edits = [];
        $this->listRemovals = [];
        $this->flagChanges = [];
        $this->mutations = [];
        $this->creations = [];
        $this->renames = [];
    }

    /**
     * Edycje zmian nazw czekających na zatwierdzenie; kontrola `symbol-exists` następnej dyrektywy
     * `renameSymbol()` bierze je pod uwagę (dokument 03, rozdział 7.1).
     *
     * @return list<array{string, int, int, string}>
     */
    public function renames(): array
    {
        return $this->renames;
    }

    /**
     * @param list<array{string, int, int, string}> $edits
     */
    public function addRenames(array $edits): void
    {
        $this->renames = [...$this->renames, ...$edits];
    }

    /**
     * Utworzenie pliku (dokument 03, rozdział 13.4); plik pojawia się w migawce po zatwierdzeniu.
     */
    public function create(string $path, string $content): void
    {
        $this->creations[$path] = $content;
    }

    /**
     * @return array<string, string> ścieżka → treść plików do utworzenia
     */
    public function creations(): array
    {
        return $this->creations;
    }

    /**
     * Kopia robocza drzewa pliku: pierwsze `mutate()` na pliku ją tworzy, kolejne dostają tę samą
     * (dokument 03, rozdział 4.5, reguła 1).
     */
    public function mutation(FileNode $file, TreeMutator $mutator): MutationSession
    {
        return $this->mutations[$file->path] ??= $mutator->mutation($file);
    }

    /**
     * @return array<string, MutationSession> według ścieżki pliku
     */
    public function mutations(): array
    {
        return $this->mutations;
    }

    public function nextOrder(): int
    {
        return $this->order++;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->edits);
    }

    public function count(): int
    {
        return count($this->edits) + count($this->listRemovals);
    }

    /**
     * @return list<array{file: string, start: int, end: int, text: string}>
     */
    public function toArray(): array
    {
        return array_map(static fn (TextEdit $edit): array => $edit->toArray(), $this->edits);
    }
}
