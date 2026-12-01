<?php

declare(strict_types=1);

// Szkielety testów. Dla każdej klasy z src/Domain skrypt tworzy klasę testu PHPUnit
// z jedną metodą testXxx() na każdą metodę publiczną. Klasa, która ma już test
// w sample/tests, jest pomijana. Pliki trafiają do example/out/tests.

use Octant\Code;

require __DIR__ . '/bootstrap.php';

$ws = sample();
$report = [];

foreach ($ws->find('file:path("src/Domain/**")//class')->pluck('name', 'fqn') as $class) {
    $testClass = $class['name'] . 'Test';
    $path = sprintf('tests/Domain/%s.php', $testClass);

    // Istniejący test: plik o tej ścieżce albo klasa o tej nazwie gdziekolwiek w tests/.
    if ($ws->has($path) || $ws->find(sprintf('file:path("tests/**")//class#%s', $testClass))->exists()) {
        $report[] = sprintf('%-16s pominięta: test istnieje (%s)', $class['name'], $path);
        continue;
    }

    $methods = $ws
        ->find(sprintf('class#%s/method.public:not(#__construct):not(.static)', $class['name']))
        ->pluck('name', 'params', 'returns');
    if ($methods === []) {
        $report[] = sprintf('%-16s pominięta: brak metod publicznych', $class['name']);
        continue;
    }

    $test = Code::class($testClass, extends: 'TestCase')->addFlag('final');
    foreach ($methods as $method) {
        $signature = sprintf('%s(), parametry: %d, typ zwracany: %s', $method['name'], $method['params'], $method['returns'] ?? 'brak typu');
        $test->method('test' . ucfirst($method['name']), returns: 'void')->addFlag('public')
            ->append(sprintf("self::markTestIncomplete('Do napisania: %s::%s');", $class['name'], $signature))
            ->end();
    }

    $ws->create($path, Code::namespace('App\Tests\Domain')
        ->import($class['fqn'])->end()
        ->import('PHPUnit\Framework\TestCase')->end()
        ->append($test));
    $report[] = sprintf('%-16s utworzono %s, metody testowe: %d', $class['name'], $path, count($methods));
}

section('Klasy z src/Domain');
lines($report);

section('Przykładowy plik: tests/Domain/PriceCalculatorTest.php');
echo $ws->dump()['tests/Domain/PriceCalculatorTest.php'];

section('Kontrola selektorem: metody testowe w nowych klasach');
lines($ws->find('file:path("tests/**")//class:extends(TestCase):as(c)/method.public#test*')->format('{{c.name}}::{{name}}'));

section('Zapis do example/out/tests');
lines($ws->write(root: OUT_DIR . '/tests'));
