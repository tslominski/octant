# Testy zgodności Octant

Zestaw przypadków testowych jako dane (dokument 03, rozdział 10.1). Każda implementacja (PHP, potem Python i Rust) czyta te same pliki YAML i porównuje własny wynik z oczekiwanym. Zestaw nie zawiera kodu biblioteki.

## Układ

| Katalog | Zestaw (`suite`) | Co sprawdza | Etap z dokumentu 03, rozdział 11 |
|---|---|---|---|
| `syntax/` | `parse`, `equivalence`, `errors` | lekser, parser, rozwinięcie skrótów, błędy kompilacji | 1 |
| `match/` | `match` | wynik selektora na plikach źródłowych | 2, 3 |
| `api/` | `api` | równoważność łańcucha metod i selektora tekstowego | 4 |
| `edit/` | `edit` | dyrektywy, zatwierdzenie, treść plików po zmianie | 5 |
| `rules/` | `rules` | plik reguł: reguły z `do`, reguły raportujące, kolejność, błędy | 6 |
| `mutate/` | `mutate` | `mutate()` z wydrukiem zachowującym formatowanie; tylko implementacja na nikic/php-parser | 6 |
| `cli/` | `cli` | polecenia `find`, `count`, `apply`, `run`, `schema`, `explain` | 6 (`find`: 4) |
| `build/` | `build` | budowniczy `Code`/`Fragment`, wydruk fragmentu, fragment w dyrektywach, `Workspace::create()` | 10 |
| `semantic/` | `semantic` | poziom S2: `:subtype-of()`, `:referenced`, `:unused`, atrybut `refs`, `renameSymbol()` | 8 |
| `fixtures/` | — | obszary robocze używane przez `match/`; `mutations.php` z mutacjami zestawu `mutate` | — |
| `tools/` | — | narzędzia sprawdzające zestaw | — |

Każdy plik YAML ma pole `suite` i listę `cases`. Każdy przypadek ma `id` (małe litery, cyfry, łącznik; unikalne w całym zestawie) i `spec` (dokument i rozdział, który przypadek sprawdza, np. `02 §3.5`).

Napisy YAML z selektorami zapisuje się w apostrofach; apostrof wewnątrz podwaja się (`'it''s'`). Znak `\` nie wymaga wtedy podwajania: napis YAML `'class#"App\\Domain"'` zawiera dwa znaki `\`, które selektor czyta jako jeden (dokument 02, rozdział 3.3; przypadki `parse-escape-*`, `eq-escape-*`, `name-class-fqn-double-backslash`).

## Zestaw `parse`

```yaml
suite: parse
cases:
  - id: parse-step-flags-name
    spec: '02 §3.2'
    selector: 'class.final#*Factory / method.static#create'
    tree:
      - - {kind: class, names: [{glob: '*Factory'}], flags: [final]}
        - {comb: '/', kind: method, names: [{glob: create}], flags: [static]}
```

`tree` to drzewo selektora w postaci znormalizowanej: lista selektorów złożonych, każdy jest listą kroków. Pola kroku:

| Pole | Wartość | Domyślnie |
|---|---|---|
| `comb` | kombinator przed krokiem: `//`, `/`, `>`, `+`, `~` | `//` dla pierwszego kroku selektora głównego i selektora w `:has()`; `null` dla pierwszego kroku w `:is()`, `:not()`, `:in()`, `:arg()` |
| `kind` | rodzaj, także `php\|declare`; `*` = dowolny | `*` |
| `names` | lista wzorców: `{glob: tekst}` albo `{regex: tekst, flags: 'i'}` | `[]` |
| `flags`, `roles` | listy napisów | `[]` |
| `attrs` | lista `{key}` albo `{key, op, value}`; `value` to `{raw: tekst}`, `{string: tekst}` albo `{regex, flags}` | `[]` |
| `pseudos` | lista `{name, args}`; argument to `{raw}`, `{string}`, `{regex, flags}`, `{glob}` (wzorzec nazwy albo ścieżki) albo `{selectors: drzewo}` | `[]` |

Reguły normalizacji:

1. Skróty są rozwinięte: `iconv()` → `kind: call`, `flags: [function]`, `names: [{glob: iconv}]`; `$x` → `kind: variable`, `names: [{glob: x}]`; `"glob"` na początku kroku → `kind: file`, `pseudos: [{name: path, args: [{glob: glob}]}]`; `:calls(x)` → `:has(/call#x)`; `:first` → `:nth(1)`; `:last` → `:nth(-1)`. Alias użytkownika nie jest rozwijany: zostaje pseudoklasą o swojej nazwie.
2. Kolejność kwalifikatorów w kroku nie ma znaczenia; porównanie sortuje każdą listę (`names`, `flags`, `roles`, `attrs`, `pseudos`) i usuwa z niej powtórzenia.
3. Glob bez cudzysłowu i w cudzysłowie daje ten sam węzeł `{glob}` (znaki `*`, `?`, `**` znaczą w obu zapisach to samo).
4. Argument pseudoklasy ma postać według typu z deklaracji: typ napis → `{string}` (także dla zapisu bez cudzysłowu: `:contains(TODO)` i `:contains("TODO")` dają to samo drzewo); typ wzorzec (`:path`, `:extends`, `:implements`, `:uses`, `:calls`) → `{glob}` albo `{regex, flags}`; typ wyrażenie regularne → `{regex, flags}`; pozostałe typy → `{raw}`.
5. Wartości `raw` zostają tekstem; typowanie według schematu (liczba, data, wersja) należy do walidacji i sprawdza je zestaw `errors`. Wartość atrybutu bez cudzysłowu (`{raw}`) i w cudzysłowie (`{string}`) to różne węzły drzewa.
6. Flagi wyrażenia regularnego tworzą zbiór: są posortowane alfabetycznie, bez powtórzeń.

Zestawy `parse` i `equivalence` porównują drzewo po etapach 1–3 z dokumentu 03, rozdział 8.1 (lekser, parser, rozwinięcie skrótów), bez walidacji względem schematu. Selektor z rodzajem wtyczki niezaładowanej (`rust|impl`) ma więc drzewo, choć jego kompilacja kończy się błędem `unknown-kind`.

Postać tekstowa selektora (`(string) $selector`) nie jest w zestawie zapisana. Runner sprawdza dla każdego przypadku `parse` własność: drzewo → tekst → ponowne parsowanie daje to samo drzewo znormalizowane.

Pola na poziomie przypadku (także w zestawach `equivalence` i `errors`) deklarują rozszerzenia użytkownika potrzebne w przypadku:

- `pseudos: {long: {args: [raw], optional: 1}}` — pseudoklasa użytkownika: typy argumentów (`raw`, `string`, `regex`, `pattern`) i liczba argumentów opcjonalnych liczona od końca (domyślnie 0);
- `aliases: {controllers: 'class#*Controller:not(.abstract)'}` — alias selektora, czyli pseudoklasa bez argumentów.

## Zestaw `equivalence`

