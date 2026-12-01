<?php

declare(strict_types=1);

// Kod generowany z istniejącego kodu. Dla każdego interfejsu *Repository skrypt odczytuje
// selektorami metody, parametry i typy, buduje klasę dekoratora, która loguje wywołanie
// i przekazuje je dalej, tworzy plik w src/Infrastructure i sprawdza selektorem, że każda
// metoda interfejsu ma odpowiednik. Wynik trafia do example/out/decorators.

use Octant\Code;

require __DIR__ . '/bootstrap.php';

const BUILTIN_TYPES = ['int', 'string', 'bool', 'float', 'array', 'void', 'mixed', 'self', 'static', 'null', 'iterable', 'callable', 'object', 'never'];

$ws = sample();
$created = [];

foreach ($ws->find('interface#*Repository')->get() as $hit) {
    $interface = ['name' => $hit->field('name'), 'fqn' => $hit->field('fqn'), 'namespace' => $hit->field('namespace')];
    $decorator = 'Logging' . $interface['name'];
    $imports = [$interface['fqn'] => true];

    $class = Code::class($decorator, implements: [$interface['name']])->addFlag('final');
    $class->append(sprintf('/** Dekorator wygenerowany z interfejsu %s. */', $interface['fqn']), 'doc');
    // Projekt przykładowy wymaga PHP 8.2: zależności jako parametry promowane konstruktora.
    $class->method('__construct')->addFlag('public')
        ->param('inner', type: $interface['name'], visibility: 'private')->end()
        ->param('logger', type: 'Logger', visibility: 'private')->end();

    $methods = $hit->members('method')->pluck('name', 'returns');
    // Zapytania względem dopasowania: metody tego interfejsu, a w pętli parametry tej metody.
    foreach ($hit->members('method')->get() as $methodHit) {
        $method = ['name' => $methodHit->field('name'), 'returns' => $methodHit->field('returns')];
        $params = $methodHit->members('param')->pluck('name', 'type', 'default');

        $fragment = $class->method($method['name'], returns: $method['returns'])->addFlag('public');
        $arguments = [];
        foreach ($params as $param) {
            $fragment->param($param['name'], type: $param['type'], default: $param['default'])->end();
            $arguments[] = '$' . $param['name'];
            noteImport($imports, $param['type'], $interface['namespace']);
        }
        noteImport($imports, $method['returns'], $interface['namespace']);

        $call = sprintf('$this->inner->%s(%s)', $method['name'], implode(', ', $arguments));
        $log = sprintf("\$this->logger->info('%s::%s');", $interface['name'], $method['name']);
        // Warunek z kodu źródłowego: metoda void nie zwraca wyniku wywołania.
        $fragment->append($method['returns'] === 'void' ? $log . "\n" . $call . ';' : $log . "\n\nreturn " . $call . ';');
    }

    $namespace = Code::namespace('App\Infrastructure');
    foreach (array_keys($imports) as $fqn) {
        $namespace->import($fqn);
    }
    $path = sprintf('src/Infrastructure/%s.php', $decorator);
    $ws->create($path, $namespace->append($class));
    $created[$path] = ['class' => $decorator, 'interface' => $interface['name'], 'methods' => $methods];
}

/**
 * Typ klasowy z przestrzeni nazw interfejsu wymaga importu w pliku dekoratora.
 *
 * @param array<string, true> $imports
 */
function noteImport(array &$imports, ?string $type, string $namespace): void
{
    $name = ltrim((string) $type, '?');
    if ($name !== '' && !in_array($name, BUILTIN_TYPES, true) && !str_contains($name, '\\') && !str_contains($name, '|')) {
        $imports[$namespace . '\\' . $name] = true;
    }
}

section('Utworzone pliki');
lines(array_keys($created));

section('Diff jednego nowego pliku');
$diff = $ws->diff();
echo substr($diff, 0, (int) strpos($diff . "\n--- ", "\n--- ", 1) + 1);

section('Kontrola selektorami: każda metoda interfejsu ma odpowiednik w dekoratorze');
foreach ($created as $info) {
    $missing = [];
    foreach ($info['methods'] as $method) {
        $inInterface = $ws->find(sprintf('interface#%s/method#%s', $info['interface'], $method['name']))->pluck('params')[0];
        $selector = sprintf('class#%s/method.public#%s[params=%d]', $info['class'], $method['name'], $inInterface);
        if (!$ws->find($selector)->exists()) {
            $missing[] = $method['name'];
        }
    }
    printf("  %-26s implementuje %-18s metody: %d, brakujące: %s\n",
        $info['class'],
        implode(', ', $ws->find(sprintf('class#%s', $info['class']))->pluck('implements')[0]),
        count($info['methods']),
        $missing === [] ? 'brak' : implode(', ', $missing),
    );
}

section('Zapis do example/out/decorators');
lines($ws->write(root: OUT_DIR . '/decorators'));
