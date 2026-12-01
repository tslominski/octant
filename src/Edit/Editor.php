<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Build\Fragment;
use Octant\Hit;
use Octant\Tree\TreeNode;
use Octant\Workspace\FileNode;

/**
 * Edytor wtyczki języka: tłumaczy dyrektywy na edycje tekstowe (dokument 03, rozdziały 5.1 i 6.2).
 */
interface Editor
{
    /**
     * Dopisuje do paczki edycje dyrektywy dla jednego dopasowania.
     *
     * @throws EditError kody `not-applicable`, `bad-template`, `version`
     */
    public function translate(Hit $hit, Directive $directive, EditBatch $batch): void;

    /**
     * Usunięcia elementów list jednego pliku, wyznaczane łącznie dla całego zatwierdzenia
     * (dokument 03, rozdział 5.1, wiersz `remove()` na elemencie listy).
     *
     * @param list<TreeNode> $nodes
     *
     * @return list<array{int, int}> zakresy do usunięcia
     */
    public function listRemovals(array $nodes): array;

    /**
     * Edycje kilku zmian modyfikatorów jednego węzła, policzone łącznie względem źródła.
     *
     * @param list<string> $add    modyfikatory dodawane
     * @param list<string> $remove modyfikatory usuwane
     *
     * @return list<array{int, int, string}> zakres półotwarty i nowy tekst
     *
     * @throws EditError kod `edit-conflict`, gdy zmian nie da się pogodzić (ten sam modyfikator dodawany
     *                   i usuwany, dwie różne widoczności), i `not-applicable`
     */
    public function flagEdits(TreeNode $node, array $add, array $remove): array;

    /**
     * Kontrola wyniku zatwierdzenia: składnia w wersji pliku i wersja wstawionych konstrukcji
     * (dokument 03, rozdział 5.3, krok 5).
     *
     * @param FileNode              $file     plik z treścią po zmianie
     * @param list<array{int, int}> $inserted zakresy wstawionego tekstu w treści po zmianie
     *
     * @throws EditError kody `version` i `syntax-after-edit`
     */
    public function check(FileNode $file, array $inserted): void;

    /**
     * Tekst fragmentu w języku wtyczki, bez końcowego znaku końca linii (dokument 03, rozdział 13.5).
     *
     * @param string $indent jednostka wcięcia pliku docelowego
     * @param string $base   wcięcie miejsca wstawienia; liczy się do długości linii sygnatury (reguła 3)
     *
     * @throws EditError kody `not-applicable` (język nie ma konstrukcji) i `version`
     */
    public function render(Fragment $fragment, string $version, string $indent = '    ', string $base = ''): string;

    /**
     * Treść nowego pliku z fragmentów i tekstów w kolejności argumentów, z nagłówkiem wymaganym
     * przez język (dokument 03, rozdział 13.5, reguła 8).
     *
     * @param list<Fragment|string> $items
     *
     * @throws EditError kody `not-applicable` (rodzaj spoza poziomu pliku) i `version`
     */
    public function renderFile(array $items, string $version): string;
}