```yaml
suite: equivalence
cases:
  - id: eq-qualifier-order
    spec: '02 §3.2'
    selectors: ['method.static#create', 'method#create.static']
  - id: eq-slash-differs
    spec: '02 §3.5'
    equal: false
    selectors: ['class/method', 'class//method']
```

Wszystkie selektory z listy mają to samo drzewo znormalizowane (`equal: true`, domyślnie) albo co najmniej jeden ma inne (`equal: false`).

## Zestaw `errors`

```yaml
suite: errors
cases:
  - id: err-missing-combinator
    spec: '02 §3.1, §8'
    selector: 'class method'
    error: {code: missing-combinator, column: 7}
```

Zestaw zakłada słownik wspólny (dokument 02, rozdziały 2.4–2.6) i załadowaną wtyczkę PHP (dokument 03, rozdział 10.3); innych wtyczek nie ma. Przypadek nie ma obszaru roboczego, dlatego błędy zależne od plików w kontekście (tryb ścisły) należą do zestawu `match`. Treść komunikatu nie jest porównywana.

Przy kilku błędach w jednym selektorze oczekiwany jest pierwszy według kolejności etapów z dokumentu 03, rozdział 8.1 (lekser i parser, walidacja, kompilacja wzorców), a w obrębie etapu pierwszy według kolumny.

Pole `column` jest opcjonalne. Kolumna to numer punktu kodowego Unicode liczony od 1 od początku tekstu selektora; znak końca linii liczy się jak każdy inny znak (CR LF to dwa znaki). Znak wskazywany przez kolumnę:

| Kody | Kolumna wskazuje |
|---|---|
| `unknown-kind`, `unknown-flag`, `unknown-role`, `unknown-attr` | pierwszy znak nazwy, bez `.`, `@`, `[` |
| `attr-not-on-kind`, `bad-value` | pierwszy znak nazwy atrybutu |
| `unknown-pseudo`, `bad-argument`, `nth-zero`, `as-nested` | znak `:` pseudoklasy |
| `missing-combinator` | pierwszy znak kroku, przed którym brakuje kombinatora |
| `line-relation` | pierwszy znak kroku `line` |
| `bad-regex` | początek tokenu `r"` |
| `syntax` — niezamknięty napis | cudzysłów otwierający |
| `syntax` — pozostałe | pierwszy znak, którego lekser czytający od lewej nie może dopasować; dla tokenu odrzuconego w całości (ciąg `bare`, który nie jest rodzajem ani skrótem wywołania; token `r"…"` na początku kroku) pierwszy znak tokenu; koniec tekstu = długość + 1 |

Kody:

| Kod | Sytuacja |
|---|---|
| `syntax` | tekst niezgodny z gramatyką i regułami leksykalnymi (rozdział 4 dokumentu 02): także pusty `raw-value` albo `raw-arg`, biały znak przed `(`, kombinator na początku argumentu `:is()`, `:not()`, `:in()`, `:arg()`, litera albo cyfra bezpośrednio po flagach wyrażenia regularnego |
| `missing-combinator` | po białym znaku zaczyna się nowy krok bez kombinatora |
| `unknown-kind`, `unknown-flag`, `unknown-attr`, `unknown-role`, `unknown-pseudo` | nazwa spoza słownika wspólnego i spoza schematów załadowanych wtyczek; także rodzaj z przedrostkiem wtyczki niezaładowanej |
| `attr-not-on-kind` | atrybut węzła nieznany dla rodzaju kroku |
| `bad-value` | wartości nie da się odczytać w typie atrybutu |
| `bad-argument` | tekst zgodny z gramatyką, ale liczba, postać albo wartość argumentów pseudoklasy niezgodna z deklaracją (`method:nth`, `:first(1)`, `:matches("x")`, `:lines(abc)`, `:nth(+1)`, `:as(self)`) |
| `bad-regex` | wyrażenie regularne nie kompiluje się w PCRE |
| `nth-zero` | wartość 0 w `:nth()` albo w indeksie `:arg()` |
| `as-nested` | `:as()` wewnątrz `:has()`, `:not()`, `:is()`, `:in()`, `:arg()` |
| `line-relation` | krok `line` w położeniu niedozwolonym przez dokument 02, rozdział 2.4 („Położenie kroku `line`”); reguła obejmuje pierwszy krok selektora względnego w `:has()` i kombinator początkowy `>`, `+`, `~` |
| `flag-not-in-language`, `kind-not-in-version` | tylko w trybie ścisłym (`strict: true`) i tylko w zestawie `match` |

## Zestaw `match`

```yaml
suite: match
workspace:
  root: shop                      # katalog fixtures/shop; albo files: {ścieżka: treść}
  languages: {php: '8.2'}         # odpowiednik ->language('php', version: '8.2'); brak = wykrywanie z composer.json
  overrides: [{paths: 'legacy/**', php: '7.4'}]
  now: '2026-11-20T12:00:00Z'     # chwila uruchomienia zapytania dla dat względnych
  timezone: 'UTC'
  mtime: {'src/Old.php': '2026-01-05T10:00:00Z'}    # runner ustawia mtime przed zapytaniem
  parse-errors: ['broken/*.php']  # pliki celowo niepoprawne składniowo
cases:
  - id: match-static-iconv
    spec: '02 §6.7'
    selector: 'method.static//iconv()'
    hits:
      - {file: src/Text/Encoder.php, line: 12, kind: call, name: iconv, text: 'iconv("UTF-8", "ASCII", $s)'}
```

`hits` jest pełną listą dopasowań w kolejności dokumentu (dokument 02, rozdział 3.8). Pliki i katalogi: ścieżki względne porównuje się segment po segmencie (podział na `/`), segmenty bajt po bajcie w UTF-8, bez ustawień regionalnych (`a`, `a/b.php`, `a-b.php`, `a.php`). Węzły jednego pliku: według bajtu początku; przy równym początku przodek stoi przed potomkiem. Pusta lista oznacza brak dopasowań. Pola dopasowania:

| Pole | Znaczenie | Obowiązkowe |
|---|---|---|
| `file` | ścieżka względem korzenia obszaru roboczego | tak (dla `kind: dir` pole `dir`) |
| `kind` | rodzaj węzła ze schematu (konkretny, nie nadrzędny), także gdy selektor użył rodzaju natywnego, np. `php\|Expr_FuncCall` | tak |
| `line` | linia początku węzła, od 1 | tak, poza `file` i `dir` |
| `text` | pełny tekst źródłowy węzła | jedno z `text`, `head` |
| `head` | początek tekstu źródłowego węzła (dla węzłów wieloliniowych); zaczyna się w pierwszym bajcie węzła | jedno z `text`, `head` |
| `endLine` | linia końca węzła | nie |
| `col` | kolumna początku w bajtach, od 1; tylko gdy ten sam tekst występuje w linii więcej niż raz | nie |
| `name` | nazwa węzła | nie |
| `flags` | flagi, które węzeł musi mieć (podzbiór) | nie |
| `attrs` | oczekiwane wartości atrybutów węzła | nie |
| `captures` | `{nazwa: {kind, line, name}}` dla `:as()` | nie |
| `via` | numer (od 0) selektora złożonego z listy po przecinku, który dopasował | nie |

