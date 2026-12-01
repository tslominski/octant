<?php

declare(strict_types=1);

// Modyfikacje: attr, rename, addFlag, replaceWith z szablonem, wrap/unwrap, remove,
// zmiany zależne z commit() pomiędzy, zapis z enumami słownika, dopisanie fragmentu i importu
// do istniejącego pliku. Każda sekcja pokazuje wynik
// jako diff; pliki w example/sample nie są zapisywane.

use Octant\Attr;
use Octant\Code;
use Octant\Edit\EditError;
use Octant\Edit\EditErrorCode;
use Octant\Flag;

require __DIR__ . '/bootstrap.php';

section('attr(): typ zwracany dla metod publicznych bez typu');
$ws = sample();
$ws->find('class#Product/method.public#name')->attr('returns', 'string');
$ws->find('class#Product/method.public#sku')->attr('returns', 'string');
echo $ws->diff();

section('addFlag(): final dla klas bez final i bez abstract w src/Domain');
$ws = sample();
$ws->find('file:path("src/Domain/**")//class:not(.final):not(.abstract)')->addFlag('final');
echo $ws->diff();

section('replaceWith() z szablonem: iconv(z, na, tekst) → mb_convert_encoding(tekst, na, z)');
$ws = sample();
$ws->find('iconv()[args=3]')->replaceWith('mb_convert_encoding({{@args[3]}}, {{@args[2]}}, {{@args[1]}})');
echo $ws->diff();

section('remove(): wywołania var_dump() jako instrukcje');
$ws = sample();
$ws->find('expression-statement:has(>var_dump())')->remove();
echo $ws->diff();

section('wrap(): instrukcja w bloku warunkowym');
$ws = sample();
$ws->find('method#save//expression-statement:has(>call#info)')->wrap("if (\$this->logger !== null) {\n    {{self}}\n}");
echo $ws->diff();

section('unwrap(): usunięcie warunku wokół instrukcji');
$ws = sample();
$ws->find('method#addLine/if:has(>binary@cond[op="&&"])')->first()->unwrap();
echo $ws->diff();

section('Zmiany zależne: rename(), commit(), potem zmiana na węźle o nowej nazwie');
$ws = sample();
$ws->find('class#PriceCalculator/method#legacyRound')->rename('roundHalfUp');
$ws->commit();
// Selektor widzi kod po pierwszej zmianie: metoda nazywa się już roundHalfUp.
// Dwie zmiany modyfikatorów jednego węzła w jednym zatwierdzeniu: wynik to zamiana private na protected.
$ws->find('class#PriceCalculator/method#roundHalfUp')->removeFlag('private')->addFlag('protected');
echo $ws->diff();

section('Kilka dyrektyw w jednym zatwierdzeniu i lista zmienionych plików');
$ws = sample();
$ws->find('function#debug_value')->remove();
$ws->find('class#Order/method#customerEmail')->attr('returns', 'string');
$ws->find('const#MAX_NAME_LENGTH')->attr('value', '200');
lines(array_keys($ws->dump()));

section('Enumy zamiast napisów: Attr, Flag i kod błędu');
$ws = sample();
// Zapis równoważny attr('returns', 'string') i addFlag('final'); enum daje podpowiedzi edytora i kontrolę nazw.
$ws->find('class#Product/method.public#name')->attr(Attr::Returns, 'string');
$ws->find('class#Product')->addFlag(Flag::Final);
echo $ws->diff();
try {
    // Klasa nie ma typu zwracanego: dyrektywa nie ma zastosowania.
    sample()->find('class#Product')->attr(Attr::Returns, 'string');
} catch (EditError $error) {
    $reason = match ($error->errorCode) {
        EditErrorCode::NotApplicable => 'dyrektywa nie pasuje do rodzaju węzła',
        EditErrorCode::Version => 'konstrukcja spoza wersji języka pliku',
        default => 'inny błąd modyfikacji',
    };
    printf("  kod %s: %s\n", $error->errorCode->value, $reason);
}

section('Fragment w istniejącym pliku: append() do namespace bez klamr i addImport()');
$ws = sample();
// Ciałem deklaracji `namespace App\Domain;` są instrukcje do końca pliku: klasa trafia na koniec pliku,
// a addImport() dopisuje use po deklaracji namespace (plik nie ma jeszcze importów).
$exception = Code::class('InvalidMoney', extends: 'InvalidArgumentException')->addFlag('final')
    ->method('negative', returns: 'self')->addFlag('public', 'static')
        ->append('$message = sprintf(\'Kwota ujemna: %d\', $amount);', 'return new self($message);')
        ->param('amount', type: 'int');
$ws->find('file#"Money.php"/namespace')->append($exception)->addImport('InvalidArgumentException');
echo $ws->diff();
