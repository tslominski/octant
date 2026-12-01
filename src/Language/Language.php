<?php

declare(strict_types=1);

namespace Octant\Language;

use Octant\Edit\Editor;
use Octant\Schema\LanguageSchema;
use Octant\Workspace\FileInfo;
use Octant\Workspace\FileNode;

/**
 * Kontrakt wtyczki języka (dokument 03, rozdział 6.2) w zakresie zapytań: wykrywanie języka
 * i wersji, schemat, parsowanie, edytor.
 */
interface Language
{
    public function id(): string;

    /** @return list<string> */
    public function aliases(): array;

    public function detect(FileInfo $file): bool;

    /** Najstarsza i najnowsza obsługiwana wersja języka. */
    public function versions(): VersionSpan;

    /**
     * Wersja z manifestu pakietu najbliższego plikowi albo null, gdy manifestu nie ma
     * albo nie podaje wersji (dokument 03, rozdział 6.3, punkt 4).
     */
    public function resolveVersion(FileInfo $file, ProjectContext $context): ?VersionSpan;

    public function schema(): LanguageSchema;

    /**
     * Wersja wtyczki, parsera i schematu jako jeden napis. Zmiana napisu unieważnia wpisy indeksu
     * zbudowane przez tę wtyczkę (dokument 03, rozdział 9, zasada 1).
     */
    public function fingerprint(): string;

    /**
     * Parsuje plik wersją minimalną, a po błędzie składni wersją maksymalną.
     * Węzły wyniku nie mają jeszcze rodzica; rdzeń podpina je pod węzeł pliku.
     */
    public function parse(FileNode $file, VersionSpan $version): ParseResult;

    /**
     * Edytor tłumaczący dyrektywy na edycje tekstowe; null, gdy wtyczka obsługuje tylko zapytania.
     */
    public function editor(): ?Editor;
}