Pola przypadku: `selector`; `context` (selektor, którego wynik jest kontekstem zapytania — odpowiednik `$ws->find(context)->find(selector)`; z kombinatorem początkowym w `selector` odpowiada `members`, `children`, `next`, `nextAll`); `equivalent` (lista selektorów, które dają ten sam wynik; dla nich runner porównuje tylko węzły — plik, rodzaj, zakres — bez pól `via` i `captures`); `strict`; `error` zamiast `hits` dla błędu zależnego od obszaru roboczego.

Runner uruchamia każdy przypadek dwa razy: bez indeksu i z indeksem (dokument 03, rozdział 9, zasada 2).

## Zestaw `api`

```yaml
suite: api
cases:
  - id: api-file-class-method
    spec: '03 §3.3'
    chain: [[file, '*.php'], [class, '*Factory'], [is, final], [method, create], [is, static]]
    selector: 'file#"*.php"/class.final#*Factory/method.static#create'
```

`chain` to wywołania na `Workspace`: `[metoda, argument, …]`. Argument `{q: [[class, '*Factory'], [is, final]]}` oznacza obiekt `Q::class('*Factory')->is('final')`. Selektor zbudowany łańcuchem ma to samo drzewo znormalizowane co `selector`.

Metoda rodzaju z łącznikiem ma nazwę w camelCase (`[enumCase, Active]`); rodzaj swoisty wtyczki i rodzaj natywny parsera zapisuje się przez `kind`: `[kind, 'declare']`, `[kind, 'php|Expr_FuncCall']`. W `[where, klucz, operator, wartość]` wartość YAML typu napis odpowiada napisowi PHP (w drzewie `{string}`), a liczba YAML liczbie PHP (`{raw}`).

Przypadek z polem `error: {code}` zamiast `selector` oczekuje, że zbudowanie selektora łańcuchem zgłasza błąd kompilacji o tym kodzie (kody jak w zestawie `errors`; kolumny się nie porównuje).

## Zestaw `edit`

```yaml
suite: edit
cases:
  - id: edit-attr-type-replace
    spec: '03 §5.1'
    workspace: {languages: {php: '8.2'}, files: {a.php: "<?php\nfunction sum(int $a) {}\n"}}
    selector: 'function#sum/param[type=int]'
    do:
      - attr: {type: float}
    expect:
      files: {a.php: "<?php\nfunction sum(float $a) {}\n"}
```

Przypadek z kilkoma zatwierdzeniami używa `steps: [{selector, do}, …]`; runner wykonuje `commit()` po każdym kroku. Dyrektywy w `do` mają postać z pliku reguł (dokument 03, rozdział 4.2):

| Zapis | Wywołanie |
|---|---|
| `rename: make` | `rename('make')` |
| `attr: {type: float}`, `attr: {type: null}` | `attr('type', 'float')`, `attr('type', null)` |
| `addFlag: final`, `removeFlag: final`, `toggleFlag: final` | jak nazwa |
| `replaceWith: 'szablon'`, `text: 'tekst'`, `wrap: 'szablon'` | jak nazwa |
| `before: 'tekst'`, `after: 'tekst'`, `prepend: 'tekst'`, `append: 'tekst'` | jak nazwa |
| `prepend: {text: 'tekst', role: params}`, `append: {text: 'tekst', role: params}` | `prepend('tekst', 'params')`, `append('tekst', 'params')` |
| `remove: true`, `unwrap: true` | `remove()`, `unwrap()` |
| `addImport: 'Vendor\Tool'`, `addImport: {fqn: 'Vendor\Tool', alias: T}` | `addImport('Vendor\Tool')`, `addImport('Vendor\Tool', 'T')`; przypadki w `edit/imports.yaml` |

Pola dodatkowe kroku i oczekiwania:

| Pole | Znaczenie |
|---|---|
| `touch: {plik: treść}` w kroku | po dodaniu dyrektyw kroku, a przed jego `commit()`, runner zapisuje podaną treść pliku na dysku poza biblioteką (sytuacja błędu `file-changed`) |
| `reuse: N` w kroku zamiast `selector` | dyrektywy kroku trafiają do selekcji uzyskanej w kroku `N` (liczonym od 1), już po zatwierdzeniu tego kroku; dyrektywa kroku `N` zmaterializowała tę selekcję w starszej migawce (dokument 03, rozdziały 3.4 i 4.3), więc oczekiwany jest błąd `stale-node` |
| `expect.skipped: liczba` | liczba edycji pominiętych przez zatwierdzenie i wymienionych w jego raporcie (dokument 03, rozdział 5.3, krok 2), łącznie we wszystkich krokach |

Błąd szablonu ma kod `bad-template` (dokument 03, rozdział 4.1).

`expect.files` podaje pełną treść każdego zmienionego pliku, bajt w bajt. `expect.unchanged` wymienia pliki, które muszą zostać identyczne. `expect.error: {code, step}` oznacza błąd w kroku `step`; pola `files` i `unchanged` obok `error` opisują wtedy treść plików w migawce po nieudanym zatwierdzeniu. Kody: `edit-conflict`, `mutate-conflict`, `syntax-after-edit`, `version`, `not-applicable` (dyrektywa nie ma sensu dla węzła), `bad-template` (błąd rozwinięcia szablonu), `file-changed`, `stale-node`. Opcje obszaru roboczego `eol: crlf` i `bom: true` zamieniają znaki końca linii i dodają znacznik BOM w plikach wejściowych i oczekiwanych.

## Zestaw `rules`

```yaml
suite: rules
cases:
  - id: rules-attr-sum-float
    spec: '03 §4.2'
    workspace: {files: {a.php: "<?php\nfunction sum(int $a) {}\n"}}
    file:
      rules:
        - id: sum-float
          select: 'function#sum/param[type=int]'
          do:
            - attr: {type: float}
    expect:
      files: {a.php: "<?php\nfunction sum(float $a) {}\n"}
```

`file` to treść pliku reguł po odczytaniu YAML (dokument 03, rozdział 4.2). Runner wykonuje plik reguł na obszarze roboczym przypadku, tak jak polecenie `octant run`, bez zapisu na dysk. Budowę i wykonanie pliku reguł podaje dokument 03, rozdział 4.2; tabela poniżej powtarza te reguły i uzupełnia je o szczegóły formatu.

