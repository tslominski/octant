# Interfejs, architektura i algorytm

Wersja robocza 0.1, 2026-11-20. Nazwa biblioteki: **Octant**. Język selektorów opisuje `02-specyfikacja-dsl.md`. Przykłady kodu są w PHP, bo pierwsza implementacja powstaje w PHP dla PHP.

## 1. Przebieg pracy

```
otwarcie obszaru roboczego → budowa drzewa dir/file → kompilacja selektora
→ odsiew plików → parsowanie plików (wtyczka języka) → dopasowanie
→ wynik (węzły | tekst | AST natywny | dopasowania z metadanymi)
→ [modyfikacje → zbiór zmian → zatwierdzenie → zapis | diff | zrzut]
```

Każdy etap po „wynik” jest opcjonalny.

## 2. Pojęcia interfejsu

| Pojęcie | Typ | Opis |
|---|---|---|
| obszar roboczy | `Workspace` | korzeń, filtry plików, wtyczki, pamięć podręczna, bieżąca migawka i zbiór zmian |
| migawka | `Snapshot` | niezmienny stan plików i drzew w danej chwili |
| selektor | `Selector` | skompilowany, niezmienny selektor; powstaje z tekstu albo z wywołań metod |
| selekcja | `Selection` | leniwy, uporządkowany zbiór dopasowań; odpowiednik obiektu jQuery |
| dopasowanie | `Hit` | węzeł + plik + zakres + selektor, który dopasował + przechwycenia; nazwa `Match` jest w PHP od wersji 8.0 zastrzeżona |
| węzeł | `Node` | jednolity widok węzła (rodzaj, nazwa, flagi, atrybuty, rola, zakres, węzeł natywny) |
| zbiór zmian | `ChangeSet` | lista edycji tekstowych na pliki, jeszcze niezapisanych |
| fragment | `Fragment` | opis węzła, którego nie ma jeszcze w żadnym pliku: rodzaj, nazwa, flagi, atrybuty, dzieci w rolach; powstaje z wywołań `Code::…` (rozdział 13) |

## 3. Zapytania

### 3.1 Otwarcie obszaru roboczego

```php
use Octant\Octant;

$ws = Octant::open('/srv/app')
    ->include('src/**', 'tests/**')
    ->exclude('vendor/**', 'var/**')
    ->language('php', version: '8.2')      // nadpisuje wykrytą wersję
    ->cache('/srv/app/var/octant');       // opcjonalna pamięć podręczna
```

`Octant::open()` nie czyta plików. Drzewo `dir`/`file` powstaje przy pierwszym zapytaniu. Parsowanie pliku następuje wtedy, gdy selektor wymaga węzłów kodu z tego pliku.

Źródło inne niż katalog:

```php
$ws = Octant::fromString('<?php function sum(int $a, int $b) {}', lang: 'php');
$ws = Octant::fromFiles(['a.php' => $kodA, 'b.php' => $kodB]);
```

### 3.2 Wariant tekstowy

```php
$sel = $ws->find('file#"*.php"/class.final#*Factory/method.static#create');
```

### 3.3 Wariant funkcyjny

```php
$sel = $ws->file('*.php')
    ->class('*Factory')->is('final')
    ->method('create')->is('static');
```

Oba warianty budują ten sam obiekt `Selector`. `Selection::selector()` zwraca go, a `(string) $selector` zwraca zapis tekstowy; specyfikacja wymaga od niego tylko tego, żeby ponowna kompilacja dała to samo drzewo selektora. Selekcja zawężona funkcją PHP (`filter(Closure)`) nie ma zapisu tekstowego; `selector()` zgłasza wtedy wyjątek.

Odpowiedniki:

| Metoda | Zapis tekstowy | Uwaga |
|---|---|---|
| `find('s')` | `// s` | potomkowie na dowolnej głębokości; `s` może zaczynać się kombinatorem, który zastępuje domyślny `//` (`find('>block')` = `> block`) |
| `members('s')` | `/ s` | bezpośrednio w; kombinator na początku `s` jest błędem `syntax` |
| `children('s')` | `> s` | dzieci w drzewie składniowym; kombinator na początku `s` jest błędem `syntax` |
| `next('s')`, `nextAll('s')` | `+ s`, `~ s` | rodzeństwo; kombinator na początku `s` jest błędem `syntax` |
| `class('X')`, `method('X')`, `call('X')`, … | `/ class#X`, … | jedna metoda na rodzaj; na `Workspace` przeszukuje cały zakres, jak pierwszy krok selektora; rodzaj z łącznikiem ma metodę w zapisie camelCase (`enumCase()`, `classLike()`, `functionLike()`, `expressionStatement()`, `arrayItem()`) |
| `kind('declare')` | `/ declare` | rodzaj swoisty wtyczki i rodzaj natywny (`kind('php\|Expr_FuncCall')`) |
| `named('X')` | `#X` | |
| `is('a', 'b')` | `:is(.a, .b)` | flagi łączone alternatywą; `->is('a')->is('b')` = koniunkcja |
| `where('lines', '>', 50)` | `[lines>50]` | wartość typu `int` albo `float` daje wartość bez cudzysłowu; wartość typu `string` daje wartość w cudzysłowie (`where('text', '*=', 'TODO x')` = `[text*="TODO x"]`); `where('returns')` = `[returns]` |
| `role('cond')` | `@cond` | |
| `filter('s')`, `not('s')`, `has('s')`, `in('s')` | `:is(s)`, `:not(s)`, `:has(s)`, `:in(s)` | argument: napis albo obiekt `Q`; obiekt `Q` z wywołaniem `as()` jest błędem `as-nested`, tak jak `:as()` w napisie |
| `as('m')` | `:as(m)` | przechwycenie |

Metody bez odpowiednika tekstowego (działają na wyniku):

| Metoda | Działanie |
|---|---|
| `parent()`, `parents('s')`, `closest('s')` | nawigacja w górę; `closest` = najbliższy przodek pasujący do `s` |
| `prev('s')`, `prevAll('s')`, `siblings('s')` | rodzeństwo wcześniejsze i całe |
| `first()`, `last()`, `eq(n)`, `slice(a, b)` | pozycja w wyniku |
| `add('s')`, `end()` | suma selekcji; powrót do poprzedniej selekcji w łańcuchu |
| `filter(Closure)`, `each(Closure)`, `map(Closure)` | funkcja PHP na dopasowaniu; parametr przyjmuje `string\|Selector\|Closure`, napis jest zawsze selektorem (`filter('file')` nie wywołuje funkcji `file`) |
| `matches('s'): bool`, `exists(): bool`, `count(): int` | testy |

Metody rodzajów (`class()`, `function()`, `namespace()`) są poprawnymi nazwami metod w PHP od wersji 7.0. Obsługuje je `__call` na podstawie schematów wtyczek; adnotacje `@method` dla słownika wspólnego generuje się ze schematu, żeby środowisko programistyczne podpowiadało nazwy.

Kombinator początkowy: metoda rodzaju na `Workspace` (`$ws->class()`) oznacza `//`; metoda rodzaju na `Selection` oznacza `/`. Obiekt `Q::…` nie ma kombinatora początkowego; nadaje go metoda, która obiekt przyjmuje (`find()` → `//`, `members()` → `/`, `children()` → `>`, `has()` → `//`).

Selektor bez obszaru roboczego:

```php
use Octant\Q;

$factories = Q::class('*Factory')->is('final');      // obiekt Selector
$ws->find($factories)->method('create');
$ws->find('method.static')->has(Q::call('iconv'));
```

Nazwy ze słownika wspólnego mają enumy `Octant\Attr`, `Octant\Flag` i `Octant\Role`. Każdy parametr, który przyjmuje nazwę atrybutu, flagi albo roli, ma typ `Attr|string`, `Flag|string` albo `Role|string`: `is(Flag::Static)` i `is('static')` są równoważne. Wartość przypadku jest równa zapisowi w selektorze (`Attr::LangVersion->value === 'lang-version'`); atrybut `class` ma przypadek `Attr::ClassName`, a atrybut `namespace` — przypadek `Attr::NamespaceName` (PHP nie pozwala na stałą o nazwie `class`, a stałą o nazwie `namespace` oznacza od wersji 8.6 jako przestarzałą). Napis pozostaje jedynym zapisem dla nazw z wtyczek i dla ścieżek przechwyceń (`'c.name'`). Przykłady w tym dokumencie używają napisów.

Odczyt pól:

```php
$ws->find('class.final')->pluck('name');                          // ['UserFactory', 'Money']
$ws->find('class:as(c)/method')->pluck('c.name', 'name', 'line'); // [['c.name' => 'A', 'name' => 'f', 'line' => 4], …]
$ws->find('class:as(c)/method')->format('{{c.name}}::{{name}}');  // ['A::f', 'A::g', 'B::h']
```

### 3.4 Wynik

Użytkownik wybiera postać wyniku metodą końcową:

| Metoda | Zwraca |
|---|---|
| `get()` | `list<Hit>` — wykonuje zapytanie i zwraca dopasowania (węzeł z metadanymi) |
| `nodes()` | `list<Node>` — jednolite węzły |
| `natives()` | `list<mixed>` — węzły parsera, np. `PhpParser\Node` |
| `pluck(pole, …)` | pola dopasowań: jedno pole daje `list<mixed>`, kilka pól daje listę wierszy z kluczami równymi argumentom; pole to `file`, `kind` albo atrybut węzła ze słownika (`name`, `text`, `line`, `type`, `fqn`); `c.name` czyta atrybut węzła przechwyconego jako `c`; brak atrybutu i brak przechwycenia w danym dopasowaniu dają `null`; nazwa spoza słownika jest błędem `unknown-attr` |
| `format(szablon)` | `list<string>` — szablon rozwinięty dla każdego dopasowania; wstawki z rozdziału 4.1 |
| `toArray()`, `toJson()` | struktura serializowalna z metadanymi |
| iteracja `foreach` | kolejne `Hit`, leniwie, plik po pliku |

`Hit` ma zapytania względem swojego węzła: `$hit->find('param')`, `$hit->members('method')`, `$hit->children('…')`; wynik to `Selection`.


```php
foreach ($ws->find('class:as(c)/method.static:as(m)//iconv()') as $hit) {
    $hit->file;            // 'src/Text/Encoder.php' (względem korzenia)
    $hit->line;            // 42
    $hit->range;           // startByte, endByte, startLine, startColumn, endLine, endColumn
    $hit->text();          // 'iconv("UTF-8", "ASCII//TRANSLIT", $s)'
    $hit->node;            // Node: kind(), name(), flags(), attr('args'), role(), parent(), children()
    $hit->native();        // PhpParser\Node\Expr\FuncCall
    $hit->selector;        // selektor złożony, który dopasował (jeden z listy po przecinku)
    $hit->capture('m');    // Node metody
    $hit->lang;            // 'php'
    $hit->langVersion;     // '8.2'
}
```

Postać `toArray()` jednego dopasowania:

```json
{
  "file": "src/Text/Encoder.php",
  "lang": "php", "langVersion": "8.2",
  "kind": "call", "name": "iconv", "flags": ["function"],
  "range": {"startLine": 42, "startColumn": 16, "endLine": 42, "endColumn": 53, "startByte": 1310, "endByte": 1347},
  "selector": "class:as(c)/method.static:as(m)//iconv()",
  "captures": {"c": {"kind": "class", "name": "Encoder", "line": 9}, "m": {"kind": "method", "name": "toAscii", "line": 40}},
  "text": "iconv(\"UTF-8\", \"ASCII//TRANSLIT\", $s)"
}
```

Zakres jest półotwarty: `startByte` włącznie, `endByte` wyłącznie; tekst przykładu ma 37 bajtów (1347 − 1310, policzone z napisu w polu `text`). Linie i kolumny liczy się od 1, kolumny w bajtach. Wtyczka przelicza zakresy parsera na tę konwencję (nikic/php-parser podaje `endFilePos` włącznie).

Selekcja jest leniwa: zapytanie wykonuje się przy metodzie końcowej, iteracji albo dyrektywie modyfikacji, na migawce bieżącej w tej chwili. Wykonanie materializuje selekcję: selekcja pamięta odtąd swoje węzły i migawkę, z której pochodzą. Iteracja zwalnia drzewo pliku po przejściu do następnego pliku, chyba że użytkownik zatrzymał `Node` z tego pliku.

## 4. Modyfikacje

### 4.1 Trzy sposoby podania zmiany

Użytkownik podaje zmianę jako tekst, jako węzeł AST albo jako dyrektywę. Czwarty sposób, fragment zbudowany wywołaniami `Code::…`, opisuje rozdział 13.

```php
// 1. Tekst
$ws->find('iconv()')->replaceWith('mb_convert_encoding({{@args[3]}}, {{@args[2]}}, {{@args[1]}})');

// 2. Węzeł AST (natywny węzeł parsera; wtyczka go drukuje)
$ws->find('function#sum/param[type=int]>@type')
   ->replaceWith(new PhpParser\Node\Identifier('float'));

// 3. Dyrektywy
$ws->find('function#sum/param[type=int]')->attr('type', 'float');
$ws->find('class#*Factory:not(.final)')->addFlag('final');
$ws->find('method#create')->rename('make');
```

Dyrektywy:

| Metoda | Działanie | Odpowiednik jQuery |
|---|---|---|
| `rename(string)` | zmienia nazwę w deklaracji albo w miejscu użycia, które wybrał selektor | — |
| `attr(klucz, wartość)` | ustawia atrybut węzła: `type`, `returns`, `visibility`, `default`, `value`; `null` usuwa; dla `value` i `default` wartość jest tekstem źródłowym wyrażenia (`attr('value', "'b'")` daje `= 'b'`) | `attr()` |
| `addFlag(f)`, `removeFlag(f)`, `toggleFlag(f)` | dodaje, usuwa albo przełącza modyfikator; flaga, która nie jest modyfikatorem (`nullable`, `optional`, `generator`, `read`, `write`), jest błędem `not-applicable` | `addClass()` … |
| `replaceWith(tekst \| węzeł \| Closure)` | zastępuje węzeł | `replaceWith()` |
| `remove()` | usuwa węzeł razem z separatorem listy albo linią instrukcji; gdy po usunięciu zostałyby dwie puste linie pod rząd albo pusta linia przed `}`, usuwa też jedną pustą linię | `remove()` |
| `before(x)`, `after(x)` | wstawia rodzeństwo | `before()`, `after()` |
| `prepend(x, rola = null)`, `append(x, rola = null)` | wstawia na początku albo końcu listy dzieci w podanej roli; rola domyślna: `then` (`if`, `elseif`), `body` (`function-like`, `class-like`, pozostałe instrukcje sterujące), `args` (`call`), `items` (`array`); listę parametrów wskazuje jawna rola `params`; ciałem deklaracji `namespace X;` bez klamr są instrukcje do następnej deklaracji `namespace` albo do końca pliku | `prepend()`, `append()` |
| `addImport(fqn, alias = null)` | na pliku, przestrzeni nazw albo deklaracji: dopisuje `use fqn;` w przestrzeni nazw węzła, po ostatnim istniejącym `use` (bez importów: po deklaracji `namespace`, a w pliku bez niej po `<?php` i `declare`); gdy import o tej nazwie pełnej i aliasie już istnieje, nie tworzy edycji; inny import albo deklaracja w tej przestrzeni nazw pod tą samą nazwą krótką jest błędem `symbol-exists`; ten sam import podany kilka razy w jednym zbiorze zmian daje jedną deklarację `use`; dyrektywa dopisuje importy klas (nie `use function` ani `use const`); plik z kilkoma przestrzeniami nazw jako cel i napis, który nie jest nazwą kwalifikowaną, są błędem `not-applicable`; postać danych: `addImport: Fqn` albo `addImport: { fqn, alias }`, także w pliku reguł | — |
| `wrap(szablon)`, `unwrap()` | owija węzeł szablonem; zastępuje węzeł jego zawartością: wywołanie z jednym argumentem wyrażeniem argumentu, instrukcję sterującą bez `else` jej ciałem (instrukcje ciała dostają wcięcie zastępowanej instrukcji według reguł tekstu wieloliniowego z rozdziału 5.1) | `wrap()`, `unwrap()` |
| `text(string)` | podmienia tekst źródłowy węzła bez interpretacji | `text()` |
| `mutate(Closure)` | funkcja dostaje natywny węzeł do zmiany w miejscu (rozdział 4.5) | — |

