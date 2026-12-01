<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Tree\TreeNode;

/**
 * Kopia robocza drzewa natywnego jednego pliku dla `mutate()` (dokument 03, rozdział 4.5).
 * Kolejne wywołania przed zatwierdzeniem działają na tej samej kopii; plik drukuje się raz.
 */
interface MutationSession
{
    /**
     * Wykonuje domknięcie na węzłach natywnych kopii próbnej, w kolejności listy. Wynik wchodzi
     * do kopii roboczej dopiero po `accept()`; wyjątek domknięcia przechodzi do wywołującego.
     *
     * @param list<TreeNode> $nodes węzły migawki należące do pliku sesji
     *
     * @throws EditError kod `stale-node`, gdy wcześniejsza mutacja usunęła albo zastąpiła węzeł
     */
    public function attempt(array $nodes, \Closure $callback): void;

    /** Przyjmuje wynik ostatniego `attempt()`. */
    public function accept(): void;

    /** Porzuca wynik ostatniego `attempt()`; kopia robocza zostaje w stanie sprzed wywołania. */
    public function discard(): void;

    /**
     * Edycje pliku wynikające z wydruku kopii roboczej: po jednej na węzeł selekcji (zewnętrzny),
     * a gdy zmienił się tekst poza zakresami węzłów, jedna edycja całej treści. Pusta lista, gdy
     * wydruk jest równy treści pliku.
     *
     * @return list<array{int, int, string}> początek, koniec (wyłącznie) i nowy tekst
     */
    public function edits(): array;
}
