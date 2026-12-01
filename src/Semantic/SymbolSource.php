<?php

declare(strict_types=1);

namespace Octant\Semantic;

/**
 * Część kontraktu wtyczki języka dla poziomu S2 (dokument 03, rozdział 7.1): deklarowane symbole
 * i odwołania jednego pliku. Wynik jest tablicą wartości skalarnych, żeby dało się go zapisać
 * w indeksie poziomu 2; odwołania są nierozstrzygnięte między plikami — rozstrzyga je tablica symboli.
 *
 * Kształt wyniku `symbols()`:
 *  - `types`: lista `[key, name, kind, anon, extends, implements, traits, start]`; `extends`,
 *    `implements` i `traits` to listy par `[klucz typu, nazwa pełna]`;
 *  - `symbols`: lista `[key, kind, member, name, lookup, full, type, s, e, dollar, private, magic, hidden, start]`;
 *    `member` to `method`, `property`, `const` albo null; `lookup` to nazwa krótka w postaci, w jakiej
 *    język porównuje nazwy; `start` to początek węzła deklaracji albo null, gdy deklaracja nie ma węzła;
 *  - `refs`: lista odwołań w kolejności źródła; pole `k`: `t` (typ, rozstrzygnięte: `target`),
 *    `f` (funkcja albo stała poza klasą: `first` to kandydat w bieżącej przestrzeni nazw albo null,
 *    `second` to nazwa globalna albo rozwiązana), `m` (składowa przez znany typ: `member`, `lookup`,
 *    `type`, `late`), `p` (odwołanie możliwe po nazwie: `member`, `lookup`), `e` (wszystkie przypadki
 *    wyliczenia `type`); pola `s`, `e` to zakres nazwy (`s` = -1, gdy nazwa nie ma miejsca w źródle),
 *    `dollar` mówi, że zakres obejmuje znak `$`, `w` to zapisana nazwa w postaci `lookup`;
 *  - `imports`: lista `[target, s, e, w]`.
 */
interface SymbolSource
{
    /**
     * @return ?array<string, mixed> null, gdy treść nie parsuje się albo nazwy nie dają się rozwiązać
     */
    public function symbols(string $path, string $source, string $version): ?array;

    /**
     * Klucz, który symbol miałby po zmianie nazwy krótkiej.
     *
     * @param array<string, mixed> $symbol wiersz `symbols`
     */
    public function renamedKey(array $symbol, string $name): string;

    /** Nazwa składowej albo symbolu w postaci, w jakiej język porównuje nazwy tego rodzaju. */
    public function lookupName(?string $member, string $kind, string $name): string;
}