| Reguła | Treść |
|---|---|
| budowa | plik jest dokumentem YAML 1.2 (powtórzony klucz mapy jest niepoprawnym YAML); jest mapą z jednym kluczem `rules` (lista, może być pusta); reguła jest mapą z kluczami `id`, `select`, `do`, `message`, `severity`; inne klucze są błędem |
| pola obowiązkowe | `id` (niepusty napis, unikalny w pliku), `select` (napis), co najmniej jedno z `do`, `message` |
| `do` | niepusta lista; element to mapa z jednym kluczem w postaci z tabeli zestawu `edit`; postać z polem `op` i `mutate` nie są dozwolone; wartość atrybutu w `attr` jest napisem albo `null` — liczba, wartość logiczna i lista YAML są błędem (`default: '0.0'`, nie `default: 0.0`) |
| `severity` | `error`, `warning` albo `info`; domyślnie `warning` |
| kontrola | budowa wszystkich reguł, potem kompilacja wszystkich selektorów; dopiero po niej wykonuje się pierwsza reguła |
| wykonanie | reguły w kolejności z pliku; reguła z `message` daje jeden wpis raportu na dopasowanie (z kodu sprzed własnego `do`); po regule z `do` następuje `commit()`, więc następna reguła widzi kod po zmianie |
| wpis raportu | `rule`, `severity`, `file`, `line` (linia początku węzła w migawce, na której reguła się wykonała, czyli po regułach wcześniejszych; brak dla węzłów `file` i `dir`), `message` (szablon z dokumentu 03, rozdział 4.1, rozwinięty dla dopasowania) |
| błędy | budowa pliku: `bad-rules`; selektor: kod błędu kompilacji; wykonanie: kod błędu modyfikacji (`not-applicable`, `bad-template`, `version`, `edit-conflict`, `syntax-after-edit`); błąd wykonania przerywa plik, a obszar roboczy wraca do migawki sprzed pierwszej reguły |

Pola oczekiwania:

| Pole | Znaczenie |
|---|---|
| `expect.reports` | pełna lista wpisów raportu w kolejności: reguły według pliku, dopasowania według dokumentu; obowiązkowe, gdy plik ma regułę z `message` |
| `expect.files`, `expect.unchanged` | jak w zestawie `edit`: treść zmienionych plików po wykonaniu wszystkich reguł i pliki bez zmian |
| `expect.error: {code, rule}` | błąd; `rule` to `id` reguły, brak pola dla błędu, którego nie da się przypisać regule; `expect.unchanged` obok `error` wymienia pliki, których treść w migawce po błędzie jest równa treści wejściowej (po błędzie kontroli i po błędzie wykonania) |

## Zestaw `mutate`

```yaml
suite: mutate
cases:
  - id: mut-remove-static
    spec: '03 §4.5, §5.2'
    workspace: {files: {a.php: "<?php\nclass A { public static function make() {} }\n"}}
    selector: 'method#make'
    mutate: remove-static
    expect:
      files: {a.php: "<?php\nclass A { public function make() {} }\n"}
```

`mutate` to nazwa mutacji z pliku `fixtures/mutations.php`. Plik zwraca tablicę nazwa → domknięcie, które zmienia w miejscu węzeł nikic/php-parser 5.x; runner przekazuje domknięcie do `mutate()`. Zestaw dotyczy wyłącznie implementacji na tym parserze: implementacje w innych językach go pomijają. Oczekiwana treść plików to wynik `PrettyPrinter\Standard::printFormatPreserving()` drukarki utworzonej z opcjami pliku (dokument 03, rozdział 4.5, reguła 6): `new Standard(['newline' => znak końca linii pliku, 'indent' => jednostka wcięcia pliku, 'phpVersion' => wersja języka pliku])`. Oczekiwania policzono na nikic/php-parser 5.9.0; `composer.json` dopuszcza `^5.0`, więc inna wersja 5.x może drukować wstawiane fragmenty inaczej.

Przypadek z kilkoma krokami używa `steps`. Krok ma `selector` albo `reuse` (jak w zestawie `edit`) i dokładnie jedno z `mutate`, `do`. Runner wykonuje `commit()` po każdym kroku, chyba że krok ma `commit: false`; kroki bez zatwierdzenia trafiają do zatwierdzenia najbliższego następnego kroku. Krok z polem `fails: kod` oczekuje, że wywołanie `mutate()` albo dyrektyw tego kroku zgłosi błąd o tym kodzie; `fails: exception` oznacza wyjątek rzucony przez domknięcie mutacji (dowolny `Throwable`, który nie jest błędem biblioteki). Runner przechwytuje oczekiwany błąd i wykonuje dalsze kroki, razem z zatwierdzeniem tego kroku; brak błędu albo inny błąd kończy przypadek niepowodzeniem. Ostatni krok nie może mieć `fails`. `expect.files`, `expect.unchanged` i `expect.error: {code, step}` mają znaczenie z zestawu `edit`; błąd zgłoszony przez zatwierdzenie ma numer kroku, który to zatwierdzenie wykonuje.

Zestaw sprawdza reguły z dokumentu 03, rozdział 4.5: domknięcie wykonuje się przy wywołaniu, a kolejne `mutate()` na tym samym pliku przed zatwierdzeniem działa na tej samej kopii drzewa (reguła 1); `mutate()` na węźle bez węzła natywnego (`file`, `dir`, `line`, `comment`) jest błędem `not-applicable` dla całej selekcji, zgłaszanym przez wywołanie, i żadne domknięcie się wtedy nie wykonuje (reguła 2); wyjątek z domknięcia przechodzi do wywołującego, a kopia drzewa wraca do stanu sprzed tego wywołania (reguła 3); mutacja, która nie zmienia wydruku pliku, nie daje edycji ani `mutate-conflict` (reguła 4); `mutate-conflict` dotyczy pliku i zgłasza go zatwierdzenie (reguła 5); drukarka dostaje znak końca linii, wcięcie i wersję pliku (reguła 6); edycja obejmuje zakres węzła selekcji — dla węzłów zagnieżdżonych zakres węzła zewnętrznego — a węzły w tym zakresie liczą się w kontroli wersji z rozdziału 5.3, krok 5, jako wstawione; błąd `version` zgłasza zatwierdzenie (reguła 7).

## Zestaw `cli`

```yaml
suite: cli
cases:
  - id: cli-find-text
    spec: '03 §6.5'
    workspace: {files: {src/a.php: "<?php\nfunction sum() {}\n"}}
    args: [find, 'function', src/]
    expect:
      exit: 0
      stdout: "src/a.php:2: function sum() {}\n"
```

Runner zapisuje pliki obszaru roboczego w katalogu tymczasowym i uruchamia polecenie `octant` z argumentami `args`, z tym katalogiem jako bieżącym. Opcje `eol` i `bom` obszaru roboczego dotyczą plików na dysku (wejściowych i oczekiwanych), nie standardowego wyjścia.