`attr('extends', …)` i `attr('implements', …)` działają na klasie, interfejsie i wyliczeniu: napis albo lista ustawia klauzulę, `null` ją usuwa; `extends` stoi przed `implements` niezależnie od kolejności dyrektyw.

Kilka zmian modyfikatorów jednego węzła w jednym zatwierdzeniu liczy się łącznie: `removeFlag('private')->addFlag('protected')` daje `protected`. Dwie różne widoczności dodane jednemu węzłowi oraz dodanie i usunięcie tego samego modyfikatora są błędem `edit-conflict`.

Dyrektywa, której stan docelowy jest równy stanowi faktycznemu węzła, nie tworzy edycji. Dla metody bez modyfikatora widoczności `addFlag('public')` i `attr('visibility', 'public')` nie zmieniają pliku.

Dyrektywa, która nie ma zastosowania do węzła, jest błędem `not-applicable`:

- dyrektywa bez znaczenia dla rodzaju: `attr('returns', …)` na klasie, `rename()` na `if`, `prepend()` na `string`;
- `unwrap()` na wywołaniu z liczbą argumentów inną niż 1, na `if` z gałęzią `else` albo `elseif` i na `try`;
- `addFlag()`, `removeFlag()`, `toggleFlag()` flagi, która nie jest modyfikatorem;
- `attr('value', null)` na `const`;
- `addFlag('abstract')`, `removeFlag('abstract')` i `toggleFlag('abstract')` na metodzie (zmiana wymaga dodania albo usunięcia ciała; na klasie dyrektywy działają);
- `before()`, `after()`, `remove()` i `unwrap()` na instrukcji, która jest ciałem konstrukcji bez klamr (`if ($d) log();`, `else if (…) {…}`), oraz `prepend()`, `append()` i `unwrap()` na instrukcji, której ciało nie ma klamr;
- zmiana typu albo modyfikatora na pozycji deklaracji grupowej, która ma więcej niż jedną pozycję (`public $a, $b;`), także wtedy, gdy selekcja obejmuje wszystkie pozycje;
- usunięcie jedynego modyfikatora właściwości (`attr('visibility', null)` albo `removeFlag('public')` na `public $x;`).

Błąd `not-applicable` dla dowolnego węzła selekcji odrzuca dyrektywę dla całej selekcji. Zgłasza go wywołanie dyrektywy (rozdział 5.4); do zbioru zmian nic nie trafia, a migawka zostaje bez zmian.

`rename()` i wstawka `{{name}}` używają nazwy węzła w postaci z dokumentu 02, rozdział 3.3: nazwa `variable`, `param` i `property` nie zawiera znaku `$`.

`rename()` zmienia tylko węzły selekcji. Nie szuka odwołań. Zmianę nazwy z odwołaniami robi `renameSymbol()` (rozdział 7.1).

Szablon tekstowy przyjmuje wstawki:

| Wstawka | Wartość |
|---|---|
| `{{self}}` | tekst źródłowy węzła |
| `{{name}}` | nazwa węzła |
| `{{@rola}}`, `{{@rola[n]}}` | tekst dziecka w roli; `n` od 1, jak w `:nth()` i atrybucie `index`; bez indeksu dla roli z wieloma dziećmi: tekst źródłowy od początku pierwszego do końca ostatniego dziecka |
| `{{przechwycenie}}` | tekst węzła przechwyconego przez `:as()` |
| `{{atrybut}}` | atrybut węzła ze słownika albo pole `file`, `kind` (`{{line}}`, `{{fqn}}`, `{{type}}`); lista drukuje się z separatorem `, ` |
| `{{przechwycenie.atrybut}}` | atrybut węzła przechwyconego (`{{c.name}}`) |

Reguły szablonu:

1. Rozwinięcie jest jednoprzebiegowe: tekst wstawiony przez wstawkę nie jest ponownie rozwijany.
2. Dosłowny ciąg `{{` zapisuje się `\{{`.
3. Błąd `bad-template` zgłaszają: nieznana wstawka, indeks poza zakresem, rola bez dzieci, `{{name}}` na węźle bez nazwy.
4. Nazwy `self` i `name` są zastrzeżone dla wstawek; przechwycenie nie może ich nosić (dokument 02, rozdział 3.6).
5. Przechwycenie ma pierwszeństwo przed atrybutem o tej samej nazwie: przy `:as(line)` wstawka `{{line}}` daje tekst przechwyconego węzła.
6. Błąd `bad-template` zgłaszają także: `{{atrybut}}` na węźle, który tego atrybutu nie ma, i `{{przechwycenie.atrybut}}` z przechwyceniem, którego dopasowanie nie zawiera.

Funkcja zamiast szablonu:

```php
$ws->find('iconv()[args=3]')->replaceWith(
    fn (Hit $m) => sprintf('Text::convert(%s, from: %s, to: %s)',
        $m->node->child('args', 2)->text(),
        $m->node->child('args', 0)->text(),
        $m->node->child('args', 1)->text())
);
```

### 4.2 Dyrektywy jako dane

Ta sama zmiana zapisana bez kodu PHP, do użycia z wiersza poleceń i z plików reguł:

```php
$ws->find('function#sum/param[type=int]')->apply([
    ['op' => 'attr', 'key' => 'type', 'value' => 'float'],
]);
```

```yaml
# octant.yaml
rules:
  - id: sum-float
    select: 'function#sum/param[type=int]'
    do:
      - attr: { type: float }

  - id: no-iconv-in-static
    select: 'method.static//iconv()'
    message: 'iconv() w metodzie statycznej: {{self}}'
    severity: warning          # reguła bez "do" tylko raportuje
```

Plik reguł daje zewnętrzne reguły analizy (raport) i przepisywania (`do`) w jednym formacie.

Budowa pliku reguł:

1. Plik jest mapą z jednym kluczem `rules`, którego wartością jest lista reguł.
2. Reguła ma klucze `id`, `select`, `do`, `message`, `severity` i żadnych innych. `id` i `select` są obowiązkowe, `id` jest unikalne w pliku. Reguła ma `do` albo `message`, albo oba.
3. `do` jest listą dyrektyw w postaci skróconej (`attr: { type: float }`, `rename: make`, `remove: true`). Postać z kluczem `op` i dyrektywa `mutate` nie są dozwolone w pliku reguł.
4. Wartość atrybutu w `attr` jest napisem albo `null`. Liczba i wartość logiczna YAML są błędem: parsery YAML nie zachowują ich zapisu (`0.0`, `1e3`), a wartość atrybutu jest tekstem źródłowym. Poprawny zapis to `default: '0.0'`.
5. `severity` ma wartość `error`, `warning` albo `info`; wartość domyślna to `warning`. W bibliotece jest to enum `Octant\Rules\Severity`.
6. Naruszenie punktów 1–5 i niepoprawny YAML są błędem `bad-rules`.

Wykonanie pliku reguł:

1. Kontrola budowy wszystkich reguł, potem kompilacja wszystkich selektorów, potem wykonanie. Błąd budowy albo selektora w dowolnej regule oznacza, że żadna reguła się nie wykonuje.
2. Reguły wykonują się w kolejności z pliku. Po każdej regule z `do` następuje `commit()`, więc następna reguła widzi kod po zmianie. Dwie reguły zmieniające ten sam węzeł nie dają `edit-conflict`; konflikt jest możliwy tylko między dyrektywami jednej reguły.
3. Reguła z `message` dodaje do raportu jeden wpis na dopasowanie: `rule`, `severity`, `file`, `line`, `message`. Węzły `file` i `dir` nie mają `line`. Szablon `message` rozwija się dla każdego dopasowania z osobna, na kodzie sprzed zmiany tej reguły; numer linii pochodzi z migawki, na której reguła się wykonała.
4. Błąd wykonania reguły (`not-applicable`, `edit-conflict`, `version`, `syntax-after-edit`) przerywa plik. Obszar roboczy wraca do migawki sprzed pierwszej reguły i nic nie jest zapisywane.
5. W bibliotece plik reguł wykonuje `$ws->applyRules(RuleSet::fromFile('octant.yaml'))`; wynik to `RuleReport` z wpisami raportu i listą zmienionych plików. Niezatwierdzony zbiór zmian jest zatwierdzany przed pierwszą regułą.

### 4.3 Migawka i zbiór zmian

1. Modyfikacja nie zmienia pliku ani drzewa. Dopisuje edycje do zbioru zmian obszaru roboczego.
2. Wszystkie węzły i zakresy odnoszą się do bieżącej migawki. Kolejne zapytania widzą kod sprzed zmian.
3. `commit()` nakłada zbiór zmian i tworzy nową migawkę. Następne zapytania widzą kod po zmianach. Selekcja niezmaterializowana wykonuje się na nowej migawce. Węzły i selekcje zmaterializowane w starszej migawce zgłaszają błąd `stale-node` przy próbie modyfikacji: selekcja, na której wykonano dyrektywę przed `commit()`, nie przyjmuje dyrektywy po `commit()`.
4. `write()`, `dump()` i `diff()` wykonują `commit()`, jeżeli zbiór zmian nie jest pusty.

Zmiany zależne od siebie wymagają `commit()` między nimi:

```php
$ws->find('class#Foo/method#create')->rename('make');
$ws->commit();
$ws->find('class#Foo/method#make')->addFlag('static');
```

### 4.4 Zapis

| Metoda | Działanie |
|---|---|
| `diff(): string` | zunifikowany diff wszystkich zmienionych plików; niczego nie zapisuje |
| `dump(): array<string,string>` | mapa ścieżka → nowa treść zmienionych plików; niczego nie zapisuje |
| `write()` | zapisuje zmienione pliki w miejscu |
| `write(root: '/tmp/out')` | zapisuje pod innym korzeniem z zachowaniem ścieżek względnych |
| `write(root: '/tmp/out', all: true)` | zapisuje pod innym korzeniem także pliki niezmienione |
| `changes(): ChangeSet` | edycje do własnego przetworzenia (plik, bajt początku, bajt końca, nowy tekst) |
| `reset()` | porzuca niezatwierdzony zbiór zmian |

`diff()`, `dump()` i `write()` podają pliki w kolejności dokumentu (dokument 02, rozdział 3.8): ścieżki porównuje się segment po segmencie, więc `a/z.php` poprzedza `a.php`.

Zapis pliku: plik tymczasowy w katalogu docelowym, potem `rename()`. Zapis zachowuje uprawnienia, znak końca linii, kodowanie i znacznik BOM pliku źródłowego.

Użytkownik, który chce sam przetworzyć drzewo, używa `natives()` albo `mutate()` i nie wywołuje `write()`.

### 4.5 Zmiana natywnego AST w miejscu

```php
$ws->find('method.static')->mutate(function (PhpParser\Node\Stmt\ClassMethod $m): void {
    $m->flags &= ~PhpParser\Modifiers::STATIC;
});
```

Wtyczka wykonuje `mutate()` na kopii drzewa pliku i drukuje plik z zachowaniem formatowania (technika b z rozdziału 5.2). Wynik trafia do zbioru zmian jako edycje tego pliku. Plik zmieniany przez `mutate()` nie może mieć w tym samym zatwierdzeniu edycji z dyrektyw; taki zbiór zmian jest błędem `mutate-conflict`.

Reguły `mutate()`:

1. Domknięcie wykonuje się w chwili wywołania `mutate()`, raz dla każdego węzła selekcji, w kolejności dokumentu. Kolejne `mutate()` na tym samym pliku przed zatwierdzeniem działa na tej samej kopii drzewa i widzi zmiany poprzedniego; plik drukuje się raz.
2. Węzeł selekcji bez węzła natywnego (`file`, `dir`, `line`, `comment`) daje błąd `not-applicable` dla całej selekcji, zgłaszany przez wywołanie; żadne domknięcie się wtedy nie wykonuje.
3. Wyjątek rzucony przez domknięcie przechodzi do wywołującego bez zmiany. Kopia drzewa wraca do stanu sprzed tego wywołania `mutate()`.
4. Mutacja, która nie zmienia wydruku pliku, nie tworzy edycji i nie powoduje `mutate-conflict`.
5. `mutate-conflict` dotyczy pliku, nie węzła. Zgłasza go zatwierdzenie; migawka się nie zmienia, a zbiór zmian zostaje w całości, tak jak przy innych błędach zatwierdzenia (rozdział 5.3).
6. Drukarka dostaje ustawienia pliku: znak końca linii pliku (`\n` albo `\r\n`), wcięcie wykryte w pliku (tabulator albo liczba spacji) i wersję języka pliku. Wtyczka PHP przekazuje je jako opcje `newline`, `indent` i `phpVersion` drukarki nikic/php-parser.
7. Edycje powstają po jednej na węzeł selekcji (dla węzłów zagnieżdżonych: na węzeł zewnętrzny): zakres to zakres węzła, tekst to jego wydruk. Jeżeli domknięcie zmieniło tekst poza zakresem swojego węzła, plik dostaje jedną edycję całej treści. Węzły w zakresie edycji liczą się w kontroli wersji (rozdział 5.3, krok 5) jako wstawione; kontrolę i błąd `version` wykonuje zatwierdzenie.
8. `mutate()` na węźle, który wcześniejsza mutacja tego samego zatwierdzenia usunęła albo zastąpiła, jest błędem `stale-node`.
9. Edycje z `mutate()` powstają przy zatwierdzeniu; `changes()` nie pokazuje ich wcześniej.
10. Wydruk dziedziczy ograniczenia drukarki nikic/php-parser: nie dodaje nawiasów, gdy mutacja zmienia priorytet operatorów (`!` na `$a && $b` daje `!$a && $b`), a przy usuwaniu instrukcji komentarz na końcu linii może zostać albo zniknąć.

