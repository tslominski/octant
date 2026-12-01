<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Tree\TreeNode;

/**
 * Edycje jednej dyrektywy dla całej selekcji. Trafiają do zbioru zmian dopiero wtedy,
 * gdy dyrektywa ma zastosowanie do każdego węzła selekcji (dokument 03, rozdział 4.1).
 */
final class EditBatch
{
    /** @var list<TextEdit> */
    public array $edits = [];
    /** @var list<TreeNode> elementy list do usunięcia; zakresy wyznacza zatwierdzenie łącznie dla listy */
    public array $listRemovals = [];
    /**
     * Zmiany modyfikatorów z indeksami edycji, które z nich powstały. Kilka zmian na jednym węźle
     * zatwierdzenie przelicza łącznie, bo ich edycje zachodzą na siebie.
     *
     * @var list<array{TreeNode, string, bool, int, int}> węzeł, modyfikator, dodanie, indeks pierwszej edycji, indeks za ostatnią
     */
    public array $flagChanges = [];

    public function replace(TreeNode $node, int $start, int $end, string $text, int $rank = 0, bool $once = false): void
    {
        $file = $node->file?->path ?? throw new EditError(EditErrorCode::NotApplicable, 'Węzeł nie należy do pliku.');
        if ($start === $end && $text === '') {
            return;
        }
        $this->edits[] = new TextEdit($file, $start, $end, $text, 0, $rank, $once);
    }

    public function insert(TreeNode $node, int $at, string $text, int $rank = 0): void
    {
        $this->replace($node, $at, $at, $text, $rank);
    }

    /**
     * Wstawienie idempotentne: identyczne wstawienia w jednym punkcie pliku dają jeden tekst.
     */
    public function insertOnce(TreeNode $node, int $at, string $text, int $rank = 0): void
    {
        $this->replace($node, $at, $at, $text, $rank, true);
    }

    /**
     * @param \Closure(): void $emit dopisuje do paczki edycje tej jednej zmiany
     */
    public function flagChange(TreeNode $node, string $flag, bool $add, \Closure $emit): void
    {
        $from = count($this->edits);
        $emit();
        $this->flagChanges[] = [$node, $flag, $add, $from, count($this->edits)];
    }

    public function removeFromList(TreeNode $node): void
    {
        $this->listRemovals[] = $node;
    }
}