| Pole oczekiwania | Znaczenie |
|---|---|
| `exit` | kod wyjścia: 0 powodzenie, także `apply` z dopasowaniami bez edycji; 1 brak dopasowań (`find`, `apply`) albo wpis raportu z `severity: error` (`run`); 2 błąd wywołania, selektora, pliku reguł albo modyfikacji |
| `stdout` | standardowe wyjście dokładnie, bajt w bajt |
| `stdout_json` | standardowe wyjście jest tablicą JSON tej samej długości; każdy element zawiera podane pola o podanych wartościach (porównanie podzbioru, także w mapach zagnieżdżonych; listy porównuje się w całości) |
| `stdout_contains` | każdy napis z listy występuje na standardowym wyjściu; używane tam, gdzie dokument 03 nie podaje postaci wyjścia (`--format=ast`, `schema`, `explain`) |
| `stderr_contains` | każdy napis z listy występuje na wyjściu błędów; dla błędu selektora, pliku reguł i modyfikacji jest to kod błędu, dla błędu wywołania (nieznane polecenie albo opcja, brak argumentu, ścieżka, która nie istnieje) kod `usage`; przy kodzie 2 pole jest obowiązkowe i niepuste |
| `files` | pełna treść plików na dysku po wykonaniu: zmienionych albo utworzonych (`--root`) |
| `unchanged`, `absent` | pliki, które muszą zostać identyczne; ścieżki, które nie mogą istnieć |

Dokładnie jedno z `stdout`, `stdout_json`, `stdout_contains` jest obowiązkowe. Przy kodzie 2 standardowe wyjście jest puste, a żaden plik nie jest zapisany. Przy kodzie 1 polecenie `run --write` zapisuje pliki. Standardowe wyjście jest w UTF-8 ze znakiem końca linii LF, niezależnie od systemu i ustawień regionalnych; wyjątkiem są linie diffu, które niosą znaki końca linii pliku.

Postać wyjścia przyjęta w zestawie:

| Polecenie | Wyjście |
|---|---|
| `find` | linia `ścieżka:linia: pierwsza linia tekstu węzła`; dla węzłów `file` i `dir` sama ścieżka; kolejność dokumentu; ścieżki względem katalogu bieżącego |
| `find --format=json` | tablica JSON dopasowań w postaci z dokumentu 03, rozdział 3.4 |
| `count` | liczba dopasowań i znak końca linii; kod 0 także dla zera |
| `apply`, `run` z `--diff` | zunifikowany diff z dokumentu 03, rozdział 4.4: nagłówki `--- a/ścieżka` i `+++ b/ścieżka` bez dat, 3 linie kontekstu, bloki łączone jak w GNU `diff -u` (odstęp do 6 niezmienionych linii daje jeden blok), pliki w kolejności dokumentu; bez `--diff` i bez `--write` polecenie działa jak z `--diff` |
| `apply`, `run` z `--write` | ścieżki zapisanych plików, po jednej w linii, w kolejności dokumentu, po diffie, jeżeli podano też `--diff`; ścieżki są względne wobec korzenia obszaru roboczego, także z `--root`; `--root` bez `--write` jest błędem wywołania |
| `run` | przed diffem i ścieżkami wpisy raportu: `ścieżka:linia: severity [id] komunikat` (dla węzłów `file` i `dir` bez `:linia`) |

Argumenty po selektorze w `find`, `count` i `apply` są ścieżkami plików albo katalogów, które zawężają obszar roboczy; korzeniem jest zawsze katalog bieżący. Manifestu z wersją języka (`composer.json`) polecenie szuka od pliku w górę najdalej do korzenia obszaru roboczego. `--attr klucz=wartość` i `--attr=klucz=wartość` są równoważne; klucz kończy się na pierwszym znaku `=`.

## Zestaw `build`

Zestaw sprawdza rozdział 13 dokumentu 03: budowę fragmentu wywołaniami `Code::…`, jego wydruk, użycie w dyrektywach selekcji i tworzenie plików. Przypadek ma jedną z dwóch postaci.

**Wydruk** — pole `build`:

```yaml
suite: build
cases:
  - id: build-flag-method-public-static
    spec: '03 §13.3'
    build: [[method, of], [addFlag, public, static]]
    equivalent:
      - [[method, of], [addFlag, static, public]]
    expect:
      text: |-
        public static function of()
        {
        }
```

`build` to łańcuch wywołań `[metoda, argument, …]`, zapisany jak `chain` w zestawie `api`. Pierwsze wywołanie jest statyczne (`Code::method('of')`), następne idą na wynik poprzedniego. Runner wywołuje `render(język, wersja)` na wyniku łańcucha i porównuje tekst z `expect.text` bajt w bajt (bez końcowego znaku końca linii). Pole `render: {lang: php, version: '8.2'}` podaje argumenty `render()`; domyślnie `php` i `8.3`. Każdy łańcuch z `equivalent` daje ten sam tekst. `expect.error: {code}` oznacza błąd zgłoszony przez dowolne wywołanie łańcucha albo przez `render()`; runner nie rozróżnia, które.

Argumenty wywołania:

| Zapis YAML | Znaczenie |
|---|---|
| napis | argument pozycyjny: nazwa, flaga, klucz albo wartość atrybutu, tekst, rola |
| `null` | wartość `null` (`[attr, type, null]`) |
| lista napisów | wartość listowa atrybutu (`[attr, implements, [A, B]]`) |
| mapa na końcu wywołania metody rodzaju | argumenty nazwane PHP: `[param, amount, {type: int}]` = `Code::param('amount', type: 'int')` |
| `{code: łańcuch}` | fragment zbudowany osobnym łańcuchem `Code::…` (argument `append()` i `prepend()`) |
| `{ref: nazwa}` | fragment z pola `fragments` przypadku |

Metoda rodzaju z łącznikiem ma nazwę w camelCase (`enumCase`); rodzaj podany napisem zapisuje się `[kind, trait-use, Timestamps]`. Liczby i wartości logiczne są w łańcuchu zawsze napisami w apostrofach (`{value: '1'}`), bo wartość atrybutu jest tekstem źródłowym.

**Użycie** — pole `workspace`:

```yaml
  - id: use-append-to-empty-class
    spec: '03 §13.4'
    workspace: {files: {a.php: "<?php\nclass A\n{\n}\n"}}
    selector: 'class#A'
    use: append
    code: [[method, x], [addFlag, public]]
    expect:
      files: {a.php: "<?php\nclass A\n{\n    public function x()\n    {\n    }\n}\n"}
      find:
        - selector: 'class#A/method#x.public'
          count: 1
```

Przypadek z kilkoma krokami ma pole `steps`. Runner wykonuje `commit()` po każdym kroku, chyba że krok ma `commit: false`; kroki bez zatwierdzenia trafiają do zatwierdzenia najbliższego następnego kroku. Pole `fragments: {nazwa: łańcuch}` buduje fragmenty przed pierwszym krokiem; fragment nazwany zachowuje miejsce, w którym skończył się jego łańcuch.

| Krok | Wywołanie |
|---|---|
| `selector`, `use`, `code`, opcjonalnie `role` | `$ws->find(selector)->use(fragment)` dla `use` równego `append`, `prepend`, `before`, `after`, `replaceWith`; `role` to drugi argument `append()` i `prepend()`; `code` to łańcuch albo `{ref: nazwa}` |
| `create: ścieżka`, `items: [łańcuch albo {ref}, …]` | `$ws->create(ścieżka, fragment, …)` |
| `create: ścieżka`, `text: 'treść'` | `$ws->create(ścieżka, treść)` |
| `extend: nazwa`, `calls: [[metoda, …], …]` | dalsze wywołania na fragmencie nazwanym, od miejsca, w którym skończył się jego łańcuch |
| `reset: true` | `$ws->reset()` |

