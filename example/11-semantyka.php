<?php

declare(strict_types=1);

// Poziom S2 (tablica symboli całego obszaru roboczego):
//  1. martwy kod: deklaracje bez odwołań (:unused) i licznik odwołań (atrybut refs),
//  2. hierarchia typów: :subtype-of() przez dziedziczenie pośrednie i interfejsy,
//  3. renameSymbol(): zmiana nazwy klasy razem z odwołaniami w kilku plikach, jako diff,
//  4. odwołania możliwe: błąd ambiguous-reference z listą miejsc i jawny wybór Unresolved::Skip.
// Żaden krok nie zapisuje plików.

use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Unresolved;

require __DIR__ . '/bootstrap.php';

$ws = sample();

section('1a. Metody prywatne bez odwołań');
lines($ws->find('method.private:unused')->format('{{file}}:{{line}} {{fqn}}'));

section('1b. Funkcje i stałe bez odwołań');
lines($ws->find('function:unused, const:unused')->format('{{file}}:{{line}} {{kind}} {{fqn}}'));

section('1c. Metody publiczne bez odwołań w obszarze roboczym');
$public = $ws->find('method.public:unused')->pluck('fqn');
printf("  %d metod; kod wołany tylko spoza obszaru roboczego (kontroler, biblioteka) też tu trafia\n", count($public));
lines(array_slice($public, 0, 5));

section('1d. Metody z co najmniej trzema odwołaniami');
$rows = $ws->find('method[refs>=3]')->pluck('fqn', 'refs');
usort($rows, static fn (array $a, array $b): int => [$b['refs'], $a['fqn']] <=> [$a['refs'], $b['fqn']]);
lines(array_map(static fn (array $row): string => sprintf('%-45s %d', $row['fqn'], $row['refs']), $rows));

section('2. Implementacje interfejsów');
foreach ($ws->find('interface')->pluck('name') as $interface) {
    $implementations = $ws->find(sprintf('class-like:subtype-of(%s)', $interface))->pluck('fqn');
    printf("  %s: %s\n", $interface, $implementations === [] ? '(brak w obszarze roboczym)' : implode(', ', $implementations));
}

section('3. renameSymbol(): klasa Money → Amount');
$ws->find('class#Money')->renameSymbol('Amount');
$diff = $ws->diff();
printf("  zmienione pliki: %d\n", substr_count($diff, "\n+++ "));
echo $diff;
// diff() zatwierdził zmianę w migawce w pamięci; selektor po nowej nazwie znajduje klasę i jej odwołania.
lines($ws->find('class#Amount')->format('po zmianie: {{fqn}}, odwołań: {{refs}}'));

section('4. Odwołania możliwe');
$fresh = sample();
try {
    $fresh->find('class#Product/method#name')->renameSymbol('title');
} catch (EditError $error) {
    $label = match ($error->errorCode) {
        EditErrorCode::AmbiguousReference => 'odwołania możliwe',
        EditErrorCode::SymbolExists => 'kolizja nazw',
        default => $error->errorCode->value,
    };
    printf("  %s: %s\n", $label, $error->getMessage());
}
$fresh->find('class#Product/method#name')->renameSymbol('title', Unresolved::Skip);
$diff = $fresh->diff();
printf("  z Unresolved::Skip: zmienione pliki: %d, zmienione linie: %d\n", substr_count($diff, "\n+++ "), preg_match_all('/^\+(?!\+\+)/m', $diff));
