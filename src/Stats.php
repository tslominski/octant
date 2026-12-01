<?php

declare(strict_types=1);

namespace Octant;

/**
 * Liczniki pracy obszaru roboczego; służą pomiarom i testom odsiewu oraz indeksu
 * (dokument 03, rozdziały 8.2 i 9).
 */
final class Stats
{
    /** Pliki sparsowane przez wtyczkę języka. */
    public int $parsed = 0;
    /** Decyzje „plik nie może zawierać dopasowania”: plik nie został sparsowany dla danego przejścia. */
    public int $skipped = 0;
    /** Pliki, dla których przejście wykonało się na liście deklaracji z indeksu. */
    public int $indexOnly = 0;
    /** Ważne wpisy indeksu odczytane z pamięci podręcznej. */
    public int $indexHits = 0;
    /** Wpisy, których treść potwierdził skrót, bo znacznik rozmiaru i czasu nie wystarczył. */
    public int $hashed = 0;
    /** Pliki bez ważnego wpisu indeksu. */
    public int $indexMisses = 0;
    /** Pliki sparsowane po to, żeby odczytać symbole i odwołania dla tablicy symboli (poziom S2). */
    public int $symbolsParsed = 0;
    /** Pliki, których symbole i odwołania dał indeks poziomu 2. */
    public int $symbolsCached = 0;

    public function reset(): void
    {
        $this->parsed = $this->skipped = $this->indexOnly = $this->indexHits = $this->hashed = $this->indexMisses = 0;
        $this->symbolsParsed = $this->symbolsCached = 0;
    }
}