Pola oczekiwania:

| Pole | Znaczenie |
|---|---|
| `expect.files`, `expect.unchanged` | jak w zestawie `edit`; `files` obejmuje też pliki utworzone i jest równe wynikowi `dump()` |
| `expect.absent` | ścieżki, których nie ma w migawce po wykonaniu kroków |
| `expect.error: {code, step}` | błąd w kroku `step`, zgłoszony przez wywołanie kroku albo przez jego zatwierdzenie; po błędzie runner wywołuje `reset()`, a pozostałe pola opisują migawkę po nim |
| `expect.find: [{selector, count}]` | po wykonaniu kroków selektor zwraca na bieżącej migawce `count` dopasowań (własność z dokumentu 03, rozdział 13.5) |
| `expect.diff` | pełny wynik `diff()` wywołanego zamiast `commit()` ostatniego kroku |
| `write: true` na poziomie przypadku, `expect.written` | obszar roboczy leży na dysku; po krokach runner wywołuje `write()`, porównuje zwrócone ścieżki z `expect.written` i treść plików na dysku z `expect.files` |

Kody błędów: kody zestawu `edit` oraz `file-exists`, `unknown-kind`, `unknown-flag`, `unknown-attr`.

Oczekiwany tekst to układ `PrettyPrinter\Standard` z nikic/php-parser 5.9.0 (dokument 03, rozdział 13.5, reguła 2): `enum Status : string`, `declare (strict_types=1);`, składowe klasy bez pustych linii między sobą, modyfikatory w kolejności drukarki. Inna wersja 5.x może drukować te miejsca inaczej.

Reguły, na których opierają się przypadki. Kolumna „Źródło” podaje miejsce w dokumencie 03; „zestaw” oznacza regułę przyjętą przez zestaw, której rozdział 13 nie zawiera.

| Reguła | Przypadki | Źródło |
|---|---|---|
| `render()` drukuje fragment od korzenia, tak jak dyrektywa i `create()`; wynik nie ma końcowego znaku końca linii | `chain-rule2-render-from-root`, `build-namespace` | 13.5 reguła 6 |
| właściwość bez flagi modyfikatora drukuje się ze słowem `public` | `build-property` | 13.5 reguła 1 |
| wydruk wstawia jedną pustą linię między składowymi klasy różnego rodzaju i między metodami oraz między blokiem `use` a następną deklaracją; składowe tego samego rodzaju inne niż metody stoją bez pustej linii; tekst użytkownika nie dostaje pustych linii | `build-class-members-in-order`, `build-trait-members`, `build-enum-with-method`, `build-namespace-with-imports-and-class`, `chain-append-two-fragments` | zestaw |
| metoda z flagą `abstract` i metoda interfejsu nie mają ciała; tekst w roli `body` takiej metody jest błędem `not-applicable` | `build-flag-method-abstract`, `build-interface-method-without-body`, `build-err-body-on-abstract-method`, `build-err-body-on-interface-method` | 13.5 uzupełnienia |
| atrybut `type` wyliczenia to typ bazowy | `build-enum-backed` | 13.5 uzupełnienia |
| `kind('declare', nazwa, value: …)`: nazwa dyrektywy i jej wartość | `build-kind-declare` | 13.5 uzupełnienia |
| flagi `variadic` i `by-ref` parametru są modyfikatorami | `build-flag-param-*` | 13.5 uzupełnienia |
| `attr('visibility', …)` ustawia, zamienia albo (dla `null`) usuwa flagę widoczności | `build-attr-visibility-*` | 13.5 uzupełnienia |
| napis w atrybucie listowym jest listą jednoelementową; lista w `extends` klasy z więcej niż jedną nazwą jest błędem `not-applicable` | `build-attr-class-implements-single`, `build-err-class-two-base-classes` | 13.5 uzupełnienia (dwie klasy bazowe); zestaw (napis jako lista) |
| tekst jest dozwolony w rolach `body`, `doc` i `params`; parametr przyjmuje rolę `doc`; każda niepusta linia tekstu w `body` dostaje wcięcie miejsca, końcowy znak końca linii tekstu jest pomijany | `build-method-body-text-multiline`, `build-body-text-*`, `chain-text-in-params-role*`, `chain-doc-on-param` | 13.5 uzupełnienia (`params`, `doc` parametru); zestaw (wcięcie tekstu) |
| `append()` i `prepend()` nie wracają do przodka (reguła 1 dotyczy metod rodzajów); kilka fragmentów w `prepend()` zachowuje kolejność argumentów | `chain-err-append-*`, `chain-prepend-two-fragments-keep-order` | 13.3 (brak powrotu); zestaw (kolejność w `prepend()`) |
| ostatni argument `append()`/`prepend()` jest rolą tylko wtedy, gdy jest nazwą roli ze słownika; każdy inny napis jest kolejnym tekstem | `chain-append-three-texts`, `chain-append-two-texts-and-role` | 13.3 |
| sygnatura, której linia z wcięciem miejsca wstawienia przekracza 120 znaków, ma każdy parametr w osobnej linii, przecinek końcowy od PHP 8.0 i klamrę otwierającą w linii nawiasu zamykającego | `build-signature-*`, `use-append-signature-*` | 13.5 reguła 3; klamra: zestaw |
| fragment wstawiany do `namespace X;` bez klamr trafia do instrukcji do następnej deklaracji `namespace` albo końca pliku | `use-*-class-to-*unbraced-namespace` | 4.1 |
| fragmenty o różnych rolach domyślnych w jednym `append()` oraz fragment w roli, której rodzic nie ma dla rodzaju dziecka (parametr w roli `body`), są błędem `not-applicable` | `chain-err-append-mixed-default-roles`, `chain-err-append-fragment-wrong-explicit-role` | 13.3, 13.4 |
| atrybut ze słownika, którego rodzaj nie przyjmuje albo który jest wyliczany z kodu (`lines`, `fqn`), jest błędem `not-applicable`; modyfikator poprawny dla innego rodzaju też | `build-err-attr-*`, `build-err-flag-static-on-class` | 13.5 uzupełnienia; zestaw (atrybuty wyliczane) |
| stała bez wartości i modyfikator stałej poza klasą są błędem `not-applicable` | `build-err-const-*` | 13.5 uzupełnienia |
| `render()` z wersją, w której konstrukcja nie istnieje, zgłasza `version` | `build-err-version-*` | 13.5 reguła 6 |
| fragment w dyrektywie drukuje się jednostką wcięcia pliku docelowego | `use-append-tab-indented-file`, `use-append-two-space-indented-file` | 13.5 reguła 7 |
| dyrektywa nie sprawdza, czy rodzaj fragmentu pasuje do miejsca wstawienia; wynik niepoprawny składniowo odrzuca zatwierdzenie | `use-err-method-fragment-in-function-body` | 13.5 uzupełnienia |
| treść nowego pliku: `<?php`, pusta linia, wydruk fragmentów w kolejności argumentów, końcowy znak końca linii; `create()` z tekstem zapisuje tekst bez zmian, bez nagłówka | `create-one-fragment`, `create-several-fragments`, `create-text` | 13.5 reguła 8 |
| fragmentem pliku jest rodzaj dozwolony na poziomie pliku (`namespace`, `import`, `class`, `interface`, `trait`, `enum`, `function`, `const`, `declare`); inny daje `not-applicable` | `create-err-not-applicable-*` | 13.5 reguła 8 |
| `create()` zgłasza `version` i `not-applicable` przy wywołaniu; tekst nowego pliku i tekst ciała sprawdza zatwierdzenie (`syntax-after-edit`) | `create-err-version-*`, `create-err-syntax-*` | 13.5 uzupełnienia |
| diff nowego pliku: `--- /dev/null`, `+++ b/ścieżka`, blok `@@ -0,0 +1,N @@` | `create-diff-*` | 13.5 uzupełnienia |
| metoda rodzaju dodaje dziecko według tabeli z 13.3; deklarację w ciele funkcji podaje się tekstem | `chain-rule1-class-after-function-goes-to-namespace`, `chain-err-function-in-method` | 13.3 reguła 1 |
| `end()` wraca do rodzica w drzewie fragmentu; na korzeniu nie zmienia pozycji | `chain-end-after-rule1-goes-to-tree-parent`, `chain-end-on-root-stays` | 13.3 |
| dyrektywa, `create()` i `append()` fragmentu kopiują przekazany fragment; fragment pozostaje zmienny | `use-rule4-*`, `use-fragment-reused-after-change`, `create-rule4-fragment-copied-at-create` | 13.3 reguła 4 |
| selektor `enum[type=…]` wybiera wyliczenie z typem bazowym | `create-version-from-workspace` | 13.5 uzupełnienia; dokument 02, rozdział 2.6 |
| właściwość i `trait-use` w interfejsie oraz właściwość w wyliczeniu są błędem `not-applicable`: tabela z 13.3 je przyjmuje, a język PHP ich nie ma | `chain-err-property-on-interface`, `chain-err-property-on-enum` | 13.3, 13.4 |

