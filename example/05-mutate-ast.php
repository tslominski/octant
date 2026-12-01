<?php

declare(strict_types=1);

// mutate(): domknięcie dostaje natywny węzeł nikic/php-parser i zmienia go w miejscu.
// Wtyczka drukuje plik z zachowaniem formatowania; linie, których mutacja nie dotyczy,
// zostają bajt w bajt. Na końcu: mutate() i dyrektywa na jednym pliku w jednym
// zatwierdzeniu dają błąd mutate-conflict.

use PhpParser\Modifiers;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

require __DIR__ . '/bootstrap.php';

section('Typ zwracany string dla metod publicznych bez typu, których każde return zwraca json_encode()');
$ws = sample();
$ws->find('method.public:not([returns]):has(return>json_encode())')->mutate(static function (Stmt\ClassMethod $method): void {
    $method->returnType = new Identifier('string');
});
echo $ws->diff();

section('Dodatkowy argument w wywołaniu statycznym TextEncoder::slug()');
$ws = sample();
$ws->find('call.static#slug')->mutate(static function (Expr\StaticCall $call): void {
    // Zmiana argumentów w miejscu: węzeł zostaje ten sam, drukarka przepisuje tylko listę argumentów.
    $call->args[] = new Arg(new String_('-'));
});
echo $ws->diff();

section('Kilka węzłów jednego pliku: usunięcie modyfikatora static i dopisanie instrukcji na początku ciała');
$ws = sample();
$ws->find('class#TextEncoder/method.static')->mutate(static function (Stmt\ClassMethod $method): void {
    $method->flags &= ~Modifiers::STATIC;
    array_unshift($method->stmts, new Stmt\Expression(
        new Expr\FuncCall(new Name('trigger_error'), [new Arg(new String_($method->name . '() jest przestarzała'))]),
    ));
});
echo $ws->diff();

section('Mutacja bez zmiany drzewa nie tworzy edycji');
$ws = sample();
$ws->find('class#Money/method')->mutate(static function (Stmt\ClassMethod $method): void {
});
printf("  zmienione pliki: %d\n", count($ws->dump()));

section('mutate() i dyrektywa na tym samym pliku w jednym zatwierdzeniu');
$ws = sample();
$ws->find('class#Product/method#name')->mutate(static function (Stmt\ClassMethod $method): void {
    $method->returnType = new Identifier('string');
});
$ws->find('class#Product/method#sku')->attr('returns', 'string');
try {
    $ws->commit();
    echo "  brak błędu\n";
} catch (Throwable $error) {
    echo '  ', $error->getMessage(), "\n";
}

section('To samo z commit() między zmianami');
$ws = sample();
$ws->find('class#Product/method#name')->mutate(static function (Stmt\ClassMethod $method): void {
    $method->returnType = new Identifier('string');
});
$ws->commit();
$ws->find('class#Product/method#sku')->attr('returns', 'string');
echo $ws->diff();

section('mutate() na węźle bez węzła natywnego');
try {
    sample()->find('file#"Money.php"')->mutate(static function (mixed $node): void {
    });
    echo "  brak błędu\n";
} catch (Throwable $error) {
    echo '  ', $error->getMessage(), "\n";
}
