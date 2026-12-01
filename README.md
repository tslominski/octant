# Octant — selektory kodu źródłowego

Specyfikacja robocza 0.1, 2026-11-20. Octant to biblioteka, która wybiera fragmenty kodu selektorami wzorowanymi na Selectors API, Sizzle i XPath, zwraca je jako węzły AST albo tekst i pozwala je zmienić w stylu jQuery. Pierwsza implementacja: PHP dla PHP. Każdy język jest wtyczką.

```php
$ws = Octant::open('/srv/app')->exclude('vendor/**');

// wariant tekstowy
$ws->find('file[ext=php]/class.final#*Factory/method.static#create')->pluck('text');

// wariant funkcyjny — ten sam selektor
$ws->file('*.php')->class('*Factory')->is('final')->method('create')->is('static')->get();

// zmiana i zapis
$ws->find('function#sum/param[type=int]')->attr('type', 'float');
$ws->find('method.static//iconv()')->replaceWith('mb_convert_encoding({{@args[3]}}, {{@args[2]}}, {{@args[1]}})');
echo $ws->diff();
$ws->write(root: '/tmp/out');
```

## Dokumenty

| Plik | Zawartość |
|---|---|
| `docs/01-teoria-i-stan-obecny.md` | istniejące narzędzia, serwery języków, analiza statyczna, reguły zewnętrzne, LINQ, Sizzle/XPath, parsery, indeksowanie, wersje języków |
| `docs/02-specyfikacja-dsl.md` | model danych, składnia, gramatyka EBNF, semantyka formalna, przykłady, trzy warianty składni |
| `docs/03-api-architektura-algorytm.md` | API tekstowe i funkcyjne, postacie wyniku, modyfikacje, zapis, kontrakt wtyczki języka, wersje języka, warstwa semantyczna, algorytm, indeks, kolejność implementacji |
| `research/01`–`05` | raporty źródłowe z odnośnikami i proweniencją liczb |
| `research/06-przeglad-specyfikacji.md` | niezależny przegląd gramatyki i algorytmu; poprawki są naniesione w dokumentach 02 i 03 |

## Składnia w skrócie

```
rodzaj #nazwa .flaga [atrybut op wartość] @rola :pseudoklasa(…)      krok
A // B   wewnątrz        A / B   bezpośrednio w (nie przekracza katalogu, klasy, funkcji)
A > B    dziecko         A + B   następny        A ~ B   kolejne        A, B   suma
iconv()  = call.function#iconv        $x = variable#x        "src/**/*.php" = file:path(…)
```

| Zamiar | Selektor |
|---|---|
| statyczne metody `create` finalnych klas `*Factory` w plikach PHP | `file[ext=php]/class.final#*Factory/method.static#create` |
| parametry `int` funkcji `sum` | `function#sum/param[type=int]` |
| wywołania `iconv` w metodach statycznych | `method.static//iconv()` |
| klasy bez `final` i bez `abstract` poza `vendor` | `file:not(:path("vendor/**"))/class:not(.final):not(.abstract)` |
| metody `void`, które zwracają wartość | `method[returns=void]:has(/return:has(>@value))` |
| `if`, którego warunkiem jest przypisanie | `if>assign@cond` |
| pliki PHP zmienione w ostatnich 7 dniach | `file[mtime>-7d]:lang(php)` |
| klasy `*Enum` w plikach PHP starszych niż 8.1 | `:lang(php<8.1)//class#*Enum` |

## Warianty

Składnia (dokument 02, rozdział 7): A — ścisły CSS; B — ścisły XPath; C — hybryda. Wybrany: C (D1).

Implementacja (dokument 03, rozdział 10.2): I1 — czysty PHP na nikic/php-parser 5.x; I2 — PHP z tree-sitter przez FFI; I3 — rdzeń w Rust z wiązaniami. Wybrany: I1 (D6) z kontraktem wtyczki i testami zgodności jako danymi wspólnymi dla późniejszych implementacji w Pythonie i Rust.

Zapis (dokument 03, rozdział 5.2): edycje tekstowe na zakresach bajtów w rdzeniu; drukarka php-parser zachowująca formatowanie tylko dla `mutate()`.

## Nazwa

Wybrana: **Octant** (D5). Stan rejestrów, migawka z 2026-11-20 (zapytania HTTP `curl` do `pypi.org/pypi/octant/json`, `crates.io/api/v1/crates/octant`, `registry.npmjs.org/octant`, `packagist.org/packages/list.json?vendor=octant`): nazwa `octant` jest zajęta w PyPI (pakiet nauk o atmosferze), crates.io (wizualizacja, wgpu) i npm (wersja 0.0.1); w Packagist dostawca `octant` nie ma pakietów. Implementacje w Pythonie i Rust wymagają innej nazwy pakietu w tych rejestrach.

Nazwy odrzucone, wolne w czterech rejestrach według `research/04-nazwy.md` (migawka z 2026-11-20): `sekator`, `greffe`, `marcotte`, `taille`, `sizzleast`.

## Decyzje

Rozstrzygnięte 2026-11-20:

| Nr | Decyzja | Wybór |
|---|---|---|
| D1 | wariant składni | C — hybryda CSS i XPath |
| D2 | znaczenie `/` | „bezpośrednio w” z granicami deklaracji; `//` dla dowolnego potomka |
| D3 | zapis wyrażenia regularnego | `r"…"` |
| D4 | `is('final')` | filtr flag; test logiczny pod nazwą `matches()` |
| D5 | nazwa biblioteki | Octant |
| D6 | wariant implementacji | I1 — czysty PHP na nikic/php-parser 5.x |

## Ograniczenia wersji 0.1

Dopasowanie jest składniowe z rozwiązywaniem nazw w obrębie pliku. `iconv()` nie znajdzie `call_user_func('iconv')`, a wywołanie bez kwalifikacji wewnątrz przestrzeni nazw dostaje flagę `.ambiguous-namespace`. `rename()` nie zmienia odwołań. Pełna lista: dokument 03, rozdział 12.