## Zestaw `semantic`

Poziom S2 warstwy semantycznej (dokument 03, rozdział 7.1): pseudoklasy `:subtype-of(X)`, `:referenced`, `:unused`, atrybut `refs` i dyrektywa `renameSymbol()`. Pliki: `semantic/subtype.yaml`, `semantic/references.yaml`, `semantic/rename.yaml`. Przypadek ma jedną z trzech postaci, rozpoznawaną po polu `hits`, `error` albo `expect`.

```yaml
suite: semantic
workspace:                       # opcjonalny obszar roboczy wspólny dla przypadków pliku
  files: {src/Models/User.php: "<?php\n…"}
cases:
  - id: sub-class-direct-and-indirect        # 1. zapytanie: pola jak w zestawie match
    spec: '03 §7.1'
    selector: 'class:subtype-of(Model)'
    hits:
      - {file: 'src/Models/User.php', line: 6, kind: class, name: 'User', head: 'class User extends Model implements Auditable'}

  - id: ref-method-unused                    # atrybut refs w polu attrs
    workspace: {files: {src/Service.php: "<?php\n…"}}
    selector: 'method:unused'
    hits:
      - {file: 'src/Service.php', line: 29, kind: method, name: 'dead', head: 'private function dead(): void', attrs: {refs: 0}}

  - id: sub-err-no-argument                  # 2. błąd kompilacji selektora
    selector: 'class:subtype-of'
    error: {code: bad-argument, column: 6}

  - id: ren-method-unresolved-skip           # 3. dyrektywy: pola jak w zestawie edit
    workspace: {files: {…}}
    selector: 'class#UserRepo/method#save'
    do: [{renameSymbol: {name: persist, unresolved: skip}}]
    expect:
      files: {src/repos.php: "<?php\n…"}
      unchanged: [src/main.php]
```

Obszar roboczy:

| Zapis | Znaczenie |
|---|---|
| `workspace` na poziomie pliku | obszar roboczy przypadków, które nie mają własnego |
| `workspace: {files: …}` w przypadku | własny obszar roboczy przypadku |
| `workspace: {exclude: […]}` w przypadku, bez `files` | pliki z poziomu pliku zestawu i podane opcje |
| `exclude: ['tests/**']` | odpowiednik `$ws->exclude('tests/**')`; pliki wyłączone nie należą do tablicy symboli i nie dają dopasowań |
| `include: ['src/**']` | odpowiednik `$ws->include('src/**')`; tablica symboli i dopasowania obejmują tylko pliki pasujące do globów |
| `eol: crlf` | jak w zestawie `edit`: pliki wejściowe i oczekiwane mają znaki końca linii CRLF |

Zapytanie (`hits`): pola `selector`, `context`, `equivalent` i pola dopasowań jak w zestawie `match`. `attrs: {refs: N}` podaje dokładną wartość atrybutu `refs` dopasowanego węzła. Tablica symboli obejmuje cały obszar roboczy także wtedy, gdy przypadek ma `context`.

Błąd kompilacji (`error: {code, column}`): selektor nie kompiluje się; kody i kolumny jak w zestawie `errors`.

Dyrektywy (`expect`): `selector` i `do` albo `steps: [{selector, do, commit}]`. Runner wykonuje `commit()` po każdym kroku; krok z `commit: false` trafia do tego samego zatwierdzenia co krok następny. Dyrektywy w `do` mają postać z zestawu `edit`, a do nich dochodzi:

| Zapis | Wywołanie |
|---|---|
| `renameSymbol: Customer` | `renameSymbol('Customer')` |
| `renameSymbol: {name: persist, unresolved: skip}` | `renameSymbol('persist', unresolved: Unresolved::Skip)`; wartości `fail`, `skip`, `rename` |

`expect.files` podaje pełną treść każdego zmienionego pliku, `expect.unchanged` wymienia wszystkie pozostałe pliki obszaru roboczego: każdy plik stoi w dokładnie jednym z tych pól. `expect.error: {code, step}`: kody zestawu `edit` oraz `symbol-exists` i `ambiguous-reference`. Błędy `symbol-exists`, `ambiguous-reference` i `not-applicable` zgłasza wywołanie dyrektywy, więc `step` jest krokiem tej dyrektywy, a zbiór zmian nie dostaje jej edycji. Błąd `edit-conflict` zgłasza zatwierdzenie; `step` jest wtedy krokiem, po którym runner wywołał `commit()`.

Oczekiwania tego zestawu policzyła implementacja referencyjna poziomu S2 napisana według rozdziału 7.1 na nikic/php-parser 5.9.0 (tablica symboli, odwołania, zmiana nazw); trafienia selektora bez pseudoklas poziomu S2 dała implementacja etapów 1–7. Błędy `symbol-exists` z kontroli przekierowania odwołań (przypadki `ren-err-*-redirects-*`, `ren-err-*-captures-*`, `ren-err-*-collides-with-*import*`, `ren-err-second-rename-collides-with-pending`, `ren-err-selection-gives-two-symbols-one-name`) oraz konflikt `ren-conflict-with-rename-directive` są wyprowadzone ręcznie z tabeli sytuacji w rozdziale 7.1 i z rozdziału 5.3.

