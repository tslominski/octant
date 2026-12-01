# Specyfikacja DSL selektorów kodu

Wersja robocza 0.1, 2026-11-20. Nazwa biblioteki: **Octant** (stan rejestrów: `README.md`).

Dokument opisuje język selektorów: model danych, składnię, gramatykę, semantykę i przykłady. Interfejs programistyczny, architekturę wtyczek i algorytm opisuje `03-api-architektura-algorytm.md`.

## 1. Zakres

Selektor wybiera węzły z jednego drzewa, które obejmuje katalogi, pliki i kod źródłowy. Ten sam selektor działa dla każdego języka, którego wtyczka jest załadowana. Selektor niczego nie zmienia; zmiany opisuje interfejs z dokumentu 03.

Język selektorów w wersji 0.1 dopasowuje **składnię**, nie znaczenie. Selektor `iconv()` wybiera wywołania zapisane jako `iconv(...)`. Nie wybiera `call_user_func('iconv', ...)` ani `$f = 'iconv'; $f(...)`. Informacje semantyczne (pełne nazwy, typy) dostarcza opcjonalna warstwa opisana w dokumencie 03, rozdział 7.

## 2. Model danych

### 2.1 Drzewo obszaru roboczego

Obszar roboczy (workspace) to jedno drzewo:

```
workspace
└── dir            katalogi
    └── file       pliki
        └── …      węzły kodu dostarczone przez wtyczkę języka pliku
```

Węzły `dir` i `file` buduje rdzeń biblioteki z systemu plików. Węzły poniżej `file` dostarcza wtyczka języka. Plik w języku bez wtyczki nie ma węzłów kodu; ma węzły `line` (rozdział 2.4).

Korzeń obszaru roboczego jest węzłem `workspace`. Jest kontekstem zapytania; nie ma rodzaju `dir`, nie ma atrybutów i nie występuje w wyniku. Selektor `dir` nie wybiera korzenia.

### 2.2 Węzeł

Każdy węzeł ma siedem cech. Selektor odwołuje się do każdej cechy osobnym znakiem.

| Cecha | Znaczenie | Zapis w selektorze | Przykład |
|---|---|---|---|
| rodzaj (kind) | typ węzła ze słownika, np. `class`, `method`, `call` | słowo | `class` |
| nazwa | identyfikator węzła, jeżeli węzeł go ma | `#` | `#*Factory` |
| flagi | cechy logiczne tak/nie | `.` | `.static` |
| atrybuty węzła | pary klucz–wartość (napis, liczba, data, lista) | `[...]` | `[visibility=public]` |
| rola | nazwa miejsca, które węzeł zajmuje u rodzica | `@` | `@cond` |
| zakres | plik, bajt początku (włącznie) i końca (wyłącznie), linia i kolumna początku i końca; linie i kolumny od 1, kolumna w bajtach | pseudoklasy `:line()`, `:lines()` | `:line(120)` |
| węzeł natywny | obiekt parsera, np. `PhpParser\Node` | niedostępny w selektorze | — |

Linia końca węzła to linia ostatniego bajtu zakresu. Jeżeli ostatnim bajtem zakresu jest znak końca linii, linią końca jest linia, którą ten znak kończy (węzeł `inline-html` z tekstem `<p>x</p>\n` w linii 44 kończy się w linii 44).

Uwaga terminologiczna. „Atrybut węzła” oznacza w tym dokumencie parę klucz–wartość z tabeli. Konstrukcja języka `#[Route('/')]` (PHP), `@Override` (Java), `@decorator` (Python, TypeScript) ma rodzaj `annotation`. Właściwość klasy ma rodzaj `property`.

### 2.3 Hierarchia rodzajów

Rodzaje tworzą hierarchię. Selektor z rodzajem nadrzędnym dopasowuje każdy rodzaj podrzędny.

| Rodzaj nadrzędny | Rodzaje podrzędne |
|---|---|
| `class-like` | `class`, `interface`, `trait`, `enum` |
| `function-like` | `function`, `method`, `closure` |
| `declaration` | `class-like`, `function-like`, `namespace`, `import`, `property`, `const`, `enum-case`, `param` |
| `statement` | `if`, `switch`, `loop`, `try`, `return`, `break`, `continue`, `block`, `expression-statement`, `function`, `class-like`, `namespace` |
| `loop` | `for`, `foreach`, `while`, `do` |
| `control` | `if`, `switch`, `match`, `loop`, `try` |
| `expression` | `call`, `assign`, `binary`, `unary`, `ternary`, `match`, `variable`, `member`, `index`, `literal`, `cast`, `closure`, `throw`, `yield` |
| `literal` | `string`, `int`, `float`, `bool`, `null`, `array` |
| `comment` | `doc` |

Rodzaj `throw` nie należy do `statement`: `throw` jest wyrażeniem (rodzaj podrzędny `expression`, tak jak `yield`), a instrukcją jest otaczający je węzeł `expression-statement`. Deklaracje na poziomie instrukcji to `function`, `class-like` i `namespace` oraz, w PHP, deklaracje `use` (`use-group`) i `const` poza klasą (`const-group` poza `class-like`); pozycje tych deklaracji (`import`, `const`) są dziećmi węzła grupy i same nie są instrukcjami. Składowe klasy (`method`, `property`, `const` klasy, `enum-case`, `property-group`, `const-group` w klasie, `trait-use`) nie są rodzajami podrzędnymi `statement`: selektor `class>statement` nie wybiera niczego. Rodzaj `doc` jest rodzajem podrzędnym `comment`; zapisy `doc` i `comment.doc` wybierają te same węzły. Rodzaj swoisty dla języka (rozdział 2.5) deklaruje swój rodzaj nadrzędny w schemacie wtyczki; w PHP rodzaje `global`, `static-var`, `echo`, `declare`, `inline-html`, `unset` i `use-group` są podrzędne `statement`.

### 2.4 Słownik wspólny rodzajów (wersja 0.1)

