<?php

declare(strict_types=1);

// Wyszukiwanie: selektory tekstowe, wariant funkcyjny, flagi, atrybuty, :has(), :not(),
// wywołania w kontekście, przechwycenia z pluck() i format(), pliki po atrybutach.

use Octant\Q;

require __DIR__ . '/bootstrap.php';

$ws = sample();

section('Deklaracje po nazwie i po globie');
lines($ws->find('class#Money')->format('{{fqn}} ({{file}}:{{line}})'));
lines($ws->find('interface#*Repository')->format('{{fqn}} ({{file}}:{{line}})'));

section('Flagi: klasy final i klasy bez final');
echo "  final:\n";
lines($ws->find('class.final')->pluck('name'));
echo "  bez final i bez abstract:\n";
lines($ws->find('class:not(.final):not(.abstract)')->pluck('name'));

section('Atrybuty: metody z co najmniej 5 parametrami, metody dłuższe niż 10 linii');
lines($ws->find('class:as(c)/method[params>=5]')->format('{{c.name}}::{{name}} — {{params}} parametrów'));
lines($ws->find('class:as(c)/method[lines>10]')->format('{{c.name}}::{{name}} — {{lines}} linii'));

section('Metody publiczne bez typu zwracanego (poza konstruktorem)');
lines($ws->find('class:as(c)/method.public:not([returns]):not(#__construct)')->format('{{c.name}}::{{name}}()'));

section('Wywołanie w kontekście: iconv() w metodzie statycznej');
lines($ws->find('method.static:as(m)//iconv()')->format('{{file}}:{{line}} w {{m.name}}(): {{self}}'));

section(':has() — klasy, które wywołują var_dump() albo mają metodę prywatną');
lines($ws->find('class:has(var_dump())')->pluck('fqn'));
lines($ws->find('class:has(/method.private)')->pluck('fqn'));

section('Przechwycenia: pluck() z kilkoma polami');
foreach ($ws->find('interface:as(i)/method')->pluck('i.name', 'name', 'returns', 'line') as $row) {
    printf("  %-18s %-12s %-10s linia %d\n", $row['i.name'], $row['name'], $row['returns'] ?? '—', $row['line']);
}

section('Wariant funkcyjny: ten sam selektor zbudowany metodami');
$selection = $ws->class('*Controller')->is('final')->method()->is('public')->where('returns', '=', 'string');
echo '  selektor: ', $selection->selector(), "\n";
lines($selection->pluck('fqn'));

section('Selektor jako wartość: obiekt Q użyty w has()');
$usesEncoder = Q::call('slug');
lines($ws->find('method')->has($usesEncoder)->pluck('fqn'));

section('Pliki po atrybutach: ponad 40 linii, katalog Domain');
lines($ws->find('file[ext=php][lines>40]')->format('{{path}} — {{lines}} linii'));
echo "  pliki w src/Domain:\n";
lines($ws->find('file:path("src/Domain/**")')->pluck('name'));

section('Stałe i przypadki wyliczenia');
lines($ws->find('class:as(c)/const')->format('{{c.name}}::{{name}} = {{value}}'));
lines($ws->find('enum:as(e)/enum-case')->format('{{e.name}}::{{name}} = {{value}}'));

section('Liczby');
printf("  klasy: %d, interfejsy: %d, metody: %d, wywołania funkcji: %d\n",
    $ws->find('class')->count(),
    $ws->find('interface')->count(),
    $ws->find('method')->count(),
    $ws->find('call.function')->count(),
);