## 5. Nakładanie zmian

### 5.1 Model

Rdzeń zna jedną postać zmiany: **edycję tekstową** `(plik, bajt początku, bajt końca, nowy tekst)`. Dyrektywę na edycje tekstowe tłumaczy edytor wtyczki języka. Przykład dla PHP:

| Dyrektywa | Edycja |
|---|---|
| `attr('type','float')` na `param` z typem | zastąpienie zakresu węzła typu tekstem `float` |
| `attr('type','float')` na `param` bez typu | wstawienie `float ` przed pierwszym z tokenów `&`, `...`, `$zmienna` parametru (po modyfikatorach promocji) |
| `attr('type','int')` na `property` bez typu | wstawienie `int ` przed zmienną pierwszej pozycji deklaracji |
| `attr('type','int')` na `const` bez typu | wstawienie `int ` bezpośrednio po słowie `const` i białych znakach po nim |
| `attr('type', null)` | usunięcie zakresu typu i białych znaków po nim |
| `attr('returns', null)` | usunięcie tekstu od końca nawiasu zamykającego listę parametrów (dla domknięcia z `use`: nawiasu `use`) do końca typu zwracanego, czyli `: typ` |
| `attr('default', x)` na `param` albo `property` bez wartości domyślnej | wstawienie ` = x` bezpośrednio po nazwie |
| `attr('default', x)` na węźle z wartością domyślną | zastąpienie zakresu wyrażenia wartości |
| `attr('default', null)` | usunięcie tekstu od końca nazwy do końca wyrażenia wartości, czyli ` = wartość` |
| `attr('returns','int')` na `function-like` bez typu zwracanego | wstawienie `: int` bezpośrednio po nawiasie zamykającym listę parametrów (dla domknięcia z `use` po nawiasie zamykającym `use`) |
| `attr('visibility', v)` na węźle z modyfikatorem widoczności | zastąpienie modyfikatora; na właściwości `var $x;` zastąpienie słowa `var` |
| `attr('visibility', v)` na węźle bez modyfikatora widoczności, `addFlag(f)` | wstawienie tekstu `modyfikator ` (modyfikator i jedna spacja) w miejscu wynikającym z kolejności modyfikatorów: `abstract` albo `final`, widoczność, `static`, `readonly`; modyfikatory już zapisane zostają na swoich miejscach |
| `removeFlag(f)`, `attr('visibility', null)` | usunięcie modyfikatora i białych znaków po nim |
| `rename(x)` na deklaracji albo użyciu | zastąpienie zakresu nazwy; dla `variable`, `param`, `property` znak `$` zostaje |
| `rename(x)` na `call.static` | zastąpienie nazwy metody |
| `rename(x)` na wywołaniu z nazwą kwalifikowaną (`\App\helper()`) | zastąpienie ostatniego segmentu nazwy |
| `rename(x)` na `import` | z aliasem: zastąpienie aliasu; bez aliasu: zastąpienie ostatniego segmentu importowanej nazwy |
| `rename(x)` na `namespace` | zastąpienie całej nazwy |
| `remove()` na elemencie listy (`param`, `arg`, `array-item`, pozycja deklaracji grupowej właściwości albo stałych, pozycja listy `use`, `annotation` w grupie `#[A, B]`) | usunięcia elementów jednej listy wyznacza się łącznie dla całego zatwierdzenia: ciąg kolejnych usuwanych elementów usuwa się razem z separatorem po ostatnim elemencie ciągu; ciąg, który kończy listę, usuwa się razem z separatorem przed pierwszym elementem ciągu; usunięcie wszystkich elementów usuwa cały tekst między ogranicznikami listy, razem z przecinkiem końcowym, i zostawia pustą listę; separator to przecinek i białe znaki do następnego elementu, a dla ciągu kończącego listę tekst od końca poprzedniego elementu do początku pierwszego elementu ciągu (przecinek końcowy listy, jeżeli był, zostaje) |
| `remove()` na jedynej pozycji deklaracji grupowej (`public $a;`, `use A\B;`) albo na wszystkich jej pozycjach | usunięcie całej deklaracji, jak instrukcji |
| `remove()` na jedynej `annotation` grupy | usunięcie całego `#[…]`, jak instrukcji |
| `remove()` na instrukcji albo składowej klasy stojącej samodzielnie w swoich liniach | usunięcie tych linii i komentarza dokumentującego nad nimi |
| `remove()` na instrukcji dzielącej linię z inną instrukcją | usunięcie zakresu instrukcji i białych znaków po niej; dla ostatniej instrukcji w linii — białych znaków przed nią zamiast po niej; reszta linii zostaje |
| `remove()` na `else`, `elseif`, `case`, `catch`, `finally`, `comment`, `doc` | węzeł zajmujący całe linie: usunięcie tych linii; inaczej usunięcie zakresu węzła i białych znaków przed nim |
| `before(x)` na instrukcji albo składowej klasy | jeżeli przed kotwicą w jej linii stoją tylko białe znaki: wstawienie na początku linii kotwicy tekstu `wcięcie kotwicy + x + znak końca linii`; inaczej wstawienie `x ` (tekst i spacja) bezpośrednio przed kotwicą |
| `after(x)` na instrukcji albo składowej klasy | jeżeli po kotwicy do końca linii stoją tylko białe znaki albo komentarz: wstawienie na początku następnej linii tekstu `wcięcie kotwicy + x + znak końca linii` (komentarz zostaje w linii kotwicy); inaczej wstawienie ` x` (spacja i tekst) bezpośrednio po kotwicy; jeżeli linia kotwicy jest ostatnią linią pliku i nie ma znaku końca linii: wstawienie na końcu pliku tekstu `znak końca linii + wcięcie kotwicy + x`, bez końcowego znaku końca linii |
| `before(x)` na elemencie listy | wstawienie `x, ` bezpośrednio przed elementem; w liście, której elementy stoją w osobnych liniach: wstawienie na początku linii kotwicy tekstu `wcięcie kotwicy + x + , + znak końca linii` |
| `after(x)` na elemencie listy | wstawienie `, x` bezpośrednio po elemencie; w liście, której elementy stoją w osobnych liniach: wstawienie bezpośrednio po elemencie tekstu `, + znak końca linii + wcięcie kotwicy + x` (przecinek końcowy po kotwicy, jeżeli był, zostaje po nowym elemencie) |
| `prepend(x)`, `append(x)` w roli `body` albo `then` | jak `before(x)` na pierwszej albo `after(x)` na ostatniej instrukcji ciała: nowa linia z wcięciem tej instrukcji; `prepend(x)` wstawia przed zakresem deklaracji pierwszej składowej, czyli przed jej komentarzem dokumentującym i atrybutami `#[…]`, a komentarz w linii ostatniej instrukcji zostaje przy niej; puste ciało `{}` rozwija się do trzech linii, a nowa linia dostaje wcięcie deklaracji powiększone o jednostkę wcięcia pliku; w pustym ciele z klamrami w osobnych liniach nowa linia z tym samym wcięciem trafia między klamry |
| `prepend(x)`, `append(x)` w roli listy (`params`, `args`, `items`) | jak `before()` na pierwszym albo `after()` na ostatnim elemencie; lista pusta dostaje sam tekst `x`; w liście, której elementy stoją w osobnych liniach, nowy element dostaje własną linię z wcięciem sąsiada, a przecinek końcowy zostaje, jeżeli był |
| `unwrap()` | zastąpienie zakresu węzła tekstem zawartości; edytor dodaje nawiasy wokół zawartości, gdy zachodzą oba warunki: (1) zawartość nie jest wyrażeniem pierwotnym, czyli nie jest zmienną, literałem, wywołaniem, węzłem `member` ani `index`, tablicą, `new` z nawiasami argumentów ani wyrażeniem już zapisanym w nawiasach; (2) zastępowany węzeł jest operandem innego wyrażenia, czyli nie jest prawą stroną przypisania, wyrażeniem argumentu, wartością elementu tablicy, wyrażeniem instrukcji `expression-statement` ani wartością `return` |
| `replaceWith(węzeł)` | wydruk węzła drukarką wtyczki, dopasowanie wcięcia, zastąpienie zakresu |

Zakres deklaracji dla `before()`, `remove()` i `replaceWith()` zaczyna się od pierwszej linii komentarza dokumentującego albo atrybutów `#[…]` stojących w liniach przed deklaracją: `before(x)` wstawia tekst przed komentarzem i atrybutami, `remove()` i `replaceWith()` obejmują je.

Jednostka wcięcia pliku to wcięcie pierwszej wciętej linii pliku, która nie leży wewnątrz komentarza ani napisu (linia ` * tekst` komentarza blokowego się nie liczy); plik bez takiej linii ma jednostkę 4 spacji.

Tekst wieloliniowy w `before()`, `after()`, `replaceWith()`, `wrap()`, `prepend()`, `append()`:

1. Wcięcie kotwicy dostaje każda linia szablonu poza pierwszą linią tekstu wstawianego w środek linii. Edytor dodaje wcięcie przed rozwinięciem wstawek.
2. Tekst wstawki (`{{self}}`, `{{@rola}}`, przechwycenie) traci wcięcie bezwzględne swojego węzła. Druga i dalsze linie tekstu wstawki dostają wcięcie linii szablonu, w której stoi wstawka, powiększone o wcięcia względne między liniami wstawki.
3. Pusta linia nie dostaje wcięcia.

Edycja jest trójką (plik, zakres półotwarty w bajtach, nowy tekst). Wstawienie ma zakres pusty. Pliki przetwarza się jako ciągi bajtów; znacznik BOM i znaki końca linii (`\n`, `\r\n`) zostają bez zmian, a tekst wstawiany dostaje znak końca linii pliku.

Wymaganie wobec parsera: każdy węzeł ma bajt początku i końca. Parser nie musi dawać drzewa bezstratnego.

### 5.2 Porównanie technik zapisu

| Technika | Opis | Zachowanie formatowania | Wymaganie |
|---|---|---|---|
| a. wydruk całego AST | drukarka generuje plik od nowa | nie | drukarka |
| b. wydruk zachowujący formatowanie | drukarka porównuje zmienione drzewo z oryginalnym i tokenami | tak, poza zmienionymi węzłami | parser z tokenami i pozycjami |
| c. drzewo bezstratne | białe znaki i komentarze są częścią drzewa | tak | parser bezstratny |
| d. edycje tekstowe na zakresach | zmiana to podmiana bajtów w oryginalnym tekście | tak, bajt w bajt poza zakresem edycji | pozycje bajtowe węzłów |

Rekomendacja: technika d w rdzeniu, technika b jako dodatkowa droga wtyczki PHP dla `mutate()`. Technika d działa z każdym parserem, który podaje pozycje, więc nie wiąże rdzenia z jednym językiem. Szczegóły parserów i ograniczenia technik: `research/03-parsery-i-zapis.md`.

### 5.3 Algorytm zatwierdzenia

Dla każdego pliku ze zbioru zmian:

1. Posortować edycje według bajtu początku.
2. Znormalizować i wykryć konflikty (zakresy `[a, b)`):
   - dwie identyczne edycje o niepustym zakresie → jedna; identyczne wstawienia zostają oba (dwa wywołania `before('a();')` wstawiają tekst dwa razy);
   - usunięcie w całości wewnątrz innego usunięcia → usunięcie wewnętrzne jest pomijane, a raport zatwierdzenia je wymienia;
   - dwa usunięcia o zakresach częściowo zachodzących albo stykających się → jedno usunięcie o zakresie będącym sumą;
   - wstawienie w punkcie `p` leży wewnątrz edycji `[a, b)` tylko wtedy, gdy `a < p < b`; wstawienie w `p = a` albo `p = b` jest poza nią i zostaje (przypadek: `before()` i `replaceWith()` na tym samym węźle);
   - edycja w całości wewnątrz zakresu usuwanego albo zastępowanego przez inną edycję → edycja wewnętrzna jest pomijana, a raport zatwierdzenia ją wymienia;
   - dwie edycje niepuste o zakresach częściowo zachodzących, z których co najmniej jedna nie jest usunięciem → błąd `edit-conflict`;
   - dwa zastąpienia tego samego zakresu różnym tekstem → błąd `edit-conflict`;
   - edycje o tym samym początku: najpierw wstawienia w kolejności dodania do zbioru zmian, potem edycja niepusta.
3. Nałożyć edycje od końca pliku do początku.
4. Sprawdzić strażnika: treść pliku na dysku ma ten sam skrót co treść odczytana do migawki przy pierwszym użyciu pliku; inaczej błąd `file-changed`. Wcześniejsze `commit()` bez `write()` nie zmienia treści odniesienia, więc kolejne zatwierdzenia tego samego pliku są dozwolone.
5. Sparsować wynik wtyczką języka w wersji języka pliku i sprawdzić wersję wstawionych konstrukcji (rozdział 6.3). Wynik, który się nie parsuje, edytor parsuje ponownie najnowszą wersją języka: jeżeli to parsowanie się udaje, a wstawione węzły mają rodzaj, flagę albo typ spoza wersji pliku, zatwierdzenie zgłasza błąd `version`; w przeciwnym razie błąd `syntax-after-edit`. Plik z błędem nie wchodzi do nowej migawki; błąd podaje nazwę pliku, edycje i komunikat parsera. Kontrola wyniku obejmuje składnię przyjmowaną przez parser wtyczki, nie reguły kompilacji języka: wynik, który parser przyjmuje, a kompilator PHP odrzuca (`public readonly $n;` bez typu, metoda bez ciała i bez `abstract`), przechodzi zatwierdzenie.
6. Zapisać nową treść w migawce.

Zatwierdzenie jest atomowe na poziomie obszaru roboczego: błąd w jednym pliku zostawia starą migawkę i pełny zbiór zmian.

### 5.4 Błędy modyfikacji

Kody błędów są w bibliotece enumami: `SelectorErrorCode`, `EditErrorCode`, `RuleErrorCode`, `CliErrorCode` (wspólny interfejs `Octant\ErrorCode`). Pole `errorCode` wyjątku ma typ enuma, a `errorCode->value` daje napis z tabel tego dokumentu.