Słownik wspólny obejmuje pojęcia obecne w większości z ośmiu języków docelowych (PHP, JavaScript, TypeScript, Python, Rust, Dart, Java, C#). Wtyczka deklaruje, które rodzaje obsługuje.

| Grupa | Rodzaje |
|---|---|
| system plików | `dir`, `file` |
| moduły | `namespace`, `import` |
| typy | `class`, `interface`, `trait`, `enum`, `enum-case` |
| funkcje | `function`, `method`, `closure`, `param` |
| składowe i dane | `property`, `const`, `variable` |
| metadane | `annotation`, `comment`, `doc`, `type` |
| instrukcje | `block`, `if`, `elseif`, `else`, `switch`, `case`, `match`, `for`, `foreach`, `while`, `do`, `try`, `catch`, `finally`, `return`, `throw`, `break`, `continue`, `yield`, `expression-statement` |
| wyrażenia | `call`, `arg`, `assign`, `binary`, `unary`, `ternary`, `member`, `index`, `cast`, `string`, `int`, `float`, `bool`, `null`, `array`, `array-item` |
| tekst | `line` |

Rodzaj `call` obejmuje wywołanie funkcji, metody, metody statycznej i konstruktora (`new`). Flagi `.function`, `.method`, `.static`, `.new` je rozróżniają. Osobnego rodzaju `new` nie ma. Argument wywołania ma rodzaj `arg`; wyrażenie argumentu jest jego dzieckiem.

Rodzaj `closure` obejmuje funkcje anonimowe i strzałkowe. Flaga `.arrow` oznacza funkcję strzałkową.

Rodzaj `line` jest węzłem wirtualnym: jedna linia tekstu pliku bez znaku końca linii (`\n` albo `\r\n`). Węzły `line` są dziećmi węzła `file` w osobnej roli `lines` i nie mają dzieci. Węzły `line` ma każdy plik, także plik w języku bez wtyczki, niezależnie od tekstu selektora. Węzeł `line` dopasowuje wyłącznie krok rodzaju `line`: krok `*` i krok bez rodzaju go nie dopasowują. Węzły `line` nie liczą się w `:empty` i nie należą do list innych ról, więc nie zmieniają wyniku `:nth()`, `+` ani `~` dla pozostałych dzieci pliku. Implementacja może tworzyć je dopiero wtedy, gdy selektor zawiera rodzaj `line`; wynik jest taki sam. Rodzaj `statement` odpowiada „linii jako instrukcji”.

Położenie kroku `line` w selektorze. Krok rodzaju `line` jest dozwolony w dwóch miejscach:

1. jako pierwszy krok selektora złożonego, bez kombinatora początkowego albo z kombinatorem początkowym `/` lub `//` (`line:matches(r"TODO")`, `/line`);
2. po kroku, którego rodzaj jest zapisany dokładnie jako `file` albo skrótem ścieżki `"…"`, po kombinatorze `/` albo `//` (`file/line`, `"src/Foo.php"//line`).

Każde inne położenie jest błędem kompilacji `line-relation`: kombinator `>`, `+` albo `~` przed krokiem `line`, także jako kombinator początkowy selektora (`>line`); krok `line` po kroku innego rodzaju, po `*`, po kroku bez rodzaju (także `:is(file)/line`). Reguła obejmuje pierwszy krok selektora względnego w `:has()`; krokiem poprzedzającym jest wtedy krok, do którego należy `:has()`. Zapis `file:has(/line:matches(r"x"))` jest poprawny, zapisy `class:has(/line)` i `method:has(line)` są błędem. Krok `line` jako pierwszy krok argumentu `:is()`, `:not()` albo `:in()` jest dozwolony (`:not(line)`).

### 2.5 Rodzaje swoiste dla języka

Wtyczka może dodać rodzaje spoza słownika wspólnego. Selektor zapisuje je tak jak rodzaje wspólne, bez przedrostka języka:

```
declare        inline-html      use-group        trait-use
impl           macro            comprehension    record
```

Rodzaj bez przedrostka jest poprawny, jeżeli należy do słownika wspólnego albo do schematu którejkolwiek załadowanej wtyczki. Jeżeli dwie wtyczki deklarują rodzaj o tej samej nazwie (`record` w Javie i w C#), selektor wybiera węzły obu języków, tak jak rodzaj wspólny. Do jednego języka zawęża test `[lang=php]` albo pseudoklasa `:lang(php)`. Nazwa rodzaju swoistego nie może powtarzać nazwy ze słownika wspólnego.

Przedrostek języka ze znakiem `|` (składnia przestrzeni nazw z CSS) służy wyłącznie do rodzajów natywnych parsera. Zapis rodzaju swoistego z przedrostkiem (`php|declare`) jest błędem `unknown-kind`. Nazwą rodzaju natywnego PHP jest przedrostek `php|` i wynik metody `getType()` węzła nikic/php-parser: `php|Expr_FuncCall` wybiera węzły klasy `PhpParser\Node\Expr\FuncCall`, `php|Stmt_Return` węzły klasy `PhpParser\Node\Stmt\Return_` (podkreślenie kończące nazwę klasy nie należy do nazwy rodzaju). Nazwa z przedrostkiem `php|` spoza nazw `getType()` jest błędem `unknown-kind`. Selektor z rodzajem natywnym zależy od wersji parsera i nie przenosi się między implementacjami. Rodzaj dopasowanego węzła w wyniku jest zawsze rodzajem ze schematu (`call`, `return`), także gdy selektor użył rodzaju natywnego.

### 2.6 Flagi i atrybuty węzła — minimum wspólne

| Rodzaj | Flagi | Atrybuty węzła |
|---|---|---|
| każdy | — | `lines` (liczba linii), `line` (linia początku), `text` (tekst źródłowy), `lang`; węzeł z nazwą ma też `name` (nazwa krótka) |
| `dir` | `hidden` | `name`, `path`, `depth` |
| `file` | `hidden`, `executable`, `generated` | `name`, `ext`, `path`, `dir`, `depth`, `size`, `mtime`, `ctime`, `lang`, `lang-version` (wersja minimalna), `lang-version-max`, `lines`, `encoding` |
| `namespace` | — | `fqn` |
| `import` | — | `fqn`, `alias` |
| `class-like` | `abstract`, `final`, `sealed`, `readonly`, `static`, `partial`, `anonymous` | `fqn`, `namespace`, `extends`, `implements` (lista), `uses` (lista), `modifiers` (lista) |
| `function-like` | `static`, `abstract`, `final`, `async`, `generator`, `public`, `protected`, `private`, `arrow` | `fqn`, `visibility`, `returns`, `params` (liczba), `modifiers` (lista) |
| `param` | `variadic`, `by-ref`, `optional`, `promoted`, `nullable`; parametr promowany ma też `public`, `protected`, `private`, `readonly` | `type`, `default`, `index` |
| `property` | `static`, `readonly`, `public`, `protected`, `private`, `nullable` | `type`, `visibility`, `default`, `modifiers` (lista) |
| `const` | `final`, `public`, `protected`, `private` | `type`, `visibility`, `value`, `modifiers` (lista) |
| `enum` | — | atrybuty `class-like`, a także `type` (typ bazowy; brak dla wyliczenia bez typu bazowego) |
| `enum-case` | — | `value` (tylko w wyliczeniu z typem bazowym) |
| `yield` | `from` (`yield from`) | — |
| `variable` | `read`, `write` | — |
| `call` | `function`, `method`, `static`, `new`, `dynamic`, `nullsafe`, `callable-ref`, `ambiguous-namespace` | `args` (liczba), `fqn`, `class` (tylko `call.static` i `call.new`) |
| `arg` | `spread`, `named` | `name`, `index` |
| `case` | `default` | — |
| `string` | `interpolated` | `value` (brak dla napisu z interpolacją) |
| `binary`, `unary`, `assign` | — | `op` |
| `literal` | — | `value` |
| `comment` | `doc`, `block`, `line` | — |

Rodzaje nadrzędne `declaration`, `statement`, `loop`, `control` i `expression` nie mają własnego wiersza w tabeli. Zbiór atrybutów takiego rodzaju jest sumą atrybutów jego rodzajów podrzędnych (rozdział 2.3), liczoną rekurencyjnie. Kompilator przyjmuje więc `statement[returns]` i `expression[op]` bez błędu `unknown-attr`. Jeżeli dopasowywany węzeł nie ma atrybutu, test atrybutu nie jest spełniony. Rodzaje `class-like`, `function-like` i `literal` mają własne wiersze i tej reguły nie stosują.

Flaga odpowiada modyfikatorowi zapisanemu w źródle, z zamkniętą listą flag domyślnych, które opisują stan faktyczny bez zapisu. W PHP lista flag domyślnych to: `.public` metody bez modyfikatora widoczności, `.public` stałej klasy bez modyfikatora widoczności, `.public` właściwości zadeklarowanej słowem `var`. Poza tą listą węzeł bez modyfikatora w źródle nie ma flagi:

- interfejs, trait i enum nie mają flag `.abstract` ani `.final`;
- metoda interfejsu nie ma flagi `.abstract`;
- właściwość klasy `readonly` nie ma flagi `.readonly`, jeżeli sama nie ma tego modyfikatora.

Atrybut `extends` klasy zawiera jedną nazwę; atrybut `extends` interfejsu jest listą (`interface A extends B, C`). Test `[extends=X]` i pseudoklasa `:extends(X)` są dla listy spełnione, gdy pasuje dowolny element.

Atrybut `modifiers` zawiera listę modyfikatorów zapisanych w źródle. Selektor `method.public:not([modifiers~=public])` wybiera metody publiczne bez jawnego modyfikatora.

Flagi, które nie są modyfikatorami:

| Flaga | Rodzaj | Definicja |
|---|---|---|
| `optional` | `param` | parametr można pominąć w wywołaniu: ma wartość domyślną albo jest variadic |
| `nullable` | `param`, `property` | typ dopuszcza `null`: `?T`, unia ze składową `null`, `mixed`, samodzielny `null`, a także typ z wartością domyślną `null` (`int $m = null`); węzeł bez typu nie ma flagi |
| `generator` | `function-like` | ciało zawiera `yield` w relacji `/` (bez przekraczania węzła granicznego) |
| `write` | `variable` | zmienna jest celem przypisania (także złożonego i rozpakowania listy), zmienną klucza albo wartości `foreach`, zmienną `catch` albo operandem `++`/`--` |
| `read` | `variable` | każde inne użycie zmiennej; cel przypisania złożonego (`$x += 1`) i operand `++`/`--` mają obie flagi |

Atrybut `index` rodzajów `param` i `arg` to pozycja na liście liczona od 1, tak jak w `:nth()` i `:arg()`. Atrybut `depth` to liczba segmentów ścieżki względem korzenia obszaru roboczego: korzeń ma 0, katalog i plik leżące bezpośrednio w korzeniu mają 1. Atrybut `value` rodzaju `enum-case` to wartość przypadku wyliczenia z typem bazowym; przypadek wyliczenia bez typu bazowego nie ma tego atrybutu.

Atrybuty rodzaju `import`: `fqn` to pełna importowana nazwa (dla importu z deklaracji grupowej razem z przedrostkiem grupy), `alias` to nazwa po `as`. Flaga `hidden` pliku i katalogu oznacza nazwę zaczynającą się od kropki, niezależnie od systemu plików. Atrybut `name` pliku to ostatni segment ścieżki razem z rozszerzeniem; atrybut `dir` pliku to ścieżka katalogu pliku względem korzenia, bez końcowego `/` (pusty napis dla pliku w korzeniu). Atrybuty `ext` i `lines` pliku: `ext` to tekst po ostatniej kropce nazwy pliku, o ile kropka nie jest pierwszym znakiem nazwy; inaczej pusty napis (`.env` ma pusty `ext`). `lines` to liczba znaków końca linii, powiększona o 1, jeżeli po ostatnim znaku końca linii jest jeszcze treść; plik pusty ma 0.

Postać atrybutu `fqn`: nazwa pełna bez separatora na początku (`App\Models\User`); dla metod i wywołań statycznych `Klasa::metoda` z pełną nazwą klasy (`App\Models\User::find`). Wywołanie funkcji bez kwalifikacji wewnątrz przestrzeni nazw, bez pasującego `use function`, ma `fqn` równy nazwie globalnej i flagę `.ambiguous-namespace` (PHP rozstrzyga taką nazwę w czasie wykonania). Flaga `.callable-ref` oznacza składnię `f(...)`, która tworzy domknięcie i niczego nie wywołuje.

Wywołanie statyczne (`call.static`): nazwą krótką jest nazwa metody, `fqn` ma postać `Klasa::metoda` z klasą rozwiązaną do nazwy pełnej, a atrybut `class` zawiera rozwiązaną nazwę klasy. Dla `call.new` nazwą i atrybutem `class` jest nazwa klasy. Test atrybutu `class` porównuje wartość jak wzorzec nazwy (rozdział 3.4), bez rozróżniania wielkości liter ASCII. Nazwy `self`, `static` i `parent` nie są rozwiązywane i pozostają w tej postaci.

Plik, dla którego nie ma załadowanej wtyczki, nie ma atrybutu `lang`: test `file[lang]` nie jest dla niego spełniony.

Słownik wspólny (rozdziały 2.4–2.6) jest znany niezależnie od załadowanych wtyczek; poprawność rodzaju swoistego (`declare`) zależy od tego, czy wtyczka, która go deklaruje, jest załadowana. Flaga ze słownika wspólnego nieznana w danym języku (np. `.sealed` w PHP) nie dopasowuje żadnego węzła tego języka; w trybie ścisłym jest błędem `flag-not-in-language`. Rodzaj albo flaga spoza słownika wspólnego i spoza schematów załadowanych wtyczek jest błędem kompilacji (`unknown-kind`, `unknown-flag`); rodzaj natywny z przedrostkiem wtyczki, która nie jest załadowana (`rust|impl`), jest błędem `unknown-kind`.

### 2.7 Wersja języka

Każdy plik ma język (`lang`) i wersję języka (`lang-version`). Wersję ustala wtyczka z manifestu projektu albo z konfiguracji obszaru roboczego (dokument 03, rozdział 6.3). Wersja wpływa na trzy elementy:

1. **Parsowanie.** Wtyczka parsuje plik według jego wersji. Słowo `enum` jest zwykłym identyfikatorem w pliku PHP 8.0 i deklaracją w pliku PHP 8.1.
2. **Schemat.** Każdy rodzaj, flaga i atrybut węzła ma w schemacie wtyczki wersję, od której istnieje (np. `enum` od PHP 8.1, flaga `.readonly` klasy od PHP 8.2). Selektor z elementem niedostępnym w wersji pliku nie dopasowuje w tym pliku niczego; w trybie ścisłym jest błędem `kind-not-in-version`. Plik sparsowany powtórnie wersją maksymalną (dokument 03, rozdział 6.3) zachowuje `lang-version` z manifestu, więc rodzaj albo flaga spoza tej wersji też w nim nie dopasowuje. Wersja wyklucza elementy selektora, nie węzły: w takim pliku PHP 8.0 selektor `enum` nie dopasowuje niczego, a selektor `class-like` dopasowuje węzeł rodzaju `enum`. Regułę stosuje się do każdego kroku osobno: krok z rodzajem albo flagą spoza wersji pliku nie dopasowuje węzłów tego pliku. Wynik takiego kroku w argumencie `:not()` nie jest określony w wersji 0.1; zestaw zgodności go nie sprawdza. Tryb ścisły sprawdza pliki leżące w kontekście zapytania (pliki węzłów selekcji), a nie wszystkie pliki obszaru roboczego.
3. **Selektor.** Wersję testują `:lang(php>=8.1)` i `file[lang-version<8.0]`. Pseudoklasa `:lang()` przyjmuje sam identyfikator języka (`:lang(php)`) albo identyfikator, operator `=`, `!=`, `<`, `<=`, `>`, `>=` i wersję. Wersja jest ciągiem liczb rozdzielonych kropkami, nie liczbą dziesiętną. Porównanie przebiega składnik po składniku (`8.10 > 8.9`); brakujący składnik ma wartość 0 (`8` = `8.0` = `8.0.0`).

### 2.8 Role

Rola nazywa miejsce dziecka u rodzica. Minimum wspólne:

| Rodzic | Role |
|---|---|
| `function-like` | `params`, `returns`, `body` |
| `closure` | jak `function-like`, a także `uses` (zmienne `use` domknięcia) |
| `class-like` | `extends`, `implements`, `body` |
| `if` | `cond`, `then`, `elseifs`, `else` |
| `elseif` | `cond`, `then` |
| `while`, `do` | `cond`, `body` |
| `ternary` | `cond`, `then`, `else` |
| `for` | `init`, `cond`, `step`, `body` |
| `foreach` | `subject`, `key`, `value`, `body` |
| `switch`, `match` | `subject`, `arms` |
| `try` | `body`, `catches`, `finally` |
| `catch` | `type`, `var`, `body` |
| `call` | `callee`, `receiver`, `args` (węzły `arg`) |
| `arg` | `value` |
| `file` | `body` (węzły kodu najwyższego poziomu), `lines` (węzły `line`) |
| `namespace` | `body` |
| `array` | `items` (węzły `array-item`) |
| deklaracje | `doc` (komentarz dokumentujący), `annotations` |
| każdy węzeł z komentarzami | `comments` (węzły `comment` inne niż komentarz dokumentujący) |
| `assign`, `binary` | `left`, `right` |
| `param`, `property` | `type`, `default` |
| `return`, `throw`, `yield` | `value` |

Rola `body` zawiera listę instrukcji bezpośrednio, bez pośredniego węzła bloku. Zakres deklaracji nie obejmuje jej komentarza dokumentującego; komentarz jest dzieckiem deklaracji w roli `doc` z własnym zakresem.

Węzeł `comment`, który nie jest komentarzem dokumentującym deklaracji, jest dzieckiem najbliższego węzła obejmującego jego zakres, w roli `comments`. Komentarz nigdy nie należy do listy roli `body` ani do innej listy instrukcji: nie liczy się w `:nth()`, `:first`, `:last` i nie jest rodzeństwem instrukcji dla kombinatorów `+` i `~`. Lista roli `comments` ma własną numerację.

## 3. Składnia

### 3.1 Budowa selektora

Selektor to lista selektorów złożonych rozdzielonych przecinkami. Selektor złożony to ciąg kroków połączonych kombinatorami. Krok to opcjonalny rodzaj i dowolna liczba kwalifikatorów.

```
class.final#*Factory / method.static#create
└────────┬─────────┘ │ └────────┬──────────┘
        krok    kombinator     krok
```

Wynikiem selektora są węzły dopasowane przez **ostatni** krok.

Biały znak to U+0020, U+0009, U+000A albo U+000D. Selektor można łamać na linie. Biały znak może stać:

- na początku i na końcu tekstu selektora;
- wokół kombinatora i wokół przecinka listy selektorów;
- po `[` i przed `]` oraz wokół operatora atrybutu;
- po `(` i przed `)` oraz wokół przecinka między argumentami pseudoklasy.

W tych miejscach biały znak nie ma znaczenia. W każdym innym miejscu biały znak kończy krok: `class .final` to dwa kroki, `class` i `.final`. Dwa kroki bez kombinatora między nimi (`class method`, `class .final`) są błędem `missing-combinator`; komunikat błędu wskazuje kombinator `//`.

### 3.2 Krok

| Element | Zapis | Znaczenie |
|---|---|---|
| rodzaj | `class`, `declare`, `*` | węzeł tego rodzaju; `*` lub brak rodzaju = dowolny |
| nazwa | `#create`, `#*Factory`, `#"*.php"`, `#r"^get[A-Z]"` | nazwa pasuje do wzorca |
| flaga | `.static` | węzeł ma flagę |
| atrybut węzła | `[type=int]`, `[lines>50]`, `[returns]` | test wartości atrybutu węzła; sam klucz = atrybut istnieje |
| rola | `@cond` | węzeł zajmuje u rodzica miejsce o tej roli |
| pseudoklasa | `:has(...)`, `:not(...)`, `:line(120)` | test opisany w rozdziale 3.6 |

Nazwy rodzajów, flag, atrybutów, ról i pseudoklas rozróżniają wielkość liter: `Class`, `.Static`, `@Cond` i `:Has()` są nazwami nieznanymi.

Kwalifikatory jednego kroku łączy koniunkcja. Kolejność kwalifikatorów nie ma znaczenia: `method.static#create` i `method#create.static` znaczą to samo.

### 3.3 Wzorce nazw

Po znaku `#` stoi jeden z trzech wzorców:

1. **Glob bez cudzysłowu.** Dozwolone znaki: litery, cyfry, znaki Unicode kategorii Mn i Mc, `_`, `-`, `\`, `*`, `?`. Znak `\` jest zwykłym znakiem, więc `#App\Models\*` zapisuje się bez podwajania; zapis z podwojeniem (`#App\\Models\\*`) znaczy to samo (reguła `\\` poniżej).
2. **Glob w cudzysłowie** (`"..."` lub `'...'`). Dozwolony każdy znak poza cudzysłowem otwierającym. Obowiązkowy po znaku `#`, gdy wzorzec zawiera `.`, `/`, spację lub inny znak spoza punktu 1: `file#"*.blade.php"`. Wymóg dotyczy wzorca po `#`; argument pseudoklasy typu wzorzec podlega regułom z rozdziału 3.6. Poza zbiorem dozwolonych znaków glob w cudzysłowie i bez cudzysłowu znaczą to samo.
3. **Wyrażenie regularne** `r"..."` albo `r'...'` z opcjonalnymi flagami `i`, `s`, `u`, `x` po cudzysłowie zamykającym: `method#r"^(get|set)[A-Z]"`, `class#r"dto$"i`. Składnia wnętrza: PCRE. Powtórzona flaga (`r"x"ii`) jest dozwolona i nie zmienia znaczenia. Litera albo cyfra bezpośrednio po flagach jest błędem składni. Wyrażenie, którego nie da się skompilować, jest błędem `bad-regex`.

Znaki globa:

| Znak | Glob nazwy | Glob ścieżki (`:path()`, skrót `"…"`, nazwy `file` i `dir`) |
|---|---|---|
| `?` | jeden znak (punkt kodowy) inny niż znak separatora przestrzeni nazw | jeden znak (punkt kodowy) inny niż `/` |
| `*` | dowolny ciąg znaków bez separatora przestrzeni nazw | dowolny ciąg znaków bez `/` |
| `**` | dowolny ciąg znaków, także z separatorami | dowolny ciąg znaków, także z `/`; `**/` zastępuje zero albo więcej katalogów |

Nazwa pliku albo katalogu zaczynająca się od kropki nie jest traktowana szczególnie: `*` dopasowuje `.env`.

Napis w cudzysłowie i glob bez cudzysłowu mają jedną sekwencję ucieczki: `\\` oznacza jeden znak `\`, tak jak w napisie PHP w apostrofach. Pojedynczy znak `\` jest zwykłym znakiem, także przed cudzysłowem zamykającym: `"App\Domain\"` i `"App\\Domain\\"` są tym samym napisem i kończą się znakiem `\`. Reguła obejmuje też wartość atrybutu i argument pseudoklasy bez cudzysłowu. Wyrażenia regularnego `r"…"` reguła nie dotyczy. Zapis tekstowy selektora zostawia pojedynczy `\` bez zmiany, a ciąg dwóch i więcej znaków `\` podwaja. Napis ze znakiem `"` zapisuje się w apostrofach, napis ze znakiem `'` w cudzysłowie. Wyrażenie regularne zapisuje cudzysłów jako `\x22`.

Nazwa krótka i pełna. Glob bez separatora przestrzeni nazw porównuje się z nazwą krótką. Glob z separatorem porównuje się z nazwą pełną (`fqn`). Wyrażenie regularne porównuje się z nazwą pełną wtedy i tylko wtedy, gdy zawiera sekwencję `\\` (dosłowny separator PHP); inaczej z nazwą krótką. Separator definiuje wtyczka (`\` w PHP, `.` w Javie i C#, `::` w Rust). Wzorzec z separatorem porównuje się z całą nazwą pełną, nie z jej końcówką: `class#Domain\Order` nie dopasowuje klasy `App\Domain\Order`. Separator na początku wzorca jest pomijany: `class#\App\Models\User` znaczy to samo co `class#App\Models\User`.

Nazwy szczególne:

- `namespace`: nazwą węzła jest pełna nazwa z deklaracji (`App\Models`); nazwą krótką dla wzorca bez separatora jest ostatni segment (`namespace#Models`).
- `import`: nazwą krótką jest alias, a przy jego braku ostatni segment importowanej nazwy; nazwą pełną jest atrybut `fqn`.
- `variable`, `param`, `property`: nazwa nie zawiera znaku `$`.

Wielkość liter rozstrzyga wtyczka dla każdego rodzaju; reguła dotyczy globów i wyrażeń regularnych jednakowo. Flaga `i` wyrażenia regularnego wyłącza rozróżnianie wielkości liter także dla rodzajów, które ją rozróżniają. W PHP:

| Porównanie | Rodzaje |
|---|---|
| bez rozróżniania wielkości liter ASCII (tylko `A`–`Z` i `a`–`z`; litery spoza ASCII porównuje się dokładnie) | `class-like` i rodzaje podrzędne, `function`, `method`, `namespace`, `import`, `annotation`, `call` (z każdą flagą) |
| z rozróżnianiem wielkości liter | `variable`, `param`, `property`, `const`, `enum-case`, `member`, `file`, `dir` |

### 3.4 Testy atrybutów węzła

| Operator | Znaczenie | Przykład |
|---|---|---|
| (brak) | atrybut istnieje i nie jest pusty | `function[returns]` |
| `=` | równość; wartość `r"…"` = dopasowanie wyrażenia regularnego | `[visibility=private]`, `[fqn=r"\\Dto\\"]` |
| `!=` | nierówność; `[a!=b]` znaczy to samo co `:not([a=b])` | `[ext!=php]` |
| `^=` | zaczyna się od | `[fqn^="App\Domain\"]` |
| `$=` | kończy się na | `[name$=Test]` |
| `*=` | zawiera podciąg | `[text*="TODO"]` |
| `~=` | lista zawiera element | `[implements~=Countable]`, `[type~=null]` |
| `<`, `<=`, `>`, `>=` | porównanie liczb, dat i rozmiarów | `[lines>50]`, `[mtime>=2026-01-01]`, `[size<10k]` |

Wartość jest napisem w cudzysłowie, wyrażeniem regularnym `r"…"` albo ciągiem bez cudzysłowu, który kończy się na znaku `]` lub białym znaku. Typ atrybutu ze schematu rozstrzyga, jak czytać ciąg bez cudzysłowu:

| Typ atrybutu | Zapis | Przykład |
|---|---|---|
| napis | dosłownie | `[visibility=private]` |
| liczba | całkowita lub dziesiętna z kropką; zapis z przecinkiem (`5,5`) jest błędem | `[lines>50]` |
| rozmiar | liczba z opcjonalnym przyrostkiem `k`, `m`, `g`, bez rozróżniania wielkości liter (mnożnik 1024) | `[size<10k]` |
| data | ISO 8601: `2026-11-20`, `2026-11-20T14:00:00`, opcjonalnie ze strefą (`Z`, `+01:00`); bez strefy obowiązuje strefa obszaru roboczego; data, która nie istnieje (`2026-02-30`), godzina `24:00` i data lokalna pominięta przy zmianie czasu w strefie obszaru roboczego są błędem; data lokalna, która przy zmianie czasu występuje dwukrotnie, oznacza chwilę wcześniejszą; kompilator sprawdza datę nieistniejącą i godzinę `24:00`, a datę lokalną pominiętą przy zmianie czasu sprawdza dopiero wykonanie zapytania, bo strefę zna obszar roboczy, nie selektor | `[mtime>=2026-11-01]` |
| data względna | `-7d`, `-12h`, `-30m` (dni po 24 godziny, godziny, minuty wstecz od chwili uruchomienia zapytania); dozwolona tam, gdzie data; zapis bez znaku `-` (`7d`, `+7d`) jest błędem | `[mtime>-7d]` |
| wersja | liczby rozdzielone kropkami | `[lang-version<8.0]` |

Ciąg, którego nie da się odczytać w typie atrybutu, jest błędem kompilacji `bad-value`. Wartość bez cudzysłowu nie może być pusta; pusty napis zapisuje się `""`. Wartość w cudzysłowie jest sprawdzana w typie atrybutu tak samo jak wartość bez cudzysłowu, dla każdego typu (liczba, rozmiar, data, wersja): `[lines>"50"]` jest poprawne, `[lines>"abc"]` jest błędem `bad-value`.

Lekser wybiera operator przez najdłuższe dopasowanie od lewej: w `[op===]` operatorem jest `=`, a wartością `==`.

Atrybut nieobecny w węźle: test z operatorem `!=` jest spełniony, test z każdym innym operatorem i test samego klucza nie jest spełniony.

Wielkość liter. Testy atrybutów `name`, `fqn`, `class`, `extends`, `implements` i `uses` stosują regułę wielkości liter rodzaju węzła (rozdział 3.3). Pozostałe atrybuty typu napis porównuje się z rozróżnianiem wielkości liter.

Atrybuty `extends`, `implements`, `uses` i `class` zawierają nazwy rozwiązane do postaci pełnej. Wartość testu porównuje się z nimi jak wzorzec nazwy: wartość bez separatora przestrzeni nazw z nazwą krótką, wartość z separatorem z nazwą pełną. Testy `class[extends=Model]` i `class[extends="App\Models\Model"]` są oba spełnione dla klasy, która rozszerza `App\Models\Model`.

Atrybut `type` typu złożonego (`int|string|null`, `?int`) jest listą składowych. Test `[type=int]` wymaga typu dokładnie `int`. Test `[type~=int]` jest spełniony także dla `int|null` i `?int`.

### 3.5 Kombinatory

| Kombinator | Nazwa | `A k B` wybiera węzły B, które… |
|---|---|---|
| `//` | wewnątrz | są potomkami A na dowolnej głębokości |
| `/` | bezpośrednio w | są potomkami A i między A i B nie leży węzeł graniczny |
| `>` | dziecko | są bezpośrednimi dziećmi A w drzewie składniowym |
| `+` | następny | mają tego samego rodzica i tę samą rolę co A i stoją bezpośrednio po A |
| `~` | kolejne | mają tego samego rodzica i tę samą rolę co A i stoją po A |

**Węzeł graniczny** to węzeł rodzaju `dir`, `class-like` albo `function-like`. Przestrzeń nazw, blok, instrukcja sterująca i wyrażenie nie są graniczne.

Skutki definicji kombinatora `/`:

| Selektor | Wybiera | Nie wybiera |
|---|---|---|
| `dir#src/file` | pliki leżące bezpośrednio w `src` | pliki w podkatalogach `src` |
| `file/class` | klasy najwyższego poziomu, także wewnątrz `namespace` | klasy anonimowe wewnątrz metod |
| `file/function` | funkcje najwyższego poziomu | metody, funkcje zagnieżdżone |
| `class/method` | metody tej klasy | metody klas anonimowych zagnieżdżonych w jej metodach |
| `method/return` | instrukcje `return` tej metody, także w `if` i pętlach | instrukcje `return` w domknięciach wewnątrz metody |
| `method/call` | wywołania w metodzie: w ciele, w wartościach domyślnych parametrów, w argumentach atrybutów | wywołania w domknięciach i klasach anonimowych wewnątrz metody |

Selektor `method//call` wybiera także wywołania w domknięciach.

Przypadki brzegowe wynikające z definicji: funkcja zadeklarowana wewnątrz `if` na poziomie pliku pasuje do `file/function`, bo `if` nie jest graniczny; klasa anonimowa na poziomie pliku pasuje do `file/class.anonymous`; funkcja strzałkowa jest graniczna jak każde domknięcie; parametr promowany konstruktora jest węzłem `param.promoted`, nie `property`.

**Pierwszy krok.** Selektor złożony bez kombinatora na początku przeszukuje cały kontekst na dowolnej głębokości (`class.final` = wszystkie klasy finalne w kontekście). Kombinator na początku odnosi pierwszy krok do węzła kontekstu: `/file` = pliki bezpośrednio w katalogu kontekstu, `>block` = dzieci węzła kontekstu.

### 3.6 Pseudoklasy

Logiczne i strukturalne:

| Pseudoklasa | Znaczenie |
|---|---|
| `:is(s1, s2, …)` | węzeł pasuje do co najmniej jednego selektora z listy |
| `:not(s1, s2, …)` | węzeł nie pasuje do żadnego selektora z listy |
| `:has(r1, r2, …)` | istnieje węzeł pasujący do selektora względnego, liczonego od tego węzła; selektor względny zaczyna się kombinatorem `/`, `>`, `+`, `~` albo `//`, a bez kombinatora na początku oznacza `//`; `:has(+ x)` i `:has(~ x)` sprawdzają późniejsze rodzeństwo węzła na liście jego roli |
| (kontekst `:is`, `:not`, `:in`) | testowany węzeł musi pasować do ostatniego kroku argumentu; wcześniejsze kroki argumentu dopasowują się do dowolnych przodków i rodzeństwa testowanego węzła, bez związku z kontekstem zapytania; kombinator na początku argumentu `:is()`, `:not()`, `:in()` jest błędem składni |
| `:in(s)` | węzeł ma przodka pasującego do `s` |
| `:nth(n)` | węzeł jest n-ty (od 1) na liście dzieci swojego rodzica w tej samej roli, niezależnie od pozostałych kwalifikatorów kroku; `:nth(-1)` = ostatni; argument to opcjonalny znak `-` i cyfry; wartość zero (`0`, `00`, `-0`) jest błędem `nth-zero`, znak `+` jest błędem `bad-argument` |
| `:first`, `:last` | skrót `:nth(1)`, `:nth(-1)` |
| `:empty` | węzeł nie ma dzieci; dzieci w rolach `comments` i `lines` nie liczą się, więc węzeł, którego jedynymi dziećmi są komentarze, i plik bez węzłów kodu są `:empty` |
| `:as(nazwa)` | zapisuje dopasowany węzeł w wyniku pod podaną nazwą (przechwycenie); wewnątrz `:has()`, `:not()`, `:is()`, `:in()`, `:arg()` jest błędem kompilacji `as-nested`; nazwy `self` i `name` są zastrzeżone (błąd `bad-argument`) |

Tekst i położenie:

| Pseudoklasa | Znaczenie |
|---|---|
| `:contains("tekst")` | tekst źródłowy węzła zawiera podany napis, z rozróżnianiem wielkości liter; napis bez cudzysłowu jest czytany dosłownie: `:contains(TODO)` = `:contains("TODO")` |
| `:matches(r"re")` | tekst źródłowy węzła pasuje do wyrażenia regularnego; argument musi być wyrażeniem regularnym `r"…"` |
| `:line(n)` | zakres węzła obejmuje linię `n`; `n` jest liczbą całkowitą dodatnią |
| `:lines(a..b)` | zakres węzła leży w całości w liniach `a`–`b`; `:lines(a..)` = od linii `a` do końca pliku, `:lines(..b)` = od początku pliku do linii `b`, `:lines(n)` = `:lines(n..n)`; `a > b` jest błędem `bad-argument` |
| `:lang(id)` | węzeł należy do pliku w języku `id`; z testem wersji: `:lang(php>=8.1)`, `:lang(php<8.0)`; operatory `=`, `!=`, `<`, `<=`, `>`, `>=`; identyfikator języka ma postać `[a-z][a-z0-9-]*` |
| `:path("glob")` | ścieżka pliku lub katalogu względem korzenia obszaru roboczego pasuje do globa |

Kod:

| Pseudoklasa | Znaczenie | Równoważnik |
|---|---|---|
| `:extends(wzorzec)` | klasa rozszerza typ; interfejs rozszerza co najmniej jeden pasujący typ | `[extends=…]` |
| `:implements(wzorzec)` | klasa implementuje interfejs | `[implements~=…]` |
| `:uses(wzorzec)` | klasa używa cechy (trait, mixin) | `[uses~=…]` |
| `:calls(wzorzec)` | węzeł ma wywołanie o tej nazwie w relacji `/` | `:has(/call#…)` |
| `:arg(n, s)` | wyrażenie n-tego argumentu wywołania (od 1; `n` ujemne liczy od końca) pasuje do `s`; `n` równe zero jest błędem `nth-zero`; `s` nie zaczyna się kombinatorem | `:has(>arg:nth(n)>:is(s))` |

Równoważniki `[extends=…]`, `[implements~=…]` i `[uses~=…]` obowiązują dla każdego wzorca, bo test atrybutu porównuje wartość jak wzorzec nazwy (rozdział 3.4).

Każda pseudoklasa deklaruje typy argumentów. Parser czyta argumenty według gramatyki z rozdziału 4; liczbę i typ argumentów sprawdza walidacja (błąd `bad-argument`). Typy argumentów:

| Typ argumentu | Przyjmuje | Pseudoklasy |
|---|---|---|
| lista selektorów | listę selektorów | `:is`, `:not`, `:has`, `:in`, drugi argument `:arg` |
| napis | napis w cudzysłowie albo ciąg bez cudzysłowu czytany dosłownie | `:contains`, `:as` |
| wyrażenie regularne | wyłącznie `r"…"` | `:matches` |
| wzorzec | glob bez cudzysłowu (cały `raw-arg`, więc także ze znakami `/` i `.`: `:path(vendor/**)`), glob w cudzysłowie albo `r"…"` | `:extends`, `:implements`, `:uses`, `:calls`, `:path` |
| wartość typowana | ciąg bez cudzysłowu czytany według deklaracji (liczba, zakres `a..b`, test języka) | `:nth`, `:line`, `:lines`, `:lang`, pierwszy argument `:arg` |

Argument będący listą selektorów może stać tylko na ostatniej pozycji i obejmuje wszystko do nawiasu zamykającego: w `:arg(1, string, int)` pierwszy argument to `1`, drugi to lista `string, int`. Pseudoklasa bez nawiasów, która wymaga argumentów (`:nth`), pseudoklasa z nawiasami, która ich nie przyjmuje (`:first(1)`), i pseudoklasa z niepełną listą argumentów (`:arg(3)`) są błędem `bad-argument`. Pusty nawias (`:nth()`) jest błędem `syntax`, bo argument nie może być pusty. Nieznana pseudoklasa jest błędem kompilacji `unknown-pseudo`. Między nazwą pseudoklasy a `(` nie może stać biały znak.

Wtyczka i użytkownik rejestrują własne pseudoklasy (dokument 03, rozdział 6.4). Pseudoklasa użytkownika deklaruje typy argumentów spośród: wartość typowana (`raw`), napis (`string`), wyrażenie regularne (`regex`), wzorzec (`pattern`). Może mieć argumenty opcjonalne; opcjonalne są ostatnie argumenty listy. Alias selektora jest pseudoklasą bez argumentów; drzewo selektora przechowuje go pod jego nazwą, bez rozwinięcia. Treść aliasu kompiluje się w chwili rejestracji według reguł argumentu `:is()`: jest listą selektorów bez kombinatora początkowego i bez `:as()`. Błąd w treści aliasu kompilator zgłasza przy rejestracji aliasu, nie przy kompilacji selektora, który go używa.

### 3.7 Skróty

Skrót jest inną formą zapisu kroku. Parser zamienia skrót na formę podstawową.

| Skrót | Forma podstawowa | Uwaga |
|---|---|---|
| `iconv()` | `call.function#iconv` | glob bez cudzysłowu albo w cudzysłowie: `str_*()`, `"mb_*"()`; wyrażenie regularne wymaga formy podstawowej; między nazwą a `(` nie może stać biały znak |
| `$name` | `variable#name` | glob z liter, cyfr, `_`, `*`, `?`: `$this`, `$*Id`; pierwszy inny znak kończy skrót, więc `$this->save()` jest błędem składni na znaku `-` |
| `"src/**/*.php"` (napis jako pierwszy element kroku) | `file:path("src/**/*.php")` | glob ścieżki względem korzenia |

### 3.8 Łączenie i grupowanie

Przecinek łączy selektory w sumę: `interface, trait`. Wynik sumy nie zawiera duplikatów i zachowuje kolejność dokumentu.

Kolejność dokumentu:

1. Katalogi i pliki: porównanie ścieżek względnych segment po segmencie (podział na `/`); segmenty porównuje się bajt po bajcie w UTF-8, bez ustawień regionalnych. Katalog poprzedza swoją zawartość. Przykład: `a`, `a/b.php`, `a-b.php`, `a.php`. Ta kolejność jest równa przejściu drzewa w głąb z rodzeństwem posortowanym bajtowo.
2. Węzły jednego pliku: według bajtu początku. Węzeł `file` poprzedza swoje węzły.
3. Węzły o równym bajcie początku: przodek poprzedza potomka.

Komentarz dokumentujący jest dzieckiem deklaracji w roli `doc`, ale zaczyna się przed nią, więc w kolejności dokumentu stoi przed deklaracją.

Pseudoklasa `:is()` grupuje wewnątrz selektora: `:is(class, trait)/method.static`.

### 3.9 Wybór kroku innego niż ostatni

Trzy sposoby zwrócenia węzła, który nie jest ostatnim krokiem:

1. `:has()` — `class:has(/method.static)` zwraca klasy.
2. `:in()` — `call#iconv:in(method.static)` zwraca wywołania i sprawdza przodka.
3. `:as()` — `class:as(c)/method.static:as(m)//iconv()` zwraca wywołania; każde dopasowanie niesie przechwycenia `c` i `m`.

## 4. Gramatyka (EBNF)

```ebnf
selector-list = complex , { "," , complex } ;
complex       = [ combinator ] , step , { combinator , step } ;
combinator    = "//" | "/" | ">" | "+" | "~" ;

step          = head , { qualifier }
              | qualifier , { qualifier } ;
head          = kind | "*" | call-sugar | var-sugar | path-sugar ;
kind          = [ ident , "|" ] , ident ;
call-sugar    = ( bare | string ) , "()" ;
var-sugar     = "$" , var-char , { var-char } ;
var-char      = letter | digit | "*" | "?" ;
path-sugar    = string ;

qualifier     = "#" , name-pattern
              | "." , ident
              | "@" , ident
              | "[" , ident , [ operator , value ] , "]"
              | ":" , ident , [ "(" , arguments , ")" ] ;

operator      = "=" | "!=" | "^=" | "$=" | "*=" | "~="
              | "<" | "<=" | ">" | ">=" ;
name-pattern  = string | regex | bare ;
value         = string | regex | raw-value ;
arguments     = argument , { "," , argument } ;
argument      = selector-list | string | regex | raw-arg ;

ident         = letter , { letter | digit | mark | "-" } ;
letter        = "A".."Z" | "a".."z" | "_" | znak Unicode kategorii L ;
digit         = "0".."9" ;
mark          = znak Unicode kategorii Mn albo Mc ;
bare          = bare-char , { bare-char } ;
bare-char     = letter | digit | mark | "-" | "\" | "*" | "?" ;
string        = '"' , { znak - '"' } , '"'
              | "'" , { znak - "'" } , "'" ;
regex         = "r" , string , { "i" | "s" | "u" | "x" } ;
raw-value     = value-char , { value-char } ;
value-char    = znak - ( "]" | biały znak | '"' | "'" ) ;
raw-arg       = arg-char , { arg-char } ;
arg-char      = znak - ( ")" | "," | biały znak | '"' | "'" ) ;
biały znak    = U+0020 | U+0009 | U+000A | U+000D ;
```

Reguły leksykalne:

1. Lekser ma trzy tryby. Tryb selektora obowiązuje domyślnie. Tryb wartości zaczyna się po operatorze wewnątrz `[...]` i kończy na `]`. Tryb argumentu obowiązuje wewnątrz nawiasów pseudoklasy dla każdego argumentu, którego typ w deklaracji nie jest listą selektorów (`:line(120)`, `:lines(10..20)`, `:lang(php>=8.1)`, `:nth(-1)`). Tryb ustala się osobno dla każdego argumentu: w `:arg(1, call/arg)` pierwszy argument jest czytany w trybie argumentu, drugi w trybie selektora. Argument nieznanej pseudoklasy jest czytany w trybie argumentu.
2. Znaki `/`, `//`, `>`, `+`, `~` są kombinatorami wyłącznie w trybie selektora. W trybie wartości i argumentu są częścią `raw-value` albo `raw-arg`.
3. Ciąg `raw-value` i `raw-arg` interpretuje walidator według typu z deklaracji atrybutu albo pseudoklasy (liczba, rozmiar, data, wersja, zakres `a..b`, test języka `php>=8.1`). Lekser nie rozróżnia liczb, dat i słów.
4. Litera `r` bezpośrednio przed cudzysłowem rozpoczyna wyrażenie regularne. Flagi to litery `i`, `s`, `u`, `x` bezpośrednio po cudzysłowie zamykającym, w dowolnej kolejności i z powtórzeniami. Litera albo cyfra bezpośrednio po flagach jest błędem składni na tym znaku; każdy inny znak kończy token.
5. Ciąg `bare` albo `string` bezpośrednio przed `()` jest skrótem wywołania. Ciąg `ident` bez `()` jest rodzajem. Lekser czyta ciąg `bare` w całości, zanim rozstrzygnie jego rolę: ciąg `bare`, który nie stoi przed `()` i nie jest `ident` (`123`), jest błędem `syntax` na swoim pierwszym znaku. Token `r"…"` na początku kroku jest błędem `syntax` na znaku `r`. Znak `(` po nazwie skrótu, po którym nie stoi bezpośrednio `)`, jest błędem `syntax` na znaku `(`.
6. W trybie selektora lekser wybiera najdłuższe dopasowanie: `//` przed `/`.
7. Kwalifikator `@nazwa` zawsze oznacza rolę.
8. Biały znak jest dozwolony w miejscach wymienionych w rozdziale 3.1. W innym miejscu kończy krok: jeżeli po białym znaku stoi początek kroku (rodzaj, `*`, skrót albo kwalifikator), jest to krok bez kombinatora (błąd `missing-combinator`). Znak stojący bezpośrednio po kroku, bez białego znaku, który nie kontynuuje kroku i nie jest kombinatorem, przecinkiem ani nawiasem zamykającym, jest błędem `syntax`.
9. Operator atrybutu wybiera się przez najdłuższe dopasowanie od lewej; po operatorze stoi wartość (rozdział 3.4). Wartość bez cudzysłowu kończy się na białym znaku albo `]`, więc `[text*=a b]` jest błędem `syntax` na znaku `b`.
10. Kategorie znaków Unicode (L, Mn, Mc) pochodzą z wersji Unicode środowiska implementacji. Tekst selektora nie jest normalizowany (NFC, NFD).

## 5. Semantyka formalna

Niech selektor złożony ma postać `c0 S1 c1 S2 … c(n-1) Sn`. `Si` to kroki, `ci` to kombinatory, `c0` to kombinator początkowy (domyślnie `//`). Niech `K` oznacza węzeł kontekstu.

Węzeł `v` **pasuje do prefiksu długości i** wtedy i tylko wtedy, gdy zachodzą oba warunki:

1. `v` spełnia wszystkie kwalifikatory kroku `Si`;
2. dla `i = 1`: relacja `c0` zachodzi między `K` i `v`; dla `i > 1`: istnieje węzeł `u`, który pasuje do prefiksu długości `i-1`, i relacja `c(i-1)` zachodzi między `u` i `v`.

Wynik selektora złożonego to zbiór węzłów pasujących do prefiksu długości `n`. Wynik listy selektorów to suma wyników, bez duplikatów, w kolejności dokumentu.

Relacje:

- `u // v`: `u` jest właściwym przodkiem `v`.
- `u / v`: `u` jest właściwym przodkiem `v` i żaden węzeł leżący ściśle między `u` i `v` nie jest graniczny.
- `u > v`: `u` jest rodzicem `v`.
- `u + v`: `u` i `v` mają tego samego rodzica i tę samą rolę, a `v` następuje bezpośrednio po `u` na liście tej roli.
- `u ~ v`: `u` i `v` mają tego samego rodzica i tę samą rolę, a `v` następuje po `u`.

Przechwycenia. Jeżeli do prefiksu pasuje więcej niż jeden łańcuch węzłów `u1 … un = v`, dopasowanie niesie łańcuch wybrany od końca: `u(i)` jest najbliższym `u(i+1)` węzłem, który pasuje do prefiksu długości `i` i jest w relacji `c(i)` z `u(i+1)`.

## 6. Przykłady

Wszystkie przykłady zakładają wtyczkę PHP, chyba że przykład wskazuje inny język.

### 6.1 Przykłady wyjściowe w nowej składni

| Zamiar | Selektor wyjściowy | Selektor w składni 0.1 |
|---|---|---|
| statyczne metody `create` klas `sealed` o nazwie `*Factory` w plikach `*.php` | `/file#(*.php)/class.is:sealed#*Factory/method#create.is:static` | `file[ext=php]/class.sealed#*Factory/method.static#create` |
| argumenty typu `int` funkcji `sum` | `/function(sum).argument#*:int` | `function#sum/param[type=int]` |
| wywołania `iconv` w metodach statycznych | `method(is:static)/iconv()` | `method.static//iconv()` |

Różnice wobec zapisu wyjściowego:

| Zapis wyjściowy | Zapis 0.1 | Powód |
|---|---|---|
| `.is:sealed`, `(is:static)` — dwa zapisy flagi | `.sealed`, `.static` | jeden zapis flagi; zgodność z `.klasa` w CSS |
| `function(sum)`, `method#create` — dwa zapisy nazwy | `#sum`, `#create` | jeden zapis nazwy; nawiasy zostają dla skrótu wywołania `iconv()` |
| `#(*.php)` | `#"*.php"` albo `[ext=php]` | cudzysłów jest jedynym sposobem zapisu znaków specjalnych |
| `.argument` — kropka jako przejście do dziecka | `/param` | kropka oznacza wyłącznie flagę |
| `#*:int` — typ po dwukropku | `[type=int]` | dwukropek oznacza wyłącznie pseudoklasę |
| `/` na początku = „od korzenia, dowolnie głęboko” | brak kombinatora na początku | `/` ma jedno znaczenie w każdym miejscu selektora |
| `method/iconv()` = wszystkie wywołania w metodzie | `method//iconv()` | `/` nie przekracza granicy domknięcia; `//` przekracza |

### 6.2 System plików i język

```
file[ext=php]                                  pliki z rozszerzeniem php
"src/**/*.php"                                 pliki PHP pod src, dowolnie głęboko
dir#tests//file#"*Test.php"                    pliki *Test.php pod katalogiem tests
file[mtime>=2026-11-01][size>100k]             pliki zmienione od 1 listopada 2026, większe niż 100 KiB
file[mtime>-7d]:lang(php)                      pliki PHP zmienione w ostatnich 7 dniach
:lang(php<8.1)//class#*Enum                    klasy *Enum w plikach PHP starszych niż 8.1
file[lines>1000]                               pliki dłuższe niż 1000 linii
file:not(:path("vendor/**"))/class             klasy poza katalogiem vendor
:lang(python)//function.async                  funkcje async w plikach Pythona
```

### 6.3 Przestrzenie nazw, klasy, interfejsy, enumy

```
namespace#App\Models/class                     klasy w przestrzeni nazw App\Models
class#App\Models\*                             to samo przez nazwę pełną
class.abstract, class.final                    klasy abstrakcyjne i klasy finalne
class:not(.final):not(.abstract)               klasy bez final i bez abstract
class-like#*Interface                          klasy, interfejsy, traity, enumy o nazwie *Interface
class:extends(Model):implements(JsonSerializable)
interface:not(:has(/method))                   interfejsy bez metod
enum/enum-case:matches(r"^case [a-z]")         przypadki enum zaczynające się małą literą
class:has(/annotation#Entity)                  klasy z atrybutem #[Entity]
class.anonymous:in(method)                     klasy anonimowe wewnątrz metod
class[lines>500]                               klasy dłuższe niż 500 linii
```

### 6.4 Funkcje, metody, parametry

```
method.public.static                           publiczne metody statyczne
method.public:not([modifiers~=public])         metody publiczne bez jawnego modyfikatora
method#r"^(get|set)[A-Z]"                      metody o nazwie zaczynającej się od get albo set i litery, bez rozróżniania wielkości liter
method[params>=5]                              metody z co najmniej 5 parametrami
function:not([returns])                        funkcje bez zadeklarowanego typu zwracanego
method#__construct/param.promoted              parametry promowane konstruktora
function#sum/param[type=int]                   parametry int funkcji sum
method/param:nth(1)[type~=null]                pierwszy parametr, jeżeli jego zapisany typ ma składową null
method/param:not([type])                       parametry bez typu
method[returns=void]:has(/return:has(>@value)) metody void, które zwracają wartość
closure.static:not(.arrow)                     statyczne funkcje anonimowe
class#*Controller/method.public:not(:has(/annotation#Route))
```

### 6.5 Linie i instrukcje

```
"src/Foo.php"//statement:line(120)             instrukcje obejmujące linię 120 pliku src/Foo.php (także zewnętrzne if, pętle)
"src/Foo.php"//*:lines(10..20)                 węzły leżące w całości w liniach 10–20
"src/Foo.php"/line:matches(r"\s+$")            linie z białymi znakami na końcu
line:matches(r"TODO|FIXME")                    linie tekstu z TODO lub FIXME
method>@body:first                             pierwsza instrukcja każdej metody
return + statement                             instrukcja bezpośrednio po return (kod martwy)
statement[lines>30]                            instrukcje dłuższe niż 30 linii
```

### 6.6 Struktury sterujące

```
if:not(:has(>@else))                           if bez gałęzi else
if>assign@cond                                 if, którego warunkiem jest przypisanie
if>@cond//assign                               przypisanie zagnieżdżone w warunku if
foreach//foreach//foreach                      trzy poziomy zagnieżdżenia pętli
loop//call#r"^(mysql|mysqli)_query$"           zapytania do bazy w pętli
switch:not(:has(>case.default))                switch bez default
catch:not(:has(>@body))                        catch z pustym ciałem
catch:has(>@type#Exception)                    catch łapiący \Exception
method:has(/try):not(:has(/throw))             metody z try bez throw
```

### 6.7 Wywołania, zmienne, wyrażenia

```
iconv()                                        wywołania funkcji iconv
method.static//iconv()                         wywołania iconv w metodach statycznych
function#legacy_*//call.function               wywołania funkcji w funkcjach legacy_*
call.method#save:has(>$this@receiver)          wywołania $this->save()
call.static[class=DB\*]                        wywołania statyczne na klasach DB\*
call.new#DateTime                              new DateTime(...)
call.dynamic                                   wywołania przez zmienną lub wyrażenie
iconv():arg(3, variable)                       iconv, których trzeci argument jest zmienną
iconv()[args=3]:not(:in(try))                  iconv z trzema argumentami poza blokiem try
call.function.ambiguous-namespace#iconv        iconv bez kwalifikacji wewnątrz przestrzeni nazw
method.static//$this                           użycie $this w metodzie statycznej
function/$*.write:not(.read)                   zmienne przypisywane w funkcji
assign:has(>json_decode()@right)               przypisania, których prawą stroną jest wywołanie json_decode
binary[op="=="]                                porównania luźne
string[value*="SELECT "]                       literały napisowe bez interpolacji zawierające SELECT
string.interpolated:contains("SELECT ")        napisy z interpolacją zawierające SELECT
```

### 6.8 Przechwycenia

```
class:as(c)/method.static:as(m)//iconv()
```

Każde dopasowanie zwraca wywołanie `iconv` oraz węzły `c` (klasa) i `m` (metoda). Interfejs udostępnia je przez `Hit::capture('c')`.

## 7. Warianty składni

Trzy warianty zapisują te same trzy zapytania z rozdziału 6.1.

### Wariant A — ścisły CSS

```
file[ext=php] class.sealed#*Factory > method.static#create
function#sum > param[type=int]
method.static iconv()
```

Spacja oznacza potomka, `>` oznacza dziecko. Zalety: składnia znana z CSS i jQuery, istniejący precedens (esquery, opis w `01-teoria-i-stan-obecny.md`). Wady: spacja ma znaczenie, więc selektora nie można swobodnie formatować; brak kombinatora „bezpośrednio w”, więc `class > method` wymaga, żeby metoda była dzieckiem klasy w drzewie składniowym, co zależy od parsera.

### Wariant B — ścisły XPath

```
//file[@ext='php']//class[@sealed and ends-with(@name,'Factory')]//method[@static and @name='create']
//function[@name='sum']/params/param[@type='int']
//method[@static]//call[@name='iconv']
```

Zalety: pełny zestaw osi (`ancestor::`, `following-sibling::`), gotowe silniki (w PHP `DOMXPath` po zamianie drzewa na dokument XML). Wady: zapis dłuższy; flagi i nazwy są zwykłymi atrybutami; XPath 1.0 nie ma globów ani wyrażeń regularnych; zamiana drzewa na XML kopiuje każdy węzeł.

### Wariant C — hybryda (opisana w tym dokumencie, rekomendowana)

```
file[ext=php]/class.sealed#*Factory/method.static#create
function#sum/param[type=int]
method.static//iconv()
```

Kroki z CSS (`rodzaj#nazwa.flaga[atrybut]:pseudoklasa`), ścieżka z XPath (`/`, `//`), kombinator `/` świadomy granic deklaracji, białe znaki wokół kombinatorów bez znaczenia.

### Porównanie

| Kryterium | A (CSS) | B (XPath) | C (hybryda) |
|---|---|---|---|
| zgodność z zapisem wyjściowym | częściowa | mała | największa z trzech |
| formatowanie selektora w wielu liniach | nie | tak | tak |
| „metody tej klasy”, „return tej funkcji” jednym kombinatorem | nie | nie | tak (`/`) |
| niezależność od kształtu drzewa parsera | mała (`>`) | mała (`/`) | duża (`/`, `//`) |
| nawigacja wstecz (przodek, wcześniejsze rodzeństwo) | `:has()` | osie | `:has()`, `:in()`, metody interfejsu |
| gotowy silnik | nie | tak (`DOMXPath`) | nie |

Wariant C można rozszerzyć o osie XPath bez zmiany istniejących selektorów: zapis `ancestor::class` nie koliduje z gramatyką z rozdziału 4, bo `::` nie występuje w trybie selektora poza napisami.

## 8. Błędy kompilacji selektora

Kompilator selektora zgłasza błąd z kodem, kolumną i podpowiedzią. Przykłady komunikatów:

| Sytuacja | Komunikat |
|---|---|
| nieznany rodzaj | `Nieznany rodzaj "metod" (kolumna 7). Podobne: method.` |
| nieznana flaga | `Nieznana flaga ".seald". Podobne: sealed.` |
| atrybut węzła nieznany dla rodzaju | `Rodzaj "class" nie ma atrybutu "returns".` |
| dwa kroki bez kombinatora | `Brak kombinatora między "class" i "method". Użyj "//" (wewnątrz) albo "/" (bezpośrednio w).` |
| zły typ wartości | `Atrybut "lines" jest liczbą; podano "abc".` |

Kody błędów (w bibliotece enum `SelectorErrorCode`; `errorCode->value` daje napis z tabeli) i znak, który wskazuje kolumna:

| Kod | Sytuacja | Kolumna wskazuje |
|---|---|---|
| `syntax` | tekst niezgodny z gramatyką z rozdziału 4 | pierwszy znak, którego lekser czytający od lewej nie może dopasować; dla tokenu odrzuconego w całości (rozdział 4, reguła 5) pierwszy znak tokenu; dla końca tekstu długość tekstu + 1; dla niezamkniętego napisu cudzysłów otwierający |
| `missing-combinator` | krok po białym znaku bez kombinatora (rozdział 4, reguła 8) | pierwszy znak kroku bez kombinatora |
| `unknown-kind` | rodzaj spoza słownika wspólnego i schematów załadowanych wtyczek | pierwszy znak nazwy rodzaju |
| `unknown-flag` | flaga spoza słownika wspólnego i schematów załadowanych wtyczek | pierwszy znak nazwy, po `.` |
| `unknown-attr` | atrybut nieznany żadnemu rodzajowi | pierwszy znak nazwy, po `[` i białych znakach |
| `unknown-role` | rola nieznana żadnemu rodzajowi | pierwszy znak nazwy, po `@` |
| `unknown-pseudo` | nieznana pseudoklasa | znak `:` |
| `attr-not-on-kind` | rodzaj kroku nie ma tego atrybutu | pierwszy znak nazwy atrybutu |
| `bad-value` | wartości atrybutu nie da się odczytać w jego typie | pierwszy znak nazwy atrybutu |
| `bad-argument` | liczba albo typ argumentów pseudoklasy niezgodne z deklaracją; zastrzeżona nazwa przechwycenia | znak `:` |
| `bad-regex` | wyrażenia regularnego nie da się skompilować | znak `r` tokenu `r"…"` |
| `nth-zero` | `:nth()` albo `:arg()` z wartością zero | znak `:` |
| `as-nested` | `:as()` wewnątrz `:has()`, `:not()`, `:is()`, `:in()`, `:arg()` | znak `:` pseudoklasy `:as` |
| `line-relation` | krok `line` w niedozwolonym położeniu (rozdział 2.4) | pierwszy znak kroku `line` |
| `flag-not-in-language` | tylko tryb ścisły: flaga ze słownika wspólnego nieznana w języku, którego pliki są w kontekście | pierwszy znak nazwy flagi |
| `kind-not-in-version` | tylko tryb ścisły: rodzaj, flaga albo atrybut niedostępny w wersji języka pliku z kontekstu | pierwszy znak nazwy |

Kolumna to numer znaku (punktu kodowego Unicode) liczony od 1 od początku tekstu selektora. Znak końca linii liczy się jak każdy inny znak; selektor wieloliniowy nie ma osobnego numeru linii.

Przy kilku błędach kompilator zgłasza pierwszy według kolejności etapów z dokumentu 03, rozdział 8.1 (lekser i parser, walidacja, kompilacja wzorców), a w obrębie etapu pierwszy według kolumny. Selektor `metod/` daje więc `syntax` w kolumnie 7, a nie `unknown-kind`.

Tryb ścisły (`strict: true`) dodaje dwa ostatnie kody. Oba zależą od plików w kontekście zapytania, więc zgłasza je wykonanie zapytania, nie sama kompilacja tekstu.

## 9. Rozszerzalność języka selektorów

| Punkt rozszerzenia | Kto rozszerza | Przykład |
|---|---|---|
| rodzaje, flagi, atrybuty węzła, role | wtyczka języka (schemat) | `declare`, `.promoted` |
| pseudoklasy | wtyczka języka, użytkownik | `:long` = `[lines>50]`, z argumentem opcjonalnym `:long(80)` |
| skróty | wtyczka języka | `->save()` jako `call.method#save` |
| atrybuty węzłów `file` i `dir` | dostawca atrybutów | `[git-status=modified]`, `[owner=…]` |
| aliasy selektorów | użytkownik | pseudoklasa bez argumentów: `:controllers` = `:is(class#*Controller:not(.abstract))` |

Wersja 0.1 rezerwuje, ale nie definiuje: osie `oś::`, wzorce argumentów w skrócie wywołania (`iconv(*, "UTF-8", *)`), krok `line` w położeniach, które rozdział 2.4 uznaje za błąd `line-relation`.
