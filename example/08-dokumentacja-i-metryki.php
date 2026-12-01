<?php

declare(strict_types=1);

// Dokumentacja i metryki w Markdownie, wygenerowane z kodu: spis klas, interfejsów i wyliczeń
// z sygnaturami metod publicznych oraz tabela metryk na katalog. Wynik: example/out/API.md.

use Octant\Workspace;

require __DIR__ . '/bootstrap.php';

$ws = sample();
$markdown = ["# API projektu przykładowego", ''];

// --- Spis typów ------------------------------------------------------------------------------

foreach (['class' => 'Klasy', 'interface' => 'Interfejsy', 'enum' => 'Wyliczenia'] as $kind => $title) {
    $types = $ws->find(sprintf('file:path("src/**")//%s', $kind))->pluck('name', 'fqn', 'file', 'line');
    if ($types === []) {
        continue;
    }
    $markdown[] = '## ' . $title;
    $markdown[] = '';
    foreach ($types as $type) {
        $markdown[] = sprintf('### `%s`', $type['fqn']);
        $markdown[] = '';
        $markdown[] = sprintf('Plik: `%s`, linia %d.', $type['file'], $type['line']);
        $markdown[] = '';
        foreach (signatures($ws, $kind, $type['name']) as $signature) {
            $markdown[] = '- `' . $signature . '`';
        }
        $constants = $ws->find(sprintf('%s#%s/const.public', $kind, $type['name']))->format('{{name}} = {{value}}');
        foreach ($constants as $constant) {
            $markdown[] = '- stała `' . $constant . '`';
        }
        foreach ($ws->find(sprintf('%s#%s/enum-case', $kind, $type['name']))->format('{{name}} = {{value}}') as $case) {
            $markdown[] = '- przypadek `' . $case . '`';
        }
        $markdown[] = '';
    }
}

/**
 * Sygnatury metod publicznych: nazwa, lista parametrów z kodu źródłowego, typ zwracany.
 *
 * @return list<string>
 */
function signatures(Workspace $ws, string $kind, string $type): array
{
    $out = [];
    foreach ($ws->find(sprintf('%s#%s/method.public', $kind, $type))->get() as $method) {
        // Tekst źródłowy parametrów z zapytania względem metody.
        $params = implode(', ', $method->members('param')->pluck('text'));
        $static = in_array('static', $method->field('modifiers') ?? [], true) ? 'static ' : '';
        $returns = $method->field('returns');
        $out[] = sprintf('%s%s(%s)%s', $static, $method->field('name'), preg_replace('/\s+/', ' ', $params), $returns === null ? '' : ': ' . $returns);
    }

    return $out;
}

// --- Metryki ---------------------------------------------------------------------------------

$markdown[] = '## Metryki na katalog';
$markdown[] = '';
$markdown[] = '| Katalog | Pliki | Klasy | Metody | Najdłuższa metoda | Wywołania funkcji globalnych |';
$markdown[] = '|---|---|---|---|---|---|';
foreach ($ws->find('dir:path("src/*")')->pluck('path') as $dir) {
    $scope = sprintf('file:path("%s/**")', $dir);
    $longest = ['name' => '—', 'lines' => 0];
    foreach ($ws->find($scope . '//class-like:as(c)/method')->pluck('c.name', 'name', 'lines') as $method) {
        if ($method['lines'] > $longest['lines']) {
            $longest = ['name' => $method['c.name'] . '::' . $method['name'], 'lines' => $method['lines']];
        }
    }
    $markdown[] = sprintf(
        '| `%s` | %d | %d | %d | `%s` (%d linii) | %d |',
        $dir,
        $ws->find($scope)->count(),
        $ws->find($scope . '//class')->count(),
        $ws->find($scope . '//method')->count(),
        $longest['name'],
        $longest['lines'],
        $ws->find($scope . '//call.function')->count(),
    );
}
$markdown[] = '';

$markdown[] = '## Funkcje globalne wywoływane w projekcie';
$markdown[] = '';
$calls = array_count_values($ws->find('file:path("src/**")//call.function')->pluck('name'));
$rank = [];
foreach ($calls as $name => $count) {
    $rank[] = [$count, $name];
}
// Sortowanie stabilne i jawne: liczba malejąco, nazwa rosnąco.
usort($rank, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
foreach ($rank as [$count, $name]) {
    $markdown[] = sprintf('- `%s()` — %d', $name, $count);
}
$markdown[] = '';

$text = implode("\n", $markdown);
if (!is_dir(OUT_DIR)) {
    mkdir(OUT_DIR, 0777, true);
}
file_put_contents(OUT_DIR . '/API.md', $text);

section('Zapisano example/out/API.md');
printf("  linie: %d\n", substr_count($text, "\n"));

section('Początek pliku');
echo implode("\n", array_slice($markdown, 0, 24)), "\n";

section('Metryki');
echo implode("\n", array_slice($markdown, array_search('## Metryki na katalog', $markdown, true))), "\n";
