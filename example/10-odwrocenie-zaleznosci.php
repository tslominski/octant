<?php

declare(strict_types=1);

// Refaktoryzacja złożona z wyszukiwania, analizy, generowania i modyfikacji: odwrócenie
// zależności. Warstwa Domain importuje klasę z Infrastructure (naruszenie z przykładu 04).
// Skrypt:
//  1. znajduje takie importy,
//  2. ustala, których metod importowanej klasy Domain faktycznie używa,
//  3. generuje w Domain interfejs z sygnaturami tych metod, odczytanymi z klasy,
//  4. zmienia typy parametrów w Domain na interfejs i usuwa import,
//  5. dopisuje klasie z Infrastructure import i implementację interfejsu (addImport(), attr('implements', …)),
//  6. sprawdza selektorami, że naruszenie zniknęło.
// Wynik jest pokazany jako diff i zapisany do example/out/dependency-inversion.

use Octant\Code;

require __DIR__ . '/bootstrap.php';

const DOMAIN_SCOPE = 'file:path("src/Domain/**")';
const VIOLATION = DOMAIN_SCOPE . '//import[fqn^="App\Infrastructure\"]';

$ws = sample();

section('1. Importy z Infrastructure w Domain');
$imports = $ws->find(VIOLATION)->pluck('fqn', 'name', 'file', 'line');
lines(array_map(static fn (array $row): string => sprintf('%s:%d importuje %s', $row['file'], $row['line'], $row['fqn']), $imports));

foreach ($imports as $import) {
    $class = $import['name'];
    $interface = $class . 'Interface';

    section(sprintf('2. Metody klasy %s używane w Domain', $class));
    // Tablica symboli zawężona do warstwy Domain i pliku importowanej klasy: atrybut refs metody
    // liczy wtedy odwołania z Domain (rozstrzygnięte i możliwe, np. $this->logger->info()).
    $classFile = $ws->find(sprintf('class#"%s"', $import['fqn']))->pluck('file')[0];
    $scoped = sample()->include('src/Domain/**', $classFile);
    $used = [];
    foreach ($scoped->find(sprintf('class#"%s"/method.public[refs>0]', $import['fqn']))->pluck('name', 'refs') as $row) {
        $used[$row['name']] = $row['refs'];
        printf("  %s() — odwołań z Domain: %d\n", $row['name'], $row['refs']);
    }
    $available = $ws->find(sprintf('class#%s/method.public', $class))->pluck('name');
    printf("  metody publiczne klasy: %s; do interfejsu trafiają: %s\n", implode(', ', $available), implode(', ', array_keys($used)));

    section(sprintf('3. Interfejs %s w Domain', $interface));
    $fragment = Code::interface($interface);
    $fragment->append(sprintf('/** Wyprowadzony z %s: metody używane w warstwie Domain. */', $import['fqn']), 'doc');
    foreach ($ws->find(sprintf('class#%s/method.public', $class))->get() as $method) {
        if (!isset($used[$method->field('name')])) {
            continue;
        }
        $built = $fragment->method($method->field('name'), returns: $method->field('returns'))->addFlag('public');
        // Parametry tej metody: zapytanie względem dopasowania.
        foreach ($method->members('param')->pluck('name', 'type', 'default') as $param) {
            $built->param($param['name'], type: $param['type'], default: $param['default'])->end();
        }
        $built->end();
    }
    $path = sprintf('src/Domain/%s.php', $interface);
    $ws->create($path, Code::namespace('App\Domain')->append($fragment));
    echo '  ', $path, "\n";

    section('4. Domain: typ parametru i usunięcie importu');
    $typed = $ws->find(sprintf('%s//param[type=%s]', DOMAIN_SCOPE, $class));
    lines($typed->format('{{file}}:{{line}} parametr {{self}}'));
    $typed->attr('type', $interface);
    $useStatement = $ws->find(sprintf('%s//use-group:has(>import[fqn="%s"])', DOMAIN_SCOPE, $import['fqn']));
    lines($useStatement->format('{{file}}:{{line}} do usunięcia: {{self}}'));
    $useStatement->remove();

    section(sprintf('5. Infrastructure: %s implementuje %s', $class, $interface));
    $implementer = $ws->find(sprintf('file:path("src/Infrastructure/**")//class#%s', $class));
    // Dotychczasowe interfejsy klasy (atrybut implements podaje pełne nazwy) i nowy interfejs pod
    // nazwą krótką; addImport() dopisuje jego deklarację use.
    $current = array_map(static fn (string $name): string => '\\' . $name, $implementer->pluck('implements')[0] ?? []);
    $implementer->addImport('App\\Domain\\' . $interface)->attr('implements', [...$current, $interface]);
    echo "  addImport() i attr('implements', …): import i lista implements klasy\n";
}

section('Diff');
echo $ws->diff();

section('6. Kontrola po zmianie');
printf("  importy z Infrastructure w Domain: %d\n", $ws->find(VIOLATION)->count());
lines($ws->find('class[implements]')->format('{{fqn}} implementuje {{implements}}'));
lines($ws->find(DOMAIN_SCOPE . '//interface:as(i)/method')->format('{{i.fqn}}::{{name}}({{@params}}): {{returns}}'));

section('Zapis do example/out/dependency-inversion');
lines($ws->write(root: OUT_DIR . '/dependency-inversion'));