| Kod | Sytuacja | Zgłasza |
|---|---|---|
| `not-applicable` | dyrektywa nie ma zastosowania do węzła (rozdział 4.1) | dyrektywa |
| `bad-template` | błąd szablonu (rozdział 4.1) | dyrektywa |
| `stale-node` | dyrektywa na węźle starej migawki (rozdział 4.3) | dyrektywa |
| `version` | dyrektywa albo wstawiony tekst wprowadza konstrukcję niedostępną w wersji języka pliku (rozdział 6.3) | dyrektywa albo zatwierdzenie |
| `edit-conflict` | edycje jednego pliku są sprzeczne (rozdział 5.3, krok 2) | zatwierdzenie |
| `mutate-conflict` | plik ma w jednym zatwierdzeniu `mutate()` i edycje z dyrektyw (rozdział 4.5) | zatwierdzenie |
| `file-changed` | plik zmieniony na dysku poza biblioteką (rozdział 5.3, krok 4) | zatwierdzenie |
| `bad-rules` | plik reguł ma niepoprawną budowę (rozdział 4.2) | wczytanie pliku reguł |
| `symbol-exists` | `renameSymbol()`: nowa nazwa koliduje z symbolem albo przekierowuje odwołanie (rozdział 7.1) | dyrektywa |
| `ambiguous-reference` | `renameSymbol()` z `Unresolved::Fail`, gdy istnieją odwołania możliwe (rozdział 7.1) | dyrektywa |
| `syntax-after-edit` | wynik nie parsuje się w żadnej wersji języka albo nie parsuje się z przyczyny innej niż wersja (rozdział 5.3, krok 5) | zatwierdzenie |
Uzupełnienia przyjęte w implementacji etapu 5:

- „Wstawiony węzeł” w kontroli wersji (rozdział 5.3, krok 5) to węzeł, którego zakres leży w całości we wstawionym tekście.
- Wersję typowanej właściwości (PHP 7.4) i typowanej stałej (PHP 8.3) sprawdza edytor PHP.
- `before()`, `after()` i `remove()` na pozycji deklaracji grupowej: przy jednej pozycji działają na całej deklaracji jak na instrukcji, przy kilku na pozycji jako elemencie listy.
- `remove()` na wyrażeniu, które nie jest elementem listy, jest błędem `not-applicable`.
- `{{` bez poprawnej wstawki jest błędem `bad-template`.
- `unwrap()` na instrukcji z pustym ciałem działa jak `remove()`.
- `after()` bierze wcięcie z pierwszej linii kotwicy.
- `text()` obsługuje rdzeń, także w pliku bez wtyczki języka; pozostałe dyrektywy w takim pliku są błędem `not-applicable`.
- Zatwierdzenie, które nie zmienia treści żadnego pliku, zostawia bieżącą migawkę; selekcje pozostają aktualne.
- Składnia z dwukropkiem (`if (…):`) jest listą instrukcji bez klamr: `before()`, `after()` i `remove()` na jej instrukcjach działają, a `prepend()` i `append()` do pustego ciała są błędem `not-applicable`.

## 6. Architektura

### 6.1 Warstwy

```
┌─────────────────────────────────────────────────────────────────┐
│ wejścia: API funkcyjne │ selektor tekstowy │ plik reguł │ CLI   │
├─────────────────────────────────────────────────────────────────┤
│ rdzeń (bez wiedzy o językach)                                   │
│  lekser i parser selektorów → Selector                          │
│  walidator względem schematów                                   │
│  planista (odsiew plików, wybór strategii)                      │
│  silnik dopasowania                                             │
│  Workspace, Snapshot, Selection, Hit                            │
│  ChangeSet, zatwierdzenie, zapis                                │
│  pamięć podręczna i indeks                                      │
├─────────────────────────────────────────────────────────────────┤
│ kontrakt wtyczki języka: Language, Schema, Tree, Node, Editor   │
├───────────────┬───────────────┬───────────────┬─────────────────┤
│ wtyczka php   │ wtyczka js/ts │ wtyczka python│ …               │
│ nikic/php-    │ (parser do    │               │                 │
│ parser        │ wyboru)       │               │                 │
└───────────────┴───────────────┴───────────────┴─────────────────┘
        opcjonalnie: dostawcy semantyki (nazwy, typy, odwołania)
```

Rdzeń nie importuje żadnej klasy parsera. Zależność od `nikic/php-parser` ma wyłącznie pakiet wtyczki PHP.

### 6.2 Kontrakt wtyczki języka

```php
interface Language
{
    public function id(): string;                              // 'php'
    public function aliases(): array;                          // ['php5', 'phtml']
    public function detect(FileInfo $file): bool;              // rozszerzenie, shebang, nagłówek
    public function versions(): VersionRange;                  // obsługiwane wersje języka
    public function resolveVersion(FileInfo $file, ProjectContext $ctx): string;
    public function schema(string $version): Schema;
    public function parse(Source $source, string $version, ParseOptions $opt): Tree;
    public function editor(): ?Editor;                         // null: wtyczka obsługuje tylko zapytania
    public function printer(string $version): ?Printer;        // węzeł natywny → tekst
}

interface Tree
{
    public function root(): Node;
    public function errors(): array;                           // błędy składni z pozycją
    public function text(): string;
}

interface Node
{
    public function kind(): string;                            // rodzaj ze schematu, także gdy selektor użył rodzaju natywnego
    public function name(): ?string;
    public function flags(): array;                            // list<string>
    public function attr(string $key): mixed;                  // skalar | lista | null
    public function role(): ?string;
    public function range(): Range;
    public function parent(): ?Node;
    public function children(): iterable;                      // w kolejności źródła
    public function child(string $role, int $index = 0): ?Node;
    public function text(): string;
    public function native(): mixed;
}

interface Editor
{
    // Dopisuje do paczki edycje dyrektywy dla jednego dopasowania; Hit, bo wstawki szablonu czytają przechwycenia.
    public function translate(Hit $hit, Directive $directive, EditBatch $batch): void;
    // Usunięcia elementów list jednego pliku, wyznaczane łącznie dla całego zatwierdzenia (rozdział 5.1).
    /** @return list<array{int, int}> */
    public function listRemovals(array $nodes): array;
    // Edycje dla łącznej zmiany modyfikatorów jednego węzła (rozdział 4.1).
    public function flagEdits(TreeNode $node, array $add, array $remove): array;
    // Kontrola wyniku: składnia w wersji pliku i wersja wstawionych konstrukcji (rozdział 5.3, krok 5).
    public function check(FileNode $file, array $inserted): void;
}
```

`Schema` jest danymi, nie kodem:

```php
$schema->kinds();        // nazwa → {nadrzędny, graniczny, od wersji, ma nazwę, rozróżnia wielkość liter}
$schema->flags($kind);   // nazwa → {od wersji}
$schema->attrs($kind);   // nazwa → {typ: string|int|date|list, od wersji, zapisywalny}
$schema->types();        // nazwa typu wbudowanego albo forma typu → {od wersji}
$schema->roles($kind);   // nazwa → {wiele: bool}
$schema->pseudos();      // nazwa → {typy argumentów, funkcja testu}
$schema->namespaceSeparator();
```

`types()` podaje wersję, od której istnieje nazwa typu wbudowanego (`mixed`, `never`, `static` jako typ zwracany) albo forma typu (unia, przecięcie, DNF, samodzielne `null`, `false`, `true`). Rodzaj swoisty dla języka podaje w `kinds()` swój rodzaj nadrzędny ze słownika wspólnego (`echo` → `statement`).

Ze schematu korzystają: walidator selektorów, generator dokumentacji i adnotacji `@method`, podpowiedzi w komunikatach błędów, planista (które rodzaje mogą wystąpić pod którymi) i zestaw testów zgodności.

Węzeł `Node` jest widokiem na węzeł natywny. Wtyczka może tworzyć węzły wirtualne, których parser nie ma: `comment` (w nikic/php-parser komentarze są atrybutami węzłów, nie węzłami), `namespace` w językach z deklaracją przestrzeni nazw bez bloku, `line`. Węzeł wirtualny musi mieć zakres.

### 6.3 Wersje języka

Źródła wersji, od najwyższego priorytetu:

