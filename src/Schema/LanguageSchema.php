<?php

declare(strict_types=1);

namespace Octant\Schema;

/**
 * Część schematu wtyczki języka potrzebna kompilacji selektora: nazwy spoza słownika wspólnego.
 * Wersje elementów schematu i typy (dokument 03, rozdział 6.2) dochodzą z wykonaniem zapytania.
 */
interface LanguageSchema
{
    /** Przedrostek rodzajów natywnych parsera, np. `php` w `php|Expr_FuncCall`. */
    public function prefix(): string;

    /**
     * @return list<string> rodzaje swoiste wtyczki spoza słownika wspólnego; zapisuje się je bez przedrostka (`declare`)
     */
    public function kinds(): array;

    /** Czy `prefix|$native` jest rodzajem natywnym parsera. */
    public function hasNativeKind(string $native): bool;

    /**
     * @return list<string> flagi dodane przez wtyczkę poza słownikiem wspólnym
     */
    public function flags(): array;

    /**
     * @return list<string> role dodane przez wtyczkę poza słownikiem wspólnym
     */
    public function roles(): array;

    /** Separator przestrzeni nazw: `\\` w PHP, `.` w Javie, `::` w Rust. */
    public function namespaceSeparator(): string;

    /** Czy język używa flagi (ze słownika wspólnego albo własnej) przy jakimkolwiek rodzaju. */
    public function knowsFlag(string $flag): bool;

    /** Wersja języka, od której istnieje rodzaj, albo null, gdy rodzaj nie zależy od wersji. */
    public function kindSince(string $kind): ?string;

    /**
     * Wersja języka, od której istnieje flaga przy danym rodzaju; `*` oznacza krok bez rodzaju
     * i daje najstarszą wersję spośród rodzajów z tą flagą.
     */
    public function flagSince(string $flag, string $kind): ?string;
}
