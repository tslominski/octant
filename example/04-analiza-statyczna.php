<?php

declare(strict_types=1);

// Analiza statyczna w trzech postaciach:
//  1. plik reguł example/octant.yaml: raport pogrupowany według severity i jedna reguła naprawiająca,
//  2. reguły architektury jako selektory (która warstwa może importować którą),
//  3. kontrola zapisana w PHP przez filter(Closure) na drzewie węzłów,
//  4. martwy kod z tablicy symboli (:unused).
// Skrypt kończy się kodem 1, jeżeli raport zawiera wpis severity: error.

use Octant\Hit;
use Octant\Rules\RuleSet;

require __DIR__ . '/bootstrap.php';

// --- 1. Plik reguł ---------------------------------------------------------------------------

$ws = sample();
$report = $ws->applyRules(RuleSet::fromFile(__DIR__ . '/octant.yaml'));

$bySeverity = ['error' => [], 'warning' => [], 'info' => []];
foreach ($report->toArray() as $entry) {
    $bySeverity[$entry['severity']][] = sprintf(
        '%s%s [%s] %s',
        $entry['file'],
        isset($entry['line']) ? ':' . $entry['line'] : '',
        $entry['rule'],
        $entry['message'],
    );
}
foreach ($bySeverity as $severity => $entries) {
    section(sprintf('Plik reguł: %s (%d)', $severity, count($entries)));
    lines($entries);
}

section('Plik reguł: zmiany reguły naprawiającej no-var-dump (diff, bez zapisu)');
lines($report->files);
echo $ws->diff();

// --- 2. Reguły architektury -------------------------------------------------------------------

// Warstwa → przestrzenie nazw, których nie wolno jej importować.
$forbidden = [
    'Domain' => ['App\Infrastructure', 'App\Http'],
    'Infrastructure' => ['App\Http'],
    'Http' => [],
];

section('Architektura: niedozwolone importy między warstwami');
$violations = [];
$architecture = sample();
foreach ($forbidden as $layer => $namespaces) {
    foreach ($namespaces as $namespace) {
        // W napisie selektora znak \ jest dosłowny, bez podwajania.
        $selector = sprintf('file:path("src/%s/**")//import[fqn^="%s\\"]', $layer, $namespace);
        foreach ($architecture->find($selector)->format('{{file}}:{{line}} importuje {{fqn}}') as $line) {
            $violations[] = sprintf('%s nie może zależeć od %s: %s', $layer, $namespace, $line);
        }
    }
}
lines($violations);

section('Architektura: klasy Infrastructure, które implementują interfejs z Domain');
lines($architecture->find('file:path("src/Infrastructure/**")//class[implements]')->format('{{name}} → {{implements}}'));

// --- 3. Kontrola w PHP ------------------------------------------------------------------------

section('Kontrola w PHP: metody z więcej niż 3 instrukcjami if');
// $hit->find() wykonuje zapytanie względem węzła dopasowania: tu liczy instrukcje if w ciele metody.
$branchy = sample()->find('class:as(c)/method')->filter(static fn (Hit $hit): bool => $hit->find('if')->count() > 3);
lines(array_map(
    static fn (Hit $hit): string => sprintf('%s::%s() — %d instrukcji if', $hit->capture('c')?->name(), $hit->node->name(), $hit->find('if')->count()),
    $branchy->get(),
));

// --- 4. Tablica symboli -----------------------------------------------------------------------

section('Tablica symboli: metody prywatne bez odwołania');
// :unused korzysta z tablicy symboli (odwołania przez $this, self, static i nazwę klasy, także przez
// napis i tablicę [$this, 'nazwa']); nie jest to porównanie samych nazw wywołań.
lines(sample()->find('method.private:unused')->format('{{fqn}}() ({{file}}:{{line}})'));

section('Wynik');
$failed = $report->hasErrors() || $violations !== [];
printf("  wpisy error: %d, naruszenia architektury: %d, kod wyjścia: %d\n", count($bySeverity['error']), count($violations), $failed ? 1 : 0);
exit($failed ? 1 : 0);