1. nadpisanie na plik albo glob: `->language('php', version: '7.4', paths: 'legacy/**')`;
2. nadpisanie na obszar roboczy: `->language('php', version: '8.2')`;
3. znacznik w pliku, jeżeli język go ma (Dart: `// @dart=2.19`);
4. manifest pakietu znaleziony najbliżej pliku w górę drzewa katalogów, więc pakiet w `vendor` dostaje wersję z własnego manifestu (PHP: `composer.json`, najpierw `config.platform.php`, potem `require.php`; Python: `pyproject.toml`; Rust: `Cargo.toml`; C#: plik projektu; Dart: `pubspec.yaml`; Java: konfiguracja budowania);
5. najnowsza wersja obsługiwana przez wtyczkę.

Zakres wersji w manifeście (`"php": "^8.1"`) daje wersję minimalną (`8.1`) i maksymalną (najnowsza dopuszczona przez zakres i obsługiwana przez wtyczkę). Dla zakresu z alternatywą (`"^7.4 || ^8.0"`) wersją minimalną jest najniższa dolna granica (`7.4`). Atrybut `lang-version` i test `:lang()` używają wersji minimalnej: kod musi działać na najstarszej dopuszczonej wersji. Wersja maksymalna jest dostępna jako atrybut `lang-version-max`. Nadpisanie (punkty 1 i 2) i `config.platform.php` podają wersję dokładną: `lang-version` i `lang-version-max` są wtedy równe.

Skutki wersji:

| Obszar | Zachowanie |
|---|---|
| parsowanie | język, w którym wersja zmienia słowa kluczowe (PHP, Rust, Python): wtyczka parsuje wersją minimalną (PHP: `ParserFactory::createForVersion(PhpVersion)`), a po błędzie składni ponawia wersją maksymalną i zapisuje to w raporcie; plik zachowuje `lang-version` równą wersji minimalnej, więc rodzaj albo flaga spoza tej wersji w nim nie dopasowuje (w trybie ścisłym: błąd); pozostałe języki: najnowsza gramatyka |
| schemat | `schema($version)` zwraca tylko rodzaje, flagi i atrybuty istniejące w tej wersji |
| selektor | `:lang(php>=8.1)`, `file[lang-version<8.0]` |
| modyfikacja | edytor odrzuca błędem `version` dyrektywę, która wstawia konstrukcję niedostępną w wersji minimalnej pliku (np. `addFlag('readonly')` na klasie w pliku PHP 8.1); wartości atrybutów `type` i `returns` sprawdza względem `types()`; nazwę typu wbudowanego z nowszej wersji odrzuca także wtedy, gdy w wersji pliku byłaby poprawną nazwą klasy (`mixed` w PHP 7.4, `never` w PHP 8.0); przy zatwierdzeniu edytor sprawdza rodzaje, flagi i typy wstawionych węzłów względem pól „od wersji” schematu (rozdział 5.3, krok 5), bo parser i drukarka php-parser tego nie robią; kontrola wersji obejmuje wyłącznie rodzaje, flagi i typy ze schematu — konstrukcja, która nie jest żadnym z nich (`throw` jako wyrażenie, `catch` bez zmiennej, `$obj::class`, literał `0o17`), nie jest sprawdzana |
| wydruk węzła | drukarka dostaje wersję docelową |
| pamięć podręczna | wersja języka jest częścią klucza |

Plik, którego nie da się sparsować w ustalonej wersji, obsługuje opcja `onParseError`: `skip` (plik pominięty, wpis w raporcie), `partial` (drzewo częściowe, jeżeli parser je daje), `fail` (wyjątek). Wartość domyślna: `skip` dla zapytań, `fail` dla zatwierdzenia zmian.

Szczegóły dla ośmiu języków: `research/05-indeksowanie-i-wersje.md`, część B.

### 6.4 Rozszerzanie

```php
// pseudoklasa użytkownika (odpowiednik Sizzle.selectors.pseudos)
$ws->extend()->pseudo('long', fn (Node $n, int $min = 50) => $n->attr('lines') > $min);
$ws->find('method:long(80)');      // parametr z wartością domyślną jest argumentem opcjonalnym: 'method:long' też jest poprawne

// alias selektora
$ws->extend()->alias('controllers', 'class#*Controller:not(.abstract)');   // użycie: :controllers; drzewo selektora przechowuje alias pod jego nazwą

// dostawca atrybutów węzłów file
$ws->extend()->fileAttr('git-status', fn (FileInfo $f) => $git->statusOf($f->path));
$ws->find('file[git-status=modified]/class');

// dyrektywa użytkownika
$ws->extend()->directive('deprecate', fn (Node $n, Editor $e, string $since) => /* TextEdit[] */);
```

### 6.5 Wiersz poleceń

```
octant find 'method.static//iconv()' src/                   # plik:linia: tekst
octant find 'class.final' --format=json                     # dopasowania z metadanymi
octant find 'class.final' --format=ast                      # zrzut węzłów
octant count 'file[lines>1000]'
octant apply 'function#sum/param[type=int]' --attr type=float --diff
octant apply 'function#sum/param[type=int]' --attr type=float --write
octant run octant.yaml --diff                              # plik reguł
octant run octant.yaml --write --root=/tmp/out
octant schema php --lang-version=8.2                        # rodzaje, flagi, atrybuty, role
octant explain 'file/class.final#*Factory'                  # zapis tekstowy i plan zapytania
```

Reguły wspólne poleceń:

1. Kod wyjścia: 0 — powodzenie; 1 — `find` i `apply` bez dopasowań albo `run` z co najmniej jednym wpisem raportu `severity: error`; 2 — każdy błąd. `count` kończy się kodem 0 także dla wyniku 0. `apply` z dopasowaniami, które nie dają żadnej edycji, kończy się kodem 0.
2. Przy kodzie 2 standardowe wyjście jest puste, a wyjście błędów zawiera kod błędu. Polecenie buforuje więc wynik do końca wykonania.
3. `find` w formacie domyślnym wypisuje linię `ścieżka:linia: pierwsza linia tekstu węzła`; dla węzłów `file` i `dir` samą ścieżkę. Ścieżki są względne wobec korzenia obszaru roboczego, w kolejności dokumentu.
4. Argumenty po selektorze zawężają obszar roboczy do podanych ścieżek; korzeniem zostaje katalog bieżący.
5. `apply` i `run` bez `--diff` i bez `--write` działają jak z `--diff`. `--write` wypisuje ścieżki zapisanych plików, względne wobec korzenia obszaru roboczego także przy `--root`. `--root` bez `--write` jest błędem.
6. `apply --attr k=v` i `--attr=k=v` są równoważne; opcja może się powtarzać.
7. `run` wypisuje wpisy raportu w postaci `ścieżka:linia: severity [id] komunikat`, przed diffem. `run --write` zapisuje pliki także wtedy, gdy raport zawiera wpis `severity: error` i kod wyjścia wynosi 1.
8. Postać wyjścia `--format=ast`, `schema` i `explain` nie jest w wersji 0.1 określona; teksty są po polsku.
9. Błąd wywołania (nieznane polecenie albo opcja, brak argumentu, ścieżka, która nie istnieje, ścieżka bezwzględna albo z `..`) ma na wyjściu błędów kod `usage`.

## 7. Warstwa semantyczna (opcjonalna)

Dopasowanie składniowe ma granice. Dla PHP:

| Zapytanie | Czego dopasowanie składniowe nie rozstrzyga |
|---|---|
| `iconv()` | `use function Foo\iconv;` — wywołanie innej funkcji o tej samej nazwie krótkiej; funkcja `iconv` zdefiniowana w bieżącej przestrzeni nazw |
| `call.method#save` | klasy obiektu, na którym wywołano `save` |
| `class:extends(Model)` | dziedziczenia pośredniego (`A extends B`, `B extends Model`) |
| `param[type=User]` | która klasa `User`, jeżeli plik ma `use App\Dto\User` |
| `rename()` | odwołań do zmienianej nazwy w innych plikach |

Dostawca semantyki jest osobnym kontraktem. Dodaje atrybuty węzłów i pseudoklasy; nie zmienia składni selektorów.

| Poziom | Co dostarcza | Źródło dla PHP | Koszt |
|---|---|---|---|
| S0 | nic | — | brak |
| S1 | pełne nazwy (`fqn`) deklaracji i odwołań w obrębie pliku | `PhpParser\NodeVisitor\NameResolver` | jedno przejście drzewa pliku |
| S2 | tablica symboli projektu: dziedziczenie, implementacje, odwołania do symboli | indeks poziomu 2 (rozdział 9) | indeks całego projektu |
| S3 | typy wyrażeń | zewnętrzny analizator (np. PHPStan) albo serwer języka | analiza całego projektu |

Wersja 0.1: S1 włączony domyślnie we wtyczce PHP. Atrybut `fqn` wywołania funkcji bez kwalifikacji przyjmuje wartość z `use function`, a przy jej braku nazwę globalną z flagą `.ambiguous-namespace` — PHP rozstrzyga tę nazwę dopiero w czasie wykonania.

Pseudoklasy poziomu S2: `:subtype-of(X)`, `:referenced`, `:unused`; atrybut `refs`; dyrektywa `renameSymbol()`. Reguły w 7.1.

### 7.1 Poziom S2

Stan: zaimplementowane (etap 8 w rozdziale 11); przypadki w zestawie zgodności `semantic`. Wtyczka języka dostarcza symbole i odwołania pliku przez kontrakt `Octant\Semantic\SymbolSource`; tablicę składa rdzeń (`SymbolTable`).

**Tablica symboli.** Powstaje przy pierwszym użyciu pseudoklasy, atrybutu albo dyrektywy poziomu S2, z plików obszaru roboczego (po `include()`/`exclude()`). Nie wymaga włączenia. Z katalogiem `cache()` wpis pliku (deklarowane symbole i odwołania) jest zapisywany w indeksie poziomu 2 i unieważniany skrótem treści tego pliku; tablica jest składana z wpisów przy zapytaniu, więc zmiana jednego pliku nie unieważnia wpisów innych plików. Po `commit()` tablica dotyczy nowej migawki.

Symbole: `class-like` (nazwa pełna), `function` (nazwa pełna), `method` (`Klasa::metoda`), `property` (`Klasa::$nazwa`), `const` klasy (`Klasa::NAZWA`) i poza klasą (nazwa pełna), `enum-case` (`Wyliczenie::Przypadek`).

**Odwołania.** Odwołanie jest rozstrzygnięte, gdy składnia i S1 wskazują jeden symbol:

| Symbol | Odwołania rozstrzygnięte |
|---|---|
| `class-like` | `new`, wywołanie, stała i właściwość statyczna (`A::m()`, `A::C`, `A::$p`), typ parametru, właściwości i zwracany, `extends`, `implements`, użycie traitu, `instanceof`, `catch`, `X::class`, atrybut `#[X]` |
| `function` | wywołanie z nazwą rozwiązaną przez S1; wywołanie z flagą `.ambiguous-namespace` jest odwołaniem rozstrzygniętym do funkcji z bieżącej przestrzeni nazw, jeżeli taka istnieje w tablicy, i wtedy odwołaniem możliwym do funkcji globalnej o tej nazwie (PHP woła ją, gdy plik z funkcją przestrzeni nazw nie jest załadowany); bez funkcji w bieżącej przestrzeni jest odwołaniem rozstrzygniętym do funkcji globalnej; `f(...)` i `A::m(...)` są wywołaniami |
| `method`, `property`, `const` klasy, `enum-case` | dostęp przez `$this`, `self`, `static`, `parent` i przez nazwę klasy (`A::m()`, `A::C`); symbol szuka się w klasie i w jej przodkach z tablicy |

Uzupełnienia tabeli:

- Składową szuka się w klasie, w jej traitach i w przodkach z tablicy (z ich traitami).
- Stała poza klasą ma odwołania według reguły funkcji.
- Wywołanie rekurencyjne jest odwołaniem. Słowa `self`, `static` i `parent` nie są odwołaniami do klasy.
- Odwołanie do składowej klasy spoza tablicy (`Str::slug()`) nie jest odwołaniem do żadnego symbolu.
- Klasa anonimowa i jej składowe nie są symbolami; `:subtype-of()` na klasie anonimowej działa.
- Parametr promowany deklaruje właściwość dla wyszukiwania składowych; węzeł `param` nie jest deklaracją symbolu, więc `renameSymbol()` na nim jest błędem `not-applicable`.
- Rodzina metody to metody o tej samej nazwie, inne niż `private`, w typach połączonych relacjami `extends`, `implements` i użyciem traitu, przechodnio w obu kierunkach (przodkowie, potomkowie, interfejsy potomków, traity). Metoda `private` nie należy do rodziny i niczego nie nadpisuje.
- Przodek spoza obszaru roboczego to dowolny typ łańcucha `extends`/`implements`, którego nie ma w tablicy, bezpośredni albo pośredni.
- Odwołania możliwe przez napis: napis, którego cała treść jest nazwą funkcji z tablicy (krótką albo pełną) albo ma postać `Klasa::metoda`, oraz tablica dwuelementowa `[wyrażenie, 'nazwa']` są odwołaniami możliwymi do funkcji albo metod o tej nazwie. Dostęp przez klasę w wyrażeniu (`$cls::LIMIT`, `$cls::$p`, `$cls::m()`) jest odwołaniem możliwym do każdej składowej o tej nazwie krótkiej.
- Odwołania możliwe: dostęp przez `$this` albo `static`, gdy żadna klasa łańcucha nie deklaruje składowej (cel: każda składowa o tej nazwie krótkiej w tablicy); `(new A())->m()` i `$class::m()`; wywołanie `from()`, `tryFrom()` albo `cases()` na wyliczeniu jest odwołaniem możliwym do każdego jego przypadku.
- Plik wykluczony przez `exclude()` jest poza tablicą. Kontekst zapytania tablicy nie zawęża.

Deklaracja `use` nie jest odwołaniem. Dostęp przez wyrażenie o nieznanym typie (`$x->save()`, `$x->name`) jest odwołaniem możliwym do każdej metody albo właściwości o tej nazwie krótkiej. Nazwy budowane w czasie wykonania (`$obj->$name()`, `new $class`, napis z nazwą klasy, napis złożony z części) nie są odwołaniami (rozdział 12, punkt 5).

**Pseudoklasy i atrybut.**

| Zapis | Znaczenie |
|---|---|
| `:subtype-of(X)` | `class-like`, którego łańcuch `extends`/`implements` (przechodni, przez klasy i interfejsy z tablicy) zawiera `X`; sam `X` nie pasuje. `X` jest wzorcem nazwy według dokumentu 02, rozdział 3.3 (bez separatora: nazwa krótka; z separatorem: nazwa pełna). Przodek spoza obszaru roboczego kończy łańcuch: `class A extends \Exception` pasuje do `:subtype-of(Exception)`, ale nie do `:subtype-of(Throwable)` |
| `[refs]`, `[refs>=n]` | liczba odwołań rozstrzygniętych i możliwych do deklaracji w obszarze roboczym |
| `:referenced` | deklaracja z co najmniej jednym odwołaniem rozstrzygniętym albo możliwym, a także deklaracja, której użycia nie da się wykluczyć: metoda magiczna (`__*`), metoda, której rodzina ma więcej niż jedną metodę (nadpisuje, implementuje, jest nadpisana, realizuje interfejs potomka, zastępuje albo realizuje metodę traitu), metoda klasy z przodkiem spoza obszaru roboczego o widoczności innej niż `private` |
| `:unused` | deklaracja symbolu, która nie jest `:referenced` |

`:referenced` i `:unused` stosują się do deklaracji symboli; na innym węźle nie dopasowują niczego. Atrybut `refs` ma każda deklaracja symbolu, także z wartością 0; na innym rodzaju (`param`, `closure`) jest błędem `attr-not-on-kind`. W cyklu dziedziczenia (kod błędny) klasa nie jest własnym podtypem. `:unused` nie daje fałszywych trafień względem odwołań rozstrzygniętych i możliwych z tego rozdziału; nazwy budowane w czasie wykonania pozostają poza zasięgiem. Kod wołany tylko spoza obszaru roboczego (punkt wejścia, kontroler wołany przez framework, biblioteka) jest `:unused`.

**`renameSymbol(nazwa, unresolved: …)`.** Dyrektywa na deklaracji symbolu. Zmienia nazwę deklaracji i wszystkich odwołań rozstrzygniętych w obszarze roboczym, w tym deklaracji `use` i aliasów grupowych; dla metody zmienia całą rodzinę metody. Nowa nazwa jest nazwą krótką; przeniesienie do innej przestrzeni nazw i zmiana nazwy pliku nie wchodzą do wersji 0.1.

| Sytuacja | Wynik |
|---|---|
| istnieją odwołania możliwe (`$x->save()` przy zmianie metody `save`) | zależnie od `unresolved`: `Unresolved::Fail` (domyślnie) — błąd `ambiguous-reference` z listą miejsc, bez edycji; `Unresolved::Skip` — odwołania możliwe zostają; `Unresolved::Rename` — są zmieniane |
| symbol o nowej nazwie istnieje w tym samym zakresie (przestrzeń nazw; klasa, jej przodkowie i potomkowie z tablicy), albo po zmianie któreś odwołanie rozstrzygnięte w obszarze roboczym wskazywałoby inny symbol niż przed zmianą (kolizja z importem albo aliasem w pliku odwołania, funkcja globalna wobec funkcji bieżącej przestrzeni nazw, inna zmiana nazwy czekająca w zbiorze zmian) | błąd `symbol-exists` |
| metoda inna niż `private` w klasie z przodkiem spoza obszaru roboczego (tablica nie zna metod takiego przodka); metoda magiczna | błąd `not-applicable` |
| węzeł nie jest deklaracją symbolu | błąd `not-applicable` |

Alias importu zostaje bez zmiany; w nazwie kwalifikowanej zmienia się ostatni segment. Selekcja z kilkoma deklaracjami zmienia każdy symbol. Dwie identyczne dyrektywy na jednym symbolu łączą się w jedną; dwie różne nazwy dla jednego symbolu dają `edit-conflict` przy zatwierdzeniu. Błędy `symbol-exists`, `ambiguous-reference` i `not-applicable` zgłasza wywołanie dyrektywy. W postaci danych (`apply()`, plik reguł) zapis to `renameSymbol: Nazwa` albo `renameSymbol: { name: Nazwa, unresolved: fail|skip|rename }`.

Edycje `renameSymbol()` trafiają do zbioru zmian jak edycje innych dyrektyw; konflikty i zatwierdzenie według rozdziału 5.3. Dyrektywa `rename()` pozostaje zmianą jednej nazwy w jednym miejscu.

Uzupełnienia przyjęte w implementacji:

- Odwołanie możliwe, w którym nazwa symbolu nie występuje w źródle (`from()`, `tryFrom()`, `cases()` wobec przypadków wyliczenia; napis w heredocu), liczy się w `refs`, ale nie daje `ambiguous-reference`.
- Trait spoza tablicy w łańcuchu klasy liczy się jak przodek spoza obszaru roboczego.
- Kontrola przekierowania nakłada w pamięci edycje tej dyrektywy i zmian nazw czekających w zbiorze zmian, czyta zmienione pliki ponownie i wymaga, żeby każde odwołanie rozstrzygnięte wskazywało ten sam symbol. Inne edycje zbioru zmian (dyrektywy z rozdziału 4.1, `mutate()`) nie biorą w niej udziału.
- `renameSymbol()` na pustej selekcji nic nie robi. Nowa nazwa, która nie jest identyfikatorem języka, daje `syntax-after-edit` przy zatwierdzeniu.
- `[refs]` bez wartości jest spełnione dla każdej deklaracji symbolu, także przy wartości 0.
- Tablica czyta pliki osobnym parsowaniem; `stats()` ma liczniki `symbolsParsed` i `symbolsCached`.

Odsiew po literałach jest wyłączony dla selektorów z `:subtype-of()`, `:referenced`, `:unused` i `refs` (rozdział 9, zasada 7).

## 8. Algorytm

### 8.1 Kompilacja selektora

1. **Lekser** zamienia tekst na tokeny z pozycjami (reguły z rozdziału 4 dokumentu 02).
2. **Parser** zstępujący buduje drzewo selektora: lista → selektory złożone → kroki → kwalifikatory.
3. **Rozwinięcie skrótów**: `iconv()` → `call.function#iconv`, `$x` → `variable#x`, `"glob"` → `file:path("glob")`, `:first` → `:nth(1)`, `:last` → `:nth(-1)`, `:calls(x)` → `:has(/call#x)`. Aliasy użytkownika nie są rozwijane.
4. **Walidacja** względem słownika wspólnego i schematów załadowanych wtyczek: rodzaje, flagi, atrybuty, role, typy wartości, liczba i typy argumentów pseudoklas, położenie kroku `line`, zagnieżdżenie `:as()`.
5. **Normalizacja**: sortowanie kwalifikatorów kroku od najtańszego testu (rodzaj, flaga, nazwa, atrybut, pseudoklasa tekstowa, `:has()`), kompilacja globów i wyrażeń regularnych (błąd `bad-regex`).
6. **Plan**: warunki odsiewu plików (8.2) i wybór strategii dopasowania (8.4).

Przy kilku błędach kompilacja zgłasza pierwszy według kolejności etapów (1–2, 4, 5), a w obrębie etapu pierwszy według kolumny (dokument 02, rozdział 8).

Skompilowane selektory przechowuje pamięć podręczna z kluczem „tekst selektora + identyfikatory i wersje schematów”.

### 8.2 Odsiew plików

Z selektora planista wyprowadza warunki konieczne, które plik musi spełnić, żeby mógł zawierać dopasowanie. Warunki sprawdza się od najtańszego:

| Warunek | Źródło w selektorze | Koszt sprawdzenia |
|---|---|---|
| ścieżka, rozszerzenie, katalog | kroki `dir`, `file`, `:path()`, skrót ścieżki | porównanie napisu |
| język i wersja | `:lang()`, przedrostek `php\|` rodzaju natywnego, rodzaje jednego języka | porównanie napisu |
| rozmiar, daty | `[size…]`, `[mtime…]` | `stat` |
| literały | nazwy krótkie bez znaków `*` i `?`, stałe fragmenty globów (`*Factory` → `Factory`), `:contains("…")`; ze wzorca nazwy pełnej każdy stały segment osobno (`App\Models\*` → `App` i `Models`), bo plik może zapisać nazwę przez `namespace`, `use` grupowe albo alias | wyszukanie podciągu w treści pliku, bez parsowania |
| rodzaje, nazwy, flagi obecne w pliku | indeks poziomu 1 (rozdział 9) | odczyt z indeksu |

Odsiew po literałach uwzględnia wielkość liter według reguł wtyczki (w PHP nazwa `iconv` jest szukana bez rozróżniania wielkości liter). Selektor wewnątrz `:not()` nie daje warunków koniecznych. Wyrażenia regularne i wartości atrybutów (`[value*=…]`) nie dają literałów, bo wartość węzła różni się od zapisu w źródle (sekwencje ucieczki). Alternatywa (`:is(a, b)`, przecinek) daje alternatywę warunków: plik jest odrzucany tylko wtedy, gdy nie spełnia warunków żadnej gałęzi.

Odsiew nie zmienia wyniku. Odrzuca wyłącznie pliki, które nie mogą zawierać dopasowania.

### 8.3 Dopasowanie referencyjne

Algorytm referencyjny definiuje wynik. Jedno przejście drzewa w głąb, od korzenia, stan przekazywany w dół.

Dane: selektor złożony `c0 S1 c1 … c(n-1) Sn` i zbiór węzłów kontekstu. Stan 0 oznacza „węzeł jest kontekstem”. `M(v)` to zbiór numerów `i`, dla których węzeł `v` pasuje do prefiksu długości `i`; dla węzła kontekstu `M(v)` zawiera dodatkowo 0.

Dla węzła `v` silnik dostaje pięć zbiorów numerów stanów:

| Zbiór | Zawiera numery `j` takie, że… | Obsługuje kombinator |
|---|---|---|
| `D` | pewien właściwy przodek `v` ma `j` w `M` | `//` |
| `B` | pewien właściwy przodek `u` ma `j` w `M` i między `u` i `v` nie ma węzła granicznego | `/` |
| `P` | rodzic `v` ma `j` w `M` | `>` |
| `N` | poprzednik `v` na liście tej samej roli ma `j` w `M` | `+` |
| `G` | pewien wcześniejszy węzeł listy tej samej roli ma `j` w `M` | `~` |

```
funkcja odwiedź(v, D, B, P, N, G):
    M ← ∅
    dla i od 1 do n:
        X ← zbiór właściwy dla kombinatora c(i-1)      // D, B, P, N albo G
        jeżeli (i-1) ∈ X oraz test(S_i, v):
            M ← M ∪ {i}
    jeżeli v jest węzłem kontekstu: M ← M ∪ {0}
    jeżeli n ∈ M: zgłoś dopasowanie v
    zapamiętaj M przy v na stosie przodków             // potrzebne przechwyceniom

    D' ← D ∪ M
    B' ← (graniczny(v) ? ∅ : B) ∪ M
    P' ← M
    dla każdej roli r węzła v:
        N' ← ∅ ; G' ← ∅
        dla każdego dziecka w w roli r, w kolejności źródła:
            M_w ← odwiedź(w, D', B', P', N', G')
            N' ← M_w
            G' ← G' ∪ M_w
    zwróć M

start: odwiedź(korzeń drzewa, ∅, ∅, ∅, ∅, ∅)
```

Przejście zaczyna się w korzeniu drzewa, nie w węźle kontekstu. Stan 0 wchodzi do `M` w każdym węźle kontekstu i propaguje się jak każdy inny stan. Dzięki temu kombinator początkowy `+` albo `~` sięga do rodzeństwa kontekstu, a konteksty zagnieżdżone jeden w drugim (rozdział 8.5) obsługuje jedno przejście. Implementacja może pominąć poddrzewa, w których nie leży żaden kontekst ani jego rodzeństwo.

Uzasadnienie reguły `B'`: stany odziedziczone przez `v` z góry przestają obowiązywać dla dzieci `v`, gdy `v` jest graniczny, bo `v` leży wtedy między przodkiem a dzieckiem. Stany samego `v` przechodzą do dzieci, bo `v` jest końcem relacji, nie węzłem pośrednim.

Zbiory są maskami bitowymi. Koszt jednego węzła: `n` testów kroku w najgorszym przypadku. Koszt pliku dla selektora bez `:has()`, `:in()` i bez `:is()`/`:not()` z kombinatorami: `O(N · n · t)`, gdzie `N` to liczba węzłów pliku, `n` liczba kroków, `t` koszt testu kwalifikatorów. Test `:has()` przechodzi poddrzewo węzła, więc w najgorszym przypadku koszt pliku rośnie do `O(N · h · n)`, gdzie `h` to wysokość drzewa (suma rozmiarów poddrzew wszystkich węzłów nie przekracza `N · h`). Wyrażenie z 1000 zagnieżdżonych operatorów ma `h` rzędu 1000. Implementacja może policzyć `:has()` jednym przejściem od liści (rozdział 8.4, punkt 5).

Lista selektorów (przecinek): wszystkie selektory złożone przechodzą drzewo w tym samym przejściu, każdy z własnymi zbiorami. Węzeł zgłoszony przez kilka selektorów trafia do wyniku raz; `Hit::selector` wskazuje pierwszy z listy.

Kolejność wyniku to kolejność dokumentu z dokumentu 02, rozdział 3.8. Przejście odwiedza rodzeństwo plików i katalogów w kolejności bajtowej nazw, więc kolejność zgłaszania różni się od kolejności dokumentu w jednym przypadku: komentarz dokumentujący jest dzieckiem deklaracji, a zaczyna się przed nią. Silnik porządkuje dopasowania jednego pliku według bajtu początku (sortowanie stabilne, więc przodek zostaje przed potomkiem o równym początku).

Test kroku `test(S, v)`:

- rodzaj: porównanie z rodzajem `v` i jego rodzajami nadrzędnymi (tablica z schematu);
- nazwa, flaga, atrybut, rola: odczyt z `Node`;
- `:is()`, `:not()`: rekurencyjny test; argument z kombinatorami sprawdza się w górę drzewa, od `v` jako ostatniego kroku ku przodkom i wcześniejszemu rodzeństwu, z nawrotami (jak w 8.4, punkt 1); pierwszy krok argumentu nie jest związany z kontekstem zapytania;
- `:in(s)`: test `s` na przodkach `v`; wynik dla przodka zapamiętany na czas przejścia;
- `:has(r)`: dla `r` z kombinatorem początkowym `//`, `/` albo `>` przejście poddrzewa `v` z `v` jako kontekstem; dla `r` z kombinatorem początkowym `+` albo `~` przejście całego późniejszego rodzeństwa `v` na liście jego roli u rodzica i poddrzew tego rodzeństwa, z `v` jako kontekstem (stan 0 w `v`): pierwszy krok `r` po `+` dopasowuje tylko następnika `v`, a dalsze kroki `r` mogą sięgać do dalszego rodzeństwa (`interface:has(+ interface + trait)`); wynik zapamiętany dla pary (węzeł, podselektor); przejście kończy się na pierwszym dopasowaniu;
- `:nth(n)`: pozycja węzła na liście jego roli u rodzica i długość tej listy; obie wartości są znane w chwili wejścia do węzła, także dla `n` ujemnego;
- `:lines()`, `:line()`: porównanie zakresu; poddrzewo, którego zakres rozszerzony o komentarz dokumentujący nie przecina żądanych linii, jest pomijane.

Koszt `:has()`: poddrzewo węzła jest przechodzone raz dla każdego węzła, który spełnił pozostałe kwalifikatory kroku. Kwalifikator `:has()` jest sprawdzany jako ostatni (punkt 5 w 8.1).

Przechwycenia `:as()`: po zgłoszeniu dopasowania `v` silnik odtwarza łańcuch od końca. Dla kroku `i` wybiera najbliższy węzeł `u` ze stosu przodków (albo z zapamiętanej listy rodzeństwa), który ma `i` w zapamiętanym `M(u)` i jest w relacji `c(i)` z węzłem wybranym dla kroku `i+1`. Warunek `i ∈ M(u)` jest konieczny: sam test kwalifikatorów kroku mógłby wybrać węzeł, od którego nie da się dopasować wcześniejszych kroków. Odtworzenie wykonuje się tylko dla selektorów z `:as()`.

Rodzaj `line`: każdy plik ma węzły `line` jako dzieci w roli `lines`, także plik bez wtyczki języka. Dopasowuje je wyłącznie krok rodzaju `line`; krok `*` i krok bez rodzaju je pomijają, a `:empty` ich nie liczy. Rola jest osobną listą, więc węzły `line` nie zmieniają wyniku `:nth()`, `+` ani `~` dla pozostałych dzieci pliku. Rdzeń może je tworzyć dopiero wtedy, gdy selektor zawiera rodzaj `line`; wynik się nie zmienia.

### 8.4 Dopuszczalne optymalizacje

Implementacja może zastąpić przejście referencyjne inną strategią, jeżeli wynik jest identyczny.

1. **Dopasowanie od prawej (model Sizzle).** Jeżeli plik ma indeks „rodzaj → węzły”, silnik bierze kandydatów ostatniego kroku z indeksu i sprawdza pozostałe kroki, idąc w górę drzewa. Kombinatory `//` i `/` wymagają nawrotów: gdy przodek pasujący do kroku `i-1` nie pozwala dopasować wcześniejszych kroków, silnik próbuje dalszego przodka. Strategia opłaca się, gdy ostatni krok ma mało kandydatów (`iconv()` w pliku z tysiącami węzłów).
2. **Obcinanie poddrzew.** Schemat podaje, które rodzaje mogą wystąpić pod którymi. Jeżeli żaden niedopasowany jeszcze krok nie może wystąpić pod `v`, silnik nie wchodzi w poddrzewo `v`. Selektor `file/class/method` nie wchodzi w ciała metod.
3. **Wspólny prefiks.** Selektory z pliku reguł o wspólnym początku (`"src/**"/class/…`) dzielą stany wspólnych kroków.
4. **Równoległość.** Pliki są niezależne. Dopasowanie plików można rozdzielić na procesy; wynik scala się w kolejności ścieżek.
5. **`:has()` od liści.** Dla podselektora z kombinatorem początkowym `//`, `/` albo `>` jedno przejście od liści do korzenia wyznacza dla każdego węzła, czy jego poddrzewo zawiera dopasowanie podselektora; zastępuje osobne przejście poddrzewa dla każdego kandydata. Podselektor z kombinatorem początkowym `+` albo `~` nie dotyczy poddrzewa i tej optymalizacji nie podlega.

### 8.5 Dopasowanie względem selekcji

`$selection->find(s)`, `members(s)`, `children(s)`: każdy węzeł selekcji jest kontekstem `K`. Algorytm z 8.3 obsługuje wiele kontekstów bez zmian: stan 0 wchodzi do `M` każdego węzła selekcji. Dla `children(s)` stan 0 dociera tylko do dzieci kontekstu (zbiór `P`), więc głębszy potomek nie daje fałszywego dopasowania. Wynik nie zawiera duplikatów i zachowuje kolejność dokumentu.

Łańcuch `find(a)->find(b)` wykonuje się jako jeden selektor `a//b`. Tryb ścisły sprawdza wtedy pliki węzłów selekcji `a`, a nie wszystkie pliki obszaru roboczego (dokument 02, rozdział 2.7).

## 9. Pamięć podręczna i indeks

Trzy poziomy. Każdy następny zawiera poprzedni.

| Poziom | Zawartość | Co przyspiesza | Kiedy powstaje |
|---|---|---|---|
| 0 | brak trwałych danych; odsiew po ścieżce, `stat` i literałach (8.2) | selektory z konkretną nazwą albo ścieżką | — |
| 1 | na plik: lista deklaracji (rodzaj, nazwa, flagi, zakres, właściciel), zbiory rodzajów, nazw i flag obecnych w pliku | selektory na deklaracjach (`class.final#*Factory/method.static`) bez parsowania; odsiew dla pozostałych | przy pierwszym parsowaniu pliku |
| 2 | między plikami: tablica symboli, dziedziczenie, odwołania | poziom S2 semantyki, `renameSymbol()` | jawne `octant index` |

Zasady:

1. Klucz wpisu: ścieżka + rozmiar + `mtime` jako szybki test, skrót treści jako test rozstrzygający (plik zmieniony w tej samej sekundzie co zapis indeksu jest zawsze sprawdzany skrótem); do tego wersja formatu indeksu, wersja biblioteki, identyfikator i wersja wtyczki, wersja parsera, wersja schematu, wersja języka pliku. Zmiana dowolnego składnika unieważnia wpis.
2. Indeks jest wyłącznie przyspieszeniem. Wynik zapytania z indeksem i bez indeksu jest identyczny. Zestaw testów zgodności uruchamia każdy test w obu trybach.
3. Selektor, którego wszystkie kroki dotyczą rodzajów z listy deklaracji poziomu 1 i atrybutów w niej zapisanych, wykonuje się na indeksie. Pliki są parsowane dopiero wtedy, gdy użytkownik żąda tekstu, węzła natywnego albo modyfikacji.
4. Zatwierdzenie zmian aktualizuje wpisy zmienionych plików.
5. Poziom 1 nie przechowuje AST. Pomiar z `research/05-indeksowanie-i-wersje.md`, aneks A1 (2026-11-20, php-parser 4.18.0, PHP 8.4.6, 1033 pliki): odczyt AST przez `igbinary_unserialize` trwa 49,9–50,5 ms wobec 722,2–726,1 ms parsowania, ale dane zajmują 15 273 968 bajtów wobec 4 761 537 bajtów źródeł, a modyfikacja wymaga dodatkowo tokenów pliku.
6. Poziom 2 zwraca wynik przestarzały, jeżeli po zmianie pliku nie unieważni wpisów plików od niego zależnych albo pominie zmianę `vendor` i `composer.lock`; indeks poziomu 2 przechowuje zależności między plikami i skrót `composer.lock`.
7. Odsiew po literałach wyłącza się dla selektorów z pseudoklasami poziomu S2 i S3, bo nazwa z selektora nie musi wystąpić w pliku z dopasowaniem (dziedziczenie pośrednie).
8. Nośnik poziomu 1: katalog pamięci podręcznej z jednym plikiem na plik źródłowy albo jedna baza SQLite. Wybór nośnika i pomiary: `research/05-indeksowanie-i-wersje.md`, część A.

Poziom 0 wchodzi do wersji 0.1. Poziom 1 wchodzi po pomiarze czasu zapytań na rzeczywistym repozytorium. Poziom 2 wchodzi razem z warstwą semantyczną S2.

Interfejs (etap 7, zaimplementowany):

| Metoda `Workspace` | Działanie | Domyślnie |
|---|---|---|
| `prefilter(bool)` | odsiew plików przed parsowaniem (poziom 0) | włączony |
| `cache(?string $katalog)` | indeks poziomu 1 w podanym katalogu; `null` wyłącza | wyłączony |
| `buildIndex(): int` | parsuje pliki bez ważnego wpisu i zapisuje wpisy; zwraca ich liczbę | — |
| `stats(): Stats` | liczniki: pliki sparsowane, pominięte, obsłużone z indeksu | — |

Uzupełnienia przyjęte w implementacji:

- `commit()` nie przebudowuje wpisów od razu; wpis zmienionego pliku powstaje przy pierwszym parsowaniu w nowej migawce, a jego ważność rozstrzyga skrót treści.
- Odcisk wtyczki w kluczu wpisu zawiera wersję parsera i skrót kodu budującego drzewo, więc zmiana wtyczki unieważnia wpisy.
- Selektor idzie po drzewie pliku, a nie po liście deklaracji, gdy używa `>`, `+`, `~`, ról, `:nth()`, `:empty`, `:in()`, `:arg()`, `:as()`, rodzaju spoza deklaracji albo `:is()`/`:not()` z argumentem dłuższym niż jeden krok.
- Odsiew po literałach nie działa dla kroku bez nazwy, z wyrażeniem regularnym, w `:not()`, dla aliasów i pseudoklas użytkownika.
- Równoważność wyników czterech trybów (bez odsiewu, odsiew, indeks zimny, indeks ciepły) sprawdza `tests/EquivalenceTest.php` na zestawach `match`, `api` i `edit`. Pomiar na korpusie: `bench/RESULTS.md`.

## 10. Wiele języków i wiele implementacji

### 10.1 Co jest wspólne

| Element | Postać | Wspólny dla |
|---|---|---|
| gramatyka i semantyka selektorów | dokument 02 | wszystkich implementacji |
| słownik wspólny rodzajów, flag, atrybutów, ról | plik danych (JSON) | wszystkich implementacji i wtyczek |
| schemat wtyczki języka | plik danych (JSON) | implementacji tej samej wtyczki w różnych językach hosta |
| testy zgodności | katalog przypadków: plik źródłowy + selektor + oczekiwane zakresy; plik źródłowy + dyrektywy + oczekiwany plik wynikowy | wszystkich implementacji |
| format pliku reguł, format JSON wyniku | dokument 03 | wszystkich implementacji |

Testy zgodności są danymi, nie kodem. Implementacja w PHP, w Pythonie i w Rust uruchamia ten sam katalog przypadków.

### 10.2 Warianty implementacji

| Wariant | Opis | Zalety | Wady |
|---|---|---|---|
| I1 | rdzeń i wtyczka PHP w czystym PHP na nikic/php-parser | brak rozszerzeń natywnych; dostęp do natywnego AST znanego programistom PHP; NameResolver i drukarka gotowe | każdy następny język wymaga parsera dostępnego z PHP albo procesu pomocniczego |
| I2 | rdzeń w PHP, parsery tree-sitter przez FFI | jedna rodzina parserów dla ośmiu języków od początku | zależność od rozszerzenia FFI i bibliotek natywnych; węzły tree-sitter zamiast AST nikic; brak drukarki |
| I3 | rdzeń w Rust, cienkie wiązania dla PHP i Pythona | jedna implementacja silnika; szybkość | brak natywnego AST hosta (PHP dostaje dane, nie `PhpParser\Node`); dystrybucja binariów; koszt na początku |

Wybrany wariant: I1 dla wersji 0.1 (decyzja D6), z kontraktem wtyczki z rozdziału 6.2 i testami zgodności od pierwszego dnia. Kontrakt wtyczki dopuszcza wtyczkę, która uruchamia proces pomocniczy i dostaje drzewo jako JSON; tą drogą implementacja PHP może obsłużyć inne języki przed powstaniem implementacji w Rust. Stan parserów dla każdej pary host–język: `research/03-parsery-i-zapis.md`.

### 10.3 Wtyczka PHP — odwzorowanie na nikic/php-parser

| Rodzaj | Klasa węzła (`PhpParser\Node\…`) |
|---|---|
| `namespace` | `Stmt\Namespace_` |
| `import` | `UseItem` (jeden węzeł `import` na każdą importowaną nazwę; `Stmt\Use_` i `Stmt\GroupUse` to `use-group`) |
| `class`, `interface`, `trait`, `enum` | `Stmt\Class_`, `Stmt\Interface_`, `Stmt\Trait_`, `Stmt\Enum_` |
| `enum-case` | `Stmt\EnumCase` |
| `function`, `method` | `Stmt\Function_`, `Stmt\ClassMethod` |
| `closure` | `Expr\Closure`, `Expr\ArrowFunction` (flaga `.arrow`) |
| `param` | `Param` |
| `property` | `PropertyItem`; flagi i typ z nadrzędnego `Stmt\Property` (`property-group`) |
| `const` | `Const_` (pozycja deklaracji); `Stmt\ClassConst` i `Stmt\Const_` to `const-group` |
| `annotation` | `Attribute` |
| `variable` | `Expr\Variable` |
| `call` | `Expr\FuncCall` (`.function`), `Expr\MethodCall`, `Expr\NullsafeMethodCall` (`.method`), `Expr\StaticCall` (`.static`), `Expr\New_` (`.new`) |
| `if`, `elseif`, `else` | `Stmt\If_`, `Stmt\ElseIf_` (rola `elseifs`), `Stmt\Else_` (rola `else`) |
| `arg` | `Arg` (flagi `.spread`, `.named`); `VariadicPlaceholder` daje flagę `.callable-ref` wywołania |
| `switch`, `match`, `case` | `Stmt\Switch_`, `Expr\Match_`; `Stmt\Case_` i `MatchArm` to `case` (flaga `.default` dla gałęzi domyślnej) |
| `for`, `foreach`, `while`, `do` | `Stmt\For_`, `Stmt\Foreach_`, `Stmt\While_`, `Stmt\Do_` |
| `try`, `catch`, `finally` | `Stmt\TryCatch`, `Stmt\Catch_`, `Stmt\Finally_` |
| `return`, `throw`, `break`, `continue`, `yield` | `Stmt\Return_`, `Expr\Throw_`, `Stmt\Break_`, `Stmt\Continue_`, `Expr\Yield_`, `Expr\YieldFrom` (`yield` z flagą `.from`) |
| `expression-statement`, `block` | `Stmt\Expression`, `Stmt\Block` |
| `assign` | `Expr\Assign`, `Expr\AssignOp\*`, `Expr\AssignRef` |
| `binary`, `unary`, `ternary` | `Expr\BinaryOp\*`; `Expr\UnaryMinus`, `Expr\UnaryPlus`, `Expr\BooleanNot`, `Expr\BitwiseNot`, `Expr\PreInc`, `Expr\PreDec`, `Expr\PostInc`, `Expr\PostDec` (atrybut `op` równy `++` albo `--` nie odróżnia postaci przedrostkowej od przyrostkowej); `Expr\Ternary` |
| `member`, `index` | `Expr\PropertyFetch`, `Expr\StaticPropertyFetch`, `Expr\ArrayDimFetch` |
| `string`, `int`, `float`, `array` | `Scalar\String_`, `Scalar\InterpolatedString` (flaga `.interpolated`), `Scalar\Int_`, `Scalar\Float_`, `Expr\Array_` |
| `array-item` | `ArrayItem` (rola `items` węzła `array`) |
| `bool`, `null` | `Expr\ConstFetch` o nazwie `true`, `false`, `null` |
| `comment`, `doc` | węzły wirtualne z atrybutu `comments`; `doc` (komentarz `/** */`) jest rodzajem podrzędnym `comment` |
| `declare`, `trait-use`, `global`, `static-var`, `echo`, `include`, `heredoc` | `Stmt\Declare_`, `Stmt\TraitUse`, `Stmt\Global_`, `Stmt\Static_`, `Stmt\Echo_`, `Expr\Include_`, `Scalar\String_` z atrybutem `kind` |
| `exit`, `isset`, `empty`, `inline-html`, `unset` | `Expr\Exit_`, `Expr\Isset_`, `Expr\Empty_`, `Stmt\InlineHTML`, `Stmt\Unset_` |

Uzupełnienia odwzorowania:

- `Stmt\Nop` nie tworzy węzła. Komentarze z jego atrybutu `comments` są węzłami `comment` rodzica w roli `comments` (dokument 02, rozdział 2.8); nie należą do listy roli `body` i nie liczą się w `:nth()`, `:first`, `:last`, `+`, `~`.
- Rodzaje `global`, `static-var`, `echo`, `declare`, `inline-html`, `unset` i `use-group` są podrzędne `statement`; `const-group` jest podrzędny `statement` poza klasą. Rodzaje `property-group`, `trait-use` i `const-group` w klasie nie są.
- Rodzaj natywny ma nazwę `php|` + wynik `getType()` (`php|Stmt_Return`, `php|Expr_FuncCall`).
- Węzeł parsera bez rodzaju w schemacie (`Expr\Instanceof_`, `Expr\ClassConstFetch`, `Expr\List_`, `Expr\ConstFetch` inne niż `true`, `false`, `null`) ma rodzaj równy nazwie natywnej (`php|Expr_Instanceof`) i rodzaj nadrzędny `expression` albo `statement`.
- Cel przypisania z rozpakowaniem (`[$p, $q] = …`, `list($p, $q) = …`) daje zmiennym flagę `.write`.
- Konstrukcje języka `isset()`, `empty()`, `exit()`, `unset()`, `list()`, `array()` nie są węzłami `call`, więc skrót wywołania (`isset()`) nie dopasowuje ich w PHP.
- Role: `Stmt\While_` i `Stmt\Do_` mają role `cond` i `body`; `Stmt\Catch_` ma role `type`, `var`, `body`; `Stmt\ElseIf_` ma role `cond`, `then`; instrukcje najwyższego poziomu pliku i instrukcje `Stmt\Namespace_` tworzą listę roli `body`; pozycje `use-group`, `property-group` i `const-group` mają rolę `items`; wyrażenie w `expression-statement`, `unary`, `cast`, `echo`, `global` i `unset` ma rolę `value`; `index` ma role `receiver` i `key`; zmienne `use` domknięcia mają rolę `uses`; klasa anonimowa w `new` ma rolę `callee`.
- Węzeł `type` właściwości jest dzieckiem `property-group` w roli `type`, nie dzieckiem `property`: w nikic/php-parser typ leży poza zakresem `PropertyItem`.

Nazwy klas odpowiadają nikic/php-parser w wersji 5. Przegląd (`research/06-przeglad-specyfikacji.md`, aneks A) sprawdził je na kopii 5.0.2 w `/home/ts/projects/php-asm/vendor/nikic/php-parser`; kopia w repozytorium tkblue ma wersję 4.18.0 i inne nazwy części klas. Wtyczka wymaga wersji 5.x. Parser w trybie PHP 7.4 czyta `#[...]` jako atrybut, a nie komentarz; wtyczka zgłasza wtedy błąd wersji pliku.

## 11. Kolejność implementacji

| Etap | Zakres | Wynik sprawdzalny |
|---|---|---|
| 1 | lekser, parser i walidator selektorów; zapis tekstowy selektora | testy: tekst → drzewo selektora → tekst → to samo drzewo; komunikaty błędów z rozdziału 8 dokumentu 02 |
| 2 | `Workspace` z drzewem `dir`/`file`, odsiew po ścieżce i `stat` | selektory z rozdziału 6.2 dokumentu 02 |
| 3 | kontrakt wtyczki, wtyczka PHP (odczyt), schemat PHP z wersjami, dopasowanie referencyjne | selektory z rozdziałów 6.3–6.8 dokumentu 02 jako testy zgodności |
| 4 | `Selection`, `Hit`, postacie wyniku, API funkcyjne, CLI `find` | równoważność wariantu tekstowego i funkcyjnego w testach |
| 5 | `ChangeSet`, edytor PHP (dyrektywy z 4.1), zatwierdzenie, `diff`/`dump`/`write` | testy zgodności dla dyrektyw; test: plik bez zmian po pustym zatwierdzeniu jest identyczny bajt w bajt |
| 6 | `mutate()` z wydrukiem zachowującym formatowanie, plik reguł, CLI `apply`/`run` | reguły z rozdziału 4.2 |
| 7 | odsiew po literałach, pomiar, indeks poziomu 1 | pomiar czasu zapytań z indeksem i bez; identyczność wyników |
| 8 | warstwa semantyczna S2, indeks poziomu 2, `renameSymbol()` | testy zgodności `semantic` |
| 9 | druga wtyczka języka | testy zgodności drugiego języka bez zmian w rdzeniu |
| 10 | `Code`, `Fragment`, wydruk fragmentu we wtyczce PHP, `Workspace::create()` (rozdział 13); zależy tylko od etapu 5 | testy zgodności `build`; test: fragment wstawiony i zatwierdzony jest wybierany selektorem o tym samym rodzaju, nazwie, flagach i atrybutach |

Etap 9 sprawdza, czy rdzeń nie zależy od PHP: druga wtyczka nie może wymagać zmiany w rdzeniu.

## 12. Ograniczenia wersji 0.1

1. Dopasowanie jest składniowe (rozdział 7). Poziom S1 rozstrzyga nazwy w obrębie pliku.
2. `rename()` nie zmienia odwołań; robi to `renameSymbol()` w zakresie odwołań rozpoznawanych przez poziom S2 (rozdział 7.1).
3. Plik z kilkoma językami (PHP z HTML, szablony) jest parsowany wyłącznie jako język wykryty dla pliku; fragmenty HTML w pliku PHP są węzłami `inline-html`.
4. Zmiany zależne od siebie wymagają `commit()` między nimi.
5. Kod generowany przez `eval`, nazwy budowane w czasie wykonania i wywołania przez `call_user_func` są poza zasięgiem selektorów.
6. Wtyczka PHP nie formatuje wstawianego kodu poza dopasowaniem wcięcia; formatowanie zostaje dla narzędzia formatującego projektu.
7. Fragment (rozdział 13) opisuje deklaracje; instrukcje i wyrażenia w ciele podaje się jako tekst.

## 13. Komponowanie nowego kodu

Stan: zaimplementowane (etap 10 w rozdziale 11); przypadki w zestawie zgodności `build`.

### 13.1 Cel

Dyrektywy z rozdziału 4 zmieniają kod, który istnieje. Rozdział 13 opisuje budowanie kodu, którego jeszcze nie ma: deklaracji wstawianej do istniejącego pliku albo nowego pliku. Budowanie używa tych samych nazw co selektory: rodzajów, flag, atrybutów i ról ze słownika wspólnego (dokument 02, rozdziały 2.4–2.8) i ze schematów wtyczek.

```php
use Octant\Code;

$code = Code::class('Money')->addFlag('final')
    ->method('of', returns: 'self')->addFlag('public', 'static')
        ->append('return new self($amount, $currency);')
        ->param('amount', type: 'int')
        ->param('currency', type: 'string', default: "'EUR'");

$ws->find('namespace#App\\Domain')->append($code);   // do istniejącego pliku
$ws->create('src/Domain/Money.php', Code::namespace('App\\Domain')->append($code));   // nowy plik
$ws->write();
```

### 13.2 Fragment

Fragment jest opisem węzła: rodzaj, nazwa, flagi, atrybuty i dzieci w rolach. Fragment nie należy do pliku, nie ma zakresu ani języka. Język i wersję dostaje dopiero przy wydruku (13.5).

Fragment tworzy metoda rodzaju na klasie `Code`. Metoda rodzaju ma tę samą nazwę co w wariancie funkcyjnym zapytań (rozdział 3.3): `class()`, `method()`, `param()`, `enumCase()`, a dla rodzaju swoistego wtyczki `kind('trait-use', 'Timestamps')`.

| Wywołanie | Znaczenie |
|---|---|
| `Code::rodzaj('Nazwa')` | fragment tego rodzaju z nazwą; rodzaj bez nazwy (`namespace` globalny, klasa anonimowa) pomija argument |
| `Code::rodzaj('Nazwa', klucz: wartość, …)` | argumenty nazwane PHP ustawiają atrybuty; zapis równoważny wywołaniom `attr()` |
| `Code::kind('rodzaj', 'Nazwa', …)` | rodzaj podany napisem |

Rodzaje dostępne w fragmencie w wersji 0.1: `namespace`, `import`, `class`, `interface`, `trait`, `enum`, `enum-case`, `function`, `method`, `param`, `property`, `const` oraz rodzaje swoiste wtyczki, które wtyczka zadeklaruje jako budowalne (PHP: `trait-use`, `declare`). Rodzaj `file` nie jest fragmentem; plik tworzy `Workspace::create()` (13.4).

### 13.3 Metody fragmentu

Fragment przyjmuje te dyrektywy z rozdziału 4.1, które mają sens dla węzła bez pliku, pod tymi samymi nazwami i z tymi samymi wartościami.

| Metoda | Działanie |
|---|---|
| `addFlag(f, …)` | dodaje flagi; flaga, która nie jest modyfikatorem (`nullable`, `optional`, `generator`), jest błędem `not-applicable`, tak jak w dyrektywie; `param` przyjmuje `public`, `protected`, `private` i `readonly` (parametr promowany): tylko w `__construct`, od PHP 8.0 (`readonly` od 8.1 i z typem), nie na parametrze variadic |
| `attr(klucz, wartość)` | ustawia atrybut: `type`, `returns`, `visibility`, `default`, `value`, `extends`, `implements`, `alias`; wartości `default` i `value` są tekstem źródłowym wyrażenia; `extends` interfejsu i `implements` przyjmują listę |
| `append(x, rola = null)`, `prepend(x, rola = null)` | dodaje dziecko na końcu albo początku listy roli; `x` to fragment albo tekst; rola domyślna jak w rozdziale 4.1 (`body` dla `function-like`, `class-like` i `namespace`) oraz według rodzaju dziecka: `param` → `params` |
| `rodzaj('Nazwa', …)` | tworzy dziecko tego rodzaju w jego roli domyślnej i przechodzi do niego; następne wywołania dotyczą dziecka |
| `end()` | wraca do rodzica w drzewie fragmentu (nie do poprzedniej pozycji łańcucha); na korzeniu nie zmienia pozycji |
| `root()` | wraca do korzenia fragmentu |
| `render(język, wersja): string` | tekst fragmentu bez wstawiania (13.5) |

Reguły łańcucha:

1. Metoda rodzaju wywołana na fragmencie, który nie może mieć takiego dziecka, wraca do najbliższego przodka, który może je mieć. W przykładzie z 13.1 drugie `param()` jest wywołane na parametrze `amount` i dodaje parametr metodzie `of`. Jeżeli żaden przodek nie może mieć takiego dziecka, wywołanie jest błędem `not-applicable`. Metoda rodzaju dodaje dziecko tylko według tej tabeli: `namespace` przyjmuje `import`, `class`, `interface`, `trait`, `enum`, `function`, `const`, `declare`; `class`, `interface`, `trait` i `enum` przyjmują `method`, `property`, `const`, `trait-use`, a `enum` także `enum-case`; `function` i `method` przyjmują `param`. Deklarację w ciele funkcji (klasa, funkcja zagnieżdżona) podaje się tekstem.
2. Fragment przekazany do `append()`, do dyrektywy selekcji albo do `create()` jest brany od korzenia, niezależnie od miejsca, w którym łańcuch się zakończył. Końcowe `end()` nie są potrzebne.
3. `append(tekst)` dodaje tekst źródłowy bez interpretacji. Tekst w roli `body` funkcji to instrukcje; wtyczka dopasowuje ich wcięcie. Tekst jest sprawdzany dopiero przy zatwierdzeniu, przez parsowanie wyniku (rozdział 5.3, krok 5).
4. Dyrektywa, `create()` i `append()` innego fragmentu kopiują przekazany fragment. Fragment pozostaje zmienny i można go użyć ponownie; późniejsza zmiana nie wpływa na zbiór zmian ani na fragment, do którego został dodany.

Zagnieżdżenie argumentami jest równoważne łańcuchowi:

```php
Code::class('Money')->addFlag('final')->append(
    Code::property('amount', type: 'int')->addFlag('private', 'readonly'),
    Code::method('amount', returns: 'int')->addFlag('public')->append('return $this->amount;'),
);
```

`append()` przyjmuje kilka fragmentów tylko wtedy, gdy wszystkie mają tę samą rolę domyślną; inaczej wywołanie jest błędem `not-applicable`. Rolę inną niż domyślna podaje się w osobnym wywołaniu. Odczyt argumentów `append()` i `prepend()`: napis jako pierwszy argument jest tekstem; ostatni argument jest rolą, gdy jest przypadkiem enuma `Role` albo napisem równym nazwie roli ze słownika; każdy inny napis jest kolejnym tekstem (`append('a;', 'b;', 'c;')` dodaje trzy instrukcje). `append()` nie wraca do przodka (reguła 1 dotyczy tylko metod rodzajów).

Komentarz dokumentujący jest dzieckiem w roli `doc`: `->append("/** Kwota w groszach. */", 'doc')`.

### 13.4 Użycie fragmentu

| Miejsce | Działanie |
|---|---|
| `replaceWith(f)`, `before(f)`, `after(f)`, `append(f, rola)`, `prepend(f, rola)` na selekcji | wtyczka języka pliku drukuje fragment i wstawia tekst tak jak tekst podany napisem (rozdział 5.1); fragment drukuje się osobno dla każdego dopasowania |
| `$ws->create(ścieżka, f, …)` | dodaje do zbioru zmian utworzenie pliku z podanymi fragmentami albo tekstem; język wynika ze ścieżki, wersja z reguł rozdziału 6.3; wtyczka dodaje nagłówek pliku wymagany przez język (PHP: `<?php` i pusta linia) |

`create()` nie zapisuje pliku. Plik pojawia się w migawce po `commit()`, w `diff()` jako plik nowy (`--- /dev/null`), w `dump()` jako nowa ścieżka, a na dysku po `write()`; `write()` tworzy brakujące katalogi. Nowy plik dostaje znak końca linii `\n`, kodowanie UTF-8 bez znacznika BOM.

Błędy:

| Kod | Sytuacja | Zgłasza |
|---|---|---|
| `unknown-kind`, `unknown-flag`, `unknown-attr` | nazwa spoza słownika wspólnego i schematów załadowanych wtyczek; kody jak przy kompilacji selektora | wywołanie metody fragmentu |
| `not-applicable` | dziecko w miejscu, w którym rodzaj go nie przyjmuje (`param` w `class`); flaga, która nie jest modyfikatorem; rodzaj, flaga albo atrybut, którego język pliku nie ma (`.sealed` w PHP) | metoda fragmentu albo dyrektywa |
| `version` | fragment wymaga konstrukcji niedostępnej w wersji języka pliku (`enum` w pliku PHP 8.0) | dyrektywa albo `create()` |
| `file-exists` | `create()` dla ścieżki, która istnieje w migawce albo w zbiorze zmian | `create()` |
| `syntax-after-edit` | wynik z tekstem podanym w `append(tekst)` nie parsuje się | zatwierdzenie |

Flaga ze słownika wspólnego nieznana w języku jest w selektorze dopuszczalna i nie dopasowuje niczego (dokument 02, rozdział 2.6). W fragmencie jest błędem, bo wtyczka nie ma jak jej zapisać.

### 13.5 Wydruk

Fragment drukuje wtyczka języka pliku docelowego. Kontrakt wtyczki (rozdział 6.2) dostaje metodę:

```php
interface Editor
{
    // $indent: jednostka wcięcia pliku docelowego (reguła 7); $base: wcięcie miejsca wstawienia (reguła 3)
    public function render(Fragment $fragment, string $version, string $indent, string $base): string;
    // Treść nowego pliku z fragmentów i tekstów (reguła 8)
    public function renderFile(array $items, string $version): string;
}
```

Reguły wydruku:

1. Flagi domyślne języka nie są zapisywane inaczej niż użytkownik je podał: `addFlag('public')` na metodzie daje słowo `public`, brak flagi widoczności nie daje żadnego modyfikatora. Wyjątek: właściwość PHP wymaga modyfikatora, więc fragment właściwości bez żadnej flagi modyfikatora drukuje się ze słowem `public`.
2. Kolejność modyfikatorów, nawiasów i odstępów ustala wtyczka; wtyczka PHP stosuje układ drukarki nikic/php-parser (`PrettyPrinter\Standard`). Formatowanie według konwencji projektu zostaje dla narzędzia formatującego (rozdział 12, punkt 6).
3. Dzieci w jednej roli zachowują kolejność dodania. Wtyczka nie sortuje składowych klasy ani importów. Wydruk wstawia jedną pustą linię między składowymi różnego rodzaju, między metodami i po bloku `use`. Sygnatura, której linia przekracza 120 znaków, drukuje się z każdym parametrem w osobnej linii i przecinkiem po ostatnim parametrze (od PHP 8.0; w starszej wersji bez przecinka końcowego); klamra otwierająca stoi wtedy w linii nawiasu zamykającego (`) {`, `): ?array {`). Długość liczy się z wcięciem miejsca wstawienia.
4. Wcięcie wstawianego tekstu wynika z miejsca wstawienia, tak jak dla tekstu podanego napisem.
5. Typ jest napisem w zapisie języka docelowego (`'?int'`, `'A|B'`, `'list<string>'` nie jest typem PHP i daje `syntax-after-edit`). Fragment z typami nie jest więc przenośny między językami; przenośne są rodzaje, nazwy, flagi i struktura.

Własność sprawdzana testami: fragment wstawiony i zatwierdzony jest wybierany selektorem zbudowanym z tych samych danych. Dla przykładu z 13.1 selektor `class#Money.final/method#of.public.static[returns=self]/param#currency[type=string]` zwraca jedno dopasowanie.
6. `render()` drukuje fragment od korzenia i nie dodaje końcowego znaku końca linii. `render()` z wersją, w której konstrukcja nie istnieje, zgłasza `version`.
7. Fragment wstawiany do pliku drukuje się jednostką wcięcia pliku docelowego (tabulator albo liczba spacji), tak jak wydruk `mutate()` (rozdział 4.5, reguła 6).
8. Plik utworzony z fragmentów ma postać: `<?php`, pusta linia, wydruk fragmentów, końcowy `\n`. `create()` z tekstem zapisuje tekst bez nagłówka. Fragmentem pliku może być tylko rodzaj poziomu pliku (`namespace`, `import`, `class-like`, `function`, `const`, `declare`).

Uzupełnienia budowy fragmentu:

- Atrybut `type` wyliczenia to typ bazowy (`Code::enum('Status', type: 'string')`); selektor `enum[type=string]` wybiera takie wyliczenie.
- `kind('declare', 'strict_types', value: '1')` daje `declare (strict_types=1);` (układ drukarki nikic/php-parser 5.9). Pierwszy argument `declare` i `trait-use` jest treścią deklaracji, nie nazwą węzła: te węzły nie mają nazwy i selektor z `#nazwa` ich nie wybiera.
- `variadic` i `by-ref` są we fragmencie modyfikatorami parametru (dyrektywa `addFlag()` na istniejącym parametrze odrzuca je w wersji 0.1 kodem `not-applicable`); `attr('visibility', …)` ustawia, zamienia albo usuwa flagę widoczności.
- Metoda abstrakcyjna i metoda interfejsu nie mają ciała; tekst w ich roli `body` jest błędem `not-applicable`.
- Atrybut albo modyfikator ze słownika, którego rodzaj nie przyjmuje (`returns` na klasie, `static` na klasie), stała bez wartości, modyfikator stałej poza klasą i dwie klasy bazowe są błędem `not-applicable`. Kody `unknown-*` dotyczą tylko nazw spoza słownika.
- Rdzeń sprawdza nazwy ze słownika i tabelę dzieci z 13.3; to, czego język nie ma, odrzuca wtyczka przy wydruku. Właściwość albo `trait-use` w interfejsie i właściwość w wyliczeniu przechodzą więc budowę łańcucha i dają `not-applicable` dopiero w `render()`, dyrektywie albo `create()`.
- Napis spoza słownika ról w `append()` i `prepend()` fragmentu jest tekstem (13.3), więc fragment nie zgłasza `unknown-role`. Tekst jest przyjmowany w rolach `body`, `doc` i `params`; w innej roli jest błędem `not-applicable`.
- `create()` z fragmentami i tekstami razem drukuje teksty jako instrukcje najwyższego poziomu, w kolejności argumentów. `create()` z fragmentem dla ścieżki bez wtyczki języka jest błędem `not-applicable`; sam tekst jest przyjmowany dla każdej ścieżki.
- Stała poziomu pliku albo `namespace` z typem lub modyfikatorem jest błędem `not-applicable`.
- `$ws->has(ścieżka)` mówi, czy plik istnieje w bieżącej migawce.
- Parametr jest deklaracją, więc przyjmuje dziecko w roli `doc`. `append(tekst, 'params')` jest dozwolone, tak jak ta sama dyrektywa na selekcji.
- Dyrektywa nie sprawdza, czy rodzaj fragmentu pasuje do miejsca wstawienia; metoda wstawiona do ciała funkcji daje `syntax-after-edit` przy zatwierdzeniu.
- `create()` zgłasza `version` i `not-applicable` przy wywołaniu; `syntax-after-edit` zgłasza zatwierdzenie.
- Blok nowego pliku w `diff()` ma nagłówek `@@ -0,0 +1,N @@`.

### 13.6 Zakres i granice

1. Fragment opisuje deklaracje. Instrukcje i wyrażenia podaje się tekstem (`append('return 1;')`), bo zapis instrukcji metodami powtarzałby składnię języka.
2. Fragment nie powstaje z istniejącego węzła. Kopiowanie kodu między plikami robi się tekstem: `$hit->text`.
3. `create()` tworzy plik; usuwania i przenoszenia plików wersja 0.1 nie ma.
4. Plik reguł (rozdział 4.2) nie ma zapisu fragmentu; w regułach nowy kod podaje się tekstem.