Reguły rozdziału 7.1 mają przypadki o identyfikatorach `sub-*` (`:subtype-of()`), `ref-*` (odwołania, `:referenced`, `:unused`, `refs`) i `ren-*` (`renameSymbol()`). Reguły, których rozdział 7.1 nie podaje, a które zestaw utrwala:

| Reguła | Przypadki |
|---|---|
| atrybut `refs` mają rodzaje `class-like` z podrzędnymi, `function`, `method`, `property`, `const`, `enum-case`; rodzaj nadrzędny `function-like` (obejmuje `closure`) daje `attr-not-on-kind` | `ref-err-refs-on-kind-without-symbol`, `ref-err-refs-on-closure`, `ref-err-refs-on-function-like` |
| nazwy `class-like`, funkcji i metod porównuje się w odwołaniach bez rozróżniania wielkości liter, nazwy właściwości, stałych i przypadków wyliczeń z rozróżnianiem | `sub-case-insensitive`, `ref-function-call`, `ref-method-name-case-insensitive`, `ref-property-name-case-sensitive`, `ren-err-class-exists-other-case`, `ren-class-change-of-letter-case` |
| napis jest odwołaniem możliwym w każdym miejscu kodu, nie tylko jako argument funkcji przyjmującej callable; początkowy `\` w napisie jest pomijany; napis z interpolacją i napis z nawiasami nie są odwołaniami | `ref-function-name-in-string-is-possible-reference`, `ref-function-full-name-in-string`, `ref-function-string-built-from-parts-is-not-a-reference` |
| napis `Klasa::metoda` i tablica `[wyrażenie, 'nazwa']` nie są odwołaniami do klasy | `ref-class-name-in-callable-string-is-not-a-class-reference` |
| interfejsy `UnitEnum` i `BackedEnum`, które PHP nadaje wyliczeniu niejawnie, nie należą do łańcucha `:subtype-of()` | `sub-enum-implicit-interfaces-are-not-in-chain` |
| `:subtype-of()` na węźle innym niż `class-like` nie dopasowuje niczego i nie jest błędem | `sub-on-node-that-is-not-class-like` |
| odwołanie możliwe bez wystąpienia nazwy (`from()`, `tryFrom()`, `cases()` wobec przypadków wyliczenia) nie daje błędu `ambiguous-reference` | `ren-enum-case-with-from-is-not-blocked` |
| klasy, interfejsy, traity i wyliczenia jednej przestrzeni nazw mają wspólny zakres nazw; stała klasy i przypadek wyliczenia też | `ren-err-class-collides-with-interface`, `ren-err-const-collides-with-enum-case` |
| błąd `symbol-exists` albo `not-applicable` dla jednego symbolu selekcji albo jednego członka rodziny metody odrzuca dyrektywę dla całej selekcji | `ren-err-mixed-selection`, `ren-err-selection-gives-two-symbols-one-name`, `ren-err-method-family-member-with-outside-ancestor` |
| edycja `renameSymbol()` leżąca w zakresie instrukcji usuwanej w tym samym zatwierdzeniu jest pomijana (rozdział 5.3) | `ren-with-remove-of-statement-containing-reference` |
| błędy argumentu `:subtype-of`: brak argumentu i dwa argumenty to `bad-argument` w kolumnie nazwy pseudoklasy, pusta lista `()` to `syntax` | `sub-err-no-argument`, `sub-err-empty-argument`, `sub-err-two-arguments` |

## Narzędzia

```
OCTANT_PHP_PARSER_AUTOLOAD=/ścieżka/do/vendor/autoload.php python3 tools/validate.py [plik.yaml …]
python3 tools/selector.py 'class.final/method'      # drzewo znormalizowane albo błąd
```

`tools/validate.py` sprawdza zestaw bez implementacji biblioteki:

1. budowę plików YAML i unikalność `id`;
2. każdy selektor parserem referencyjnym `tools/selector.py`, napisanym według rozdziałów 3, 4 i 8 dokumentu 02: parser, walidacja względem słownika wspólnego (rodzaje, flagi, role, atrybuty według rodzaju, typy wartości, deklaracje pseudoklas) i kompilacja wyrażeń regularnych w PCRE przez polecenie `php` (bez `php` wyrażenia nie są sprawdzane);
3. drzewa z `parse`, równoważności z `equivalence`, kody i kolumny z `errors`;
4. łańcuchy z `api` przez tłumaczenie według tabeli z dokumentu 03, rozdział 3.3;
5. każde oczekiwane dopasowanie: plik istnieje, linia zawiera tekst, a w pliku PHP istnieje węzeł nikic/php-parser 5.x klasy odpowiadającej rodzajowi (dokument 03, rozdział 10.3), który zaczyna się w tej linii i ma ten tekst; kolejność trafień: ścieżki segment po segmencie, w pliku numery linii niemalejąco;
6. składnię plików PHP przed zmianą i po zmianie w wersji języka obszaru roboczego;
7. w zestawie `rules`: budowę pliku reguł według tabeli z rozdziału „Zestaw `rules`”, selektory reguł, zgodność `expect.error` z wynikiem tej kontroli, pola i kolejność wpisów raportu;
8. w zestawie `mutate`: pola kroków i obecność mutacji w `fixtures/mutations.php`;
9. w zestawie `cli`: pola oczekiwania, selektor poleceń `find`, `count`, `apply`, `explain` i plik reguł polecenia `run`;
10. w zestawie `build`: budowę łańcuchów (nazwy metod, typy argumentów, odwołania `ref`), pola kroków i oczekiwań, selektory kroków i pola `find`, składnię oczekiwanego wydruku (w otoczce odpowiedniej dla rodzaju korzenia) i plików po zmianie.
11. w zestawie `semantic`: postać przypadku (`hits`, `error` albo `expect`), dopasowania jak w zestawie `match` (z polem `attrs.refs`), kod i kolumnę błędu kompilacji parserem referencyjnym, pola kroków i dyrektywy `renameSymbol`, to, że każdy plik obszaru roboczego stoi w `expect.files` albo `expect.unchanged`, oraz składnię plików przed zmianą i po zmianie.

Walidator nie wykonuje selektorów, reguł, mutacji, poleceń ani łańcuchów budowniczego. Nie buduje też tablicy symboli: list `hits`, wartości `refs` i plików po `renameSymbol()` w zestawie `semantic` nie sprawdza. To, czy lista `hits` jest pełna, czy plik po zmianie jest zgodny ze specyfikacją i czy wyjście polecenia jest poprawne, sprawdza dopiero implementacja. Wymagania narzędzi: Python 3 z PyYAML, PHP z nikic/php-parser 5.x.
