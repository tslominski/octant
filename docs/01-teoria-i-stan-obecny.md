# Teoria i stan obecny

Wersja robocza 0.1, 2026-11-20. Dokument jest syntezą pięciu raportów z katalogu `research/`. Każde zdanie z liczbą wskazuje raport źródłowy; adres URL, sposób odczytu i wynik surowy są w aneksach tych raportów. Wszystkie odczyty stron i rejestrów pochodzą z 2026-11-20 i są migawkami.

| Raport | Zakres |
|---|---|
| `research/01-istniejace-narzedzia.md` | 50 narzędzi zapytań o kod i przepisywania kodu (liczba z raportu 01) |
| `research/02-teoria-lsp-analiza-linq.md` | serwery języków, analiza statyczna, LINQ, Sizzle, Selectors Level 4, XPath |
| `research/03-parsery-i-zapis.md` | parsery dla ośmiu języków i trzech hostów, techniki zapisu, wspólne modele drzewa |
| `research/05-indeksowanie-i-wersje.md` | indeksowanie kodu, obsługa wersji języków |
| `research/04-nazwy.md` | dostępność nazw w rejestrach pakietów |

## 1. Odpowiedzi na pytania wyjściowe

### 1.1 Czy istnieją podobne biblioteki

Raport 01 nie znalazł narzędzia, które łączy cztery cechy: selektory w stylu CSS albo XPath, hierarchię katalog/plik/klasa/metoda w jednym zapytaniu, płynny interfejs w stylu jQuery i przepisywanie kodu dla wielu języków. Każde zbadane narzędzie ma w pełni najwyżej dwie z nich.

| Narzędzie | Selektory CSS/XPath | Plik w zapytaniu | Interfejs płynny | Przepisywanie | Języki | PHP |
|---|---|---|---|---|---|---|
| esquery + ESLint | CSS | nie | nie | przez reguły w kodzie | JS/TS | nie |
| tsquery | CSS (esquery) | nie | częściowo (`map`, `replace`) | tak, bez zachowania formatowania | TS/JS | nie |
| jscodeshift | nie | nie | tak („jQuery-like API” w README) | tak | JS/TS | nie |
| ast-grep | nie (wzorce kodu, YAML) | nie (ścieżki poza zapytaniem) | `find`/`findAll`/`replace`/`commitEdits` | tak | 28 wbudowanych (raport 01) | tak |
| Semgrep | nie (wzorce kodu, YAML) | `paths` w regule | nie | `fix` | wiele | tak |
| PMD | XPath 3.1 | `pmd:fileName()` | nie | nie | Java, Kotlin i inne | tylko wykrywanie duplikatów |
| srcML | XPath | `unit/@filename` | nie | przez XSLT | 4 (raport 01) | nie |
| tree-sitter queries | nie (S-wyrażenia) | nie | nie | nie | gramatyki tree-sitter | tak |
| CodeQL | nie (QL) | tak (baza faktów) | nie | nie | bez PHP (raport 02) | nie |
| Joern, NDepend CQLinq | nie (łańcuch wywołań) | tak | tak | nie | zależnie od frontendu | Joern: `php2cpg` |
| Rector | nie (reguły w kodzie) | konfiguracja | nie | tak, z zachowaniem formatowania | PHP | tak |
| PHP-Parser-Selectors | CSS | nie | nie | nie | PHP | tak; porzucony w 2014 (raport 01) |
| php-ast-edit | własne (`class:`, `method:Owner::name`) | nie | nie | operacje w JSON | PHP | tak |
| PHPat, deptrac, PHPArkitect | selektory klas w kodzie albo YAML | ścieżki, przestrzenie nazw | tak (PHPat) | nie | PHP | tak |

Pełne opisy, przykłady zapytań skopiowane z dokumentacji, licencje i stan utrzymania: raport 01.

### 1.2 Jak działają serwery języków. Czy kod „grzebie bezpośrednio w AST”

Serwer języka jest osobnym procesem. Edytor wysyła mu treść otwartych dokumentów i żądania w JSON-RPC. Protokół LSP przesyła adresy dokumentów, pozycje, zakresy i symbole. Drzewo składniowe nie wychodzi poza serwer i protokół nie ma języka zapytań o drzewo (raport 02, rozdziały 3.1 i 3.5).

Serwer nie pracuje na jednym AST. Trzyma kilka warstw:

1. tekst dokumentów;
2. drzewo składniowe, zwykle bezstratne (z białymi znakami i komentarzami) i odporne na błędy składni;
3. indeks deklaracji całego projektu, żeby nie parsować wszystkich plików przy każdym żądaniu;
4. model semantyczny (powiązania nazw, typy) liczony na żądanie dla miejsca, o które pyta edytor, z zapamiętaniem wyniku.

Przykłady z raportu 02: rust-analyzer (drzewa czerwono-zielone biblioteki rowan, obliczenia przyrostowe biblioteki salsa), Roslyn (drzewa niemutowalne pełnej wierności i `SemanticModel`), Pyright (tokenizer, parser, binder, leniwy ewaluator typów), PhpStorm (PSI i drzewa stubów w indeksie).

Biblioteki selektorów nie da się zasilać z serwera LSP. Żądanie `documentSymbol` zwraca deklaracje bez parametrów, instrukcji i wywołań; jedyny znacznik symbolu to `Deprecated`, więc nie ma `static`, `final` ani widoczności. Żądania o cały projekt (`references`, `callHierarchy`, `typeHierarchy`, `rename`) wymagają pozycji w pliku (raport 02, rozdział 3.6). LSP i format indeksu SCIP mogą być opcjonalnym źródłem relacji między plikami dla warstwy semantycznej (dokument 03, rozdział 7).

### 1.3 Jak działa statyczna analiza kodu

Etapy (raport 02, rozdział 4.1): lekser → parser (AST albo CST) → rozwiązywanie nazw → wnioskowanie typów → graf przepływu sterowania → analiza przepływu danych → analiza skażeń. Narzędzia bazodanowe (CodeQL, Soufflé, Joern) zamieniają kod na relacje albo graf i odpowiadają na zapytania.

Analizatory PHP: PHPStan, Psalm i Rector parsują przez nikic/php-parser; Phan przez rozszerzenie `php-ast`. Reguła PHPStan deklaruje klasę węzła (`getNodeType()`) i dostaje węzeł razem z obiektem `Scope`, który zna typy wyrażeń w danym miejscu. Rector używa typów PHPStan i drukarki php-parser zachowującej formatowanie (raport 02, rozdział 4.2).

### 1.4 Czy są analizatory z regułami zewnętrznymi, działającymi jak selektory

Tak. Podział z raportu 02, rozdział 4.4:

| Język reguł | Narzędzia | Przykład |
|---|---|---|
| selektory CSS | ESLint (`no-restricted-syntax`, esquery) | `FunctionDeclaration[params.length>3]` |
| XPath | PMD | `//MethodDeclaration[pmd-java:hasAnnotation("java.lang.Override")]` |
| wzorzec kodu w YAML | Semgrep, ast-grep | `foo($A, $B)` z metazmiennymi |
| S-wyrażenia | tree-sitter | `(class_declaration name: (identifier) @class_name)` |
| Datalog | CodeQL | zapytania QL na bazie faktów |
| reguły w kodzie | PHPStan, Psalm, Phan, Rector, Clippy, analizatory Roslyn, Error Prone, analizator Darta, mypy | klasa z typem węzła i funkcją |
| brak reguł zewnętrznych | Ruff, Pyright | — |

Dla PHP reguły deklaratywne w stylu selektorów mają tylko narzędzia wielojęzyczne oparte na wzorcach kodu (Semgrep, ast-grep). Analizatory PHP wymagają reguł w kodzie.

### 1.5 Co z LINQ

LINQ jest modelem dla wariantu funkcyjnego, nie gotowym narzędziem do zapytań o kod (raport 02, rozdział 5). Cztery własności przechodzą do specyfikacji:

1. **Dwie składnie, jedno zapytanie.** Kompilator C# tłumaczy składnię zapytań na wywołania metod; między formami nie ma różnicy semantycznej. W bibliotece selektor tekstowy i łańcuch metod budują ten sam obiekt `Selector`.
2. **Wykonanie odroczone.** Zmienna zapytania przechowuje opis zapytania, nie wynik. `Selection` wykonuje zapytanie przy metodzie końcowej albo iteracji.
3. **Zapytanie jako dane (`IQueryable`, drzewa wyrażeń).** Dostawca tłumaczy drzewo zapytania na inny język. `Selector` jest danymi, więc planista może go wykonać na indeksie zamiast na drzewie.
4. **Osie jako metody.** LINQ to XML ma `Descendants()`, `Ancestors()`, `Elements()`; Roslyn ma `DescendantNodes().OfType<MethodDeclarationSyntax>().Where(...)`. Odpowiadają im `find()`, `parents()`, `children()`.

NDepend CQLinq stosuje LINQ do zapytań o kod .NET (`Types.Where(...).ChildMethods()`), tylko do odczytu (raport 01).

## 2. Dopasowanie składniowe a semantyczne

Zapytanie „wszystkie wywołania globalnej funkcji `iconv`” nie ma w PHP poprawnej odpowiedzi czysto składniowej (raport 02, rozdział 4.5):

| Kod | Wywołanie `\iconv`? | Co rozstrzyga |
|---|---|---|
| `iconv(...)` poza przestrzenią nazw, `\iconv(...)` | tak | składnia |
| `namespace App; iconv(...)` | tak, jeżeli nie istnieje `App\iconv`; PHP rozstrzyga w czasie wykonania | lista funkcji projektu |
| `use function Foo\iconv; iconv(...)` | nie | nazwy w pliku (`NameResolver`) |
| `$obj->iconv(...)`, `Foo::iconv(...)` | nie | rodzaj węzła |
| `$f = 'iconv'; $f(...)`, `call_user_func('iconv', ...)` | tak, pośrednio | przepływ danych |
| `$g = iconv(...);` (callable pierwszej klasy) | nie wywołuje, tworzy domknięcie | rodzaj węzła |

Stąd cztery poziomy wiedzy w dokumencie 03, rozdział 7: składnia, nazwy w pliku, indeks projektu, typy. Ten sam podział mają Clippy (`EarlyLintPass` i `LateLintPass`) oraz analizatory Roslyn (akcja węzła składni i akcja symbolu).

## 3. Sizzle, Selectors Level 4, XPath

Sizzle tokenizuje selektor, kompiluje go do funkcji dopasowującej i trzyma skompilowane selektory w pamięci podręcznej. Dopasowanie zaczyna od najbardziej prawego członu: bierze kandydatów i sprawdza ich przodków. Rejestr pseudoklas (`Sizzle.selectors.pseudos`) jest otwarty dla użytkownika (raport 02, rozdział 6).

| Źródło | Co przechodzi do DSL | Co nie przechodzi |
|---|---|---|
| CSS / Selectors 4 | krok `rodzaj#nazwa.flaga[atrybut]`, kombinatory `>`, `+`, `~`, pseudoklasy `:is()`, `:not()`, `:has()`, przestrzeń nazw `ns\|E` | spacja jako kombinator; specyficzność; pseudoelementy |
| XPath | ścieżka `/`, `//`, predykaty liczbowe, nawigacja w górę i wstecz (w API: `parents()`, `prev()`) | pełny język wyrażeń; osie w wersji 0.1 |
| Sizzle / jQuery | kompilacja i pamięć podręczna selektorów, rejestr pseudoklas, obiekt selekcji z łańcuchem metod, `end()`, `closest()` | — |
| esquery | wyrażenia regularne w testach, kategorie węzłów (`:statement`, `:function`) jako rodzaje nadrzędne | wskaźnik podmiotu `!` (zastąpiony przez `:has()`, `:in()`, `:as()`) |
| grasp | `#nazwa` i `#/regex/` dla identyfikatorów | — |
| ast-grep | odroczone edycje i `commitEdits`; relacje `inside`/`has`/`follows` | wzorzec kodu jako język zapytań |
| tree-sitter, Semgrep | przechwycenia nazwane (`:as()`), role dzieci (`@rola`) | metazmienne typowane |
| PMD | pseudoklasy semantyczne (`typeIs`) jako rozszerzenie poziomu S3 | — |
| php-ast-edit | strażnik treści pliku przed zapisem | — |

Drzewo kodu różni się od DOM w trzech punktach, które wymusiły elementy spoza CSS: dziecko ma rolę u rodzica (`@cond`, `@args`); zagnieżdżenie deklaracji nie pokrywa się z zagnieżdżeniem składniowym (kombinator `/` z węzłami granicznymi); nazwy węzłów zależą od parsera (słownik wspólny rodzajów).

## 4. Parsery i zapis

Wnioski raportu 03:

1. **PHP w PHP: nikic/php-parser 5.x.** Raport podaje wersję 5.9.0 z 2026-09-13. Biblioteka daje pozycje bajtowe węzłów (`startFilePos`, `endFilePos`), tablicę tokenów, `NameResolver`, `NodeFinder` i drukarkę `printFormatPreserving`. Microsoft tolerant-php-parser nie ma drukarki, a ostatnie wydanie pochodzi z 2022-10-05.
2. **Zapis: edycje tekstowe na zakresach bajtów**, z odrzucaniem edycji nakładających się i ponownym parsowaniem po nałożeniu. Tak działają mago i `Patcher` w PHPStan (raport 03). Drukarka php-parser służy do generowania tekstu nowych i zmienionych węzłów.
3. **Kolejne języki: tree-sitter.** Gramatyki wszystkich ośmiu języków są w ast-grep (raport 03). tree-sitter nie rozwiązuje nazw ani typów. Dart ma trzy niezależne gramatyki o różnych nazwach węzłów.
4. **tree-sitter z PHP**: rozszerzenie z pakietem gramatyk, proces pomocniczy zwracający JSON albo własne wiązanie FFI. Każda droga wymaga instalacji poza Composerem.
5. **Zakresy.** php-parser podaje koniec zakresu domknięty, tree-sitter i ESLint — wyłączny; jednostką są bajty albo znaki zależnie od narzędzia. Specyfikacja ustala jedną konwencję (dokument 03, rozdział 5.1).
6. **Wspólny model drzewa.** Żadne ze zbadanych narzędzi nie ma słownika węzłów wspólnego dla wielu języków, który użytkownik pisze ręcznie w zapytaniu; Semgrep ma ogólne AST wewnątrz silnika, LSP ma `SymbolKind` z 26 wartościami (raport 02), SCIP ma 86 rodzajów (raport 03). Tabela „pojęcie → węzeł” dla php-parser i ośmiu gramatyk tree-sitter jest w raporcie 03 i stanowi podstawę słownika wspólnego z dokumentu 02, rozdział 2.4.

## 5. Indeksowanie i wersje języków

### 5.1 Indeksowanie

Wyszukiwarki kodu (Google Code Search, Zoekt, livegrep, Hound) działają dwuetapowo. Z zapytania wyprowadzają warunek konieczny na literałach albo trigramach, wybierają pliki-kandydatów z indeksu i dopiero je sprawdzają pełnym dopasowaniem. Semgrep i ast-grep stosują tę samą zasadę bez indeksu: odsiewają pliki po literałach reguły przed parsowaniem (raport 05, A.1 i A.3).

Narzędzia PHP (PHPStan, Psalm, Rector, PHP-CS-Fixer) wykrywają zmianę pliku po skrócie treści. Całą pamięć podręczną unieważniają przy zmianie wersji narzędzia, konfiguracji albo wersji PHP. PHPStan analizuje ponownie pliki zależne tylko wtedy, gdy zmieniło się publiczne API zmienionego pliku. AST na dysku przechowuje tylko Psalm (raport 05, A.3).

Serwery języków i środowiska programistyczne trzymają indeks deklaracji projektu (PhpStorm: indeks stubów; Phpactor: pliki `serialize()`; clangd: indeks w tle). Formaty wymiany indeksu symboli: ctags, LSIF, SCIP (raport 05, A.2).

Pomiar z raportu 05, aneks A1 (pomiar własny podagenta z 2026-11-20; nikic/php-parser 4.18.0, PHP 8.4.6 bez Xdebuga, 1033 pliki z `vendor/symfony`, 4 761 537 bajtów źródeł, trzy przebiegi, bez odczytu z dysku; wynik jest migawką jednej maszyny):

| Operacja | Czas [ms] | Rozmiar danych [bajty] |
|---|---|---|
| parsowanie | 722,2–726,1 | 4 761 537 (źródła) |
| `unserialize` | 109,9–111,5 | 71 274 778 |
| `igbinary_unserialize` | 49,9–50,5 | 15 273 968 |
| `json_decode` + `JsonDecoder::decode` | 413,3–419,3 | 49 009 750 |

Pamięć podręczna pełnego AST skraca odczyt, ale zajmuje więcej miejsca niż źródła, a drukarka zachowująca formatowanie potrzebuje także tokenów pliku. Stąd poziom 1 indeksu w dokumencie 03 (rozdział 9) przechowuje listę deklaracji i zbiory rodzajów, nazw i flag, a nie AST.

### 5.2 Wersje języków

| Język | Źródło wersji projektu | Czy wersja zmienia parsowanie |
|---|---|---|
| PHP | `composer.json`: `config.platform.php` (PHPStan), dolna granica `require.php` (Rector, Psalm) | tak — słowa kluczowe przez emulację leksera php-parser (`enum` jest identyfikatorem przy wersji 8.0) |
| JavaScript | `ecmaVersion` w konfiguracji narzędzia | tak |
| TypeScript | wersja kompilatora, `target` | parser przyjmuje najnowszą składnię |
| Python | `requires-python` w `pyproject.toml`, `target-version` | tak w `ast.parse(feature_version=…)`; ruff przyjmuje nowszą składnię i zgłasza diagnostykę |
| Rust | edycja w `Cargo.toml`, na pakiet | tak — słowa kluczowe edycji |
| Java | `--release` / `--source` w konfiguracji budowania | javac przyjmuje składnię i zgłasza diagnostykę |
| C# | `LangVersion` w pliku projektu | Roslyn przyjmuje składnię i zgłasza diagnostykę |
| Dart | `environment.sdk` w `pubspec.yaml`, na pakiet; `// @dart=` na plik | analizator przyjmuje składnię i zgłasza diagnostykę |

Źródło tabeli: raport 05, B.1–B.8. tree-sitter nie ma przełącznika wersji; gramatyka obejmuje najnowszą składnię (raport 05, B.9).

php-parser ma `PhpVersion` i `ParserFactory::createForVersion()`. Opcja `phpVersion` drukarki zmienia styl wydruku i nie odrzuca składni nowszej niż wersja docelowa, więc kontrolę wstawianego kodu względem wersji musi wykonać edytor wtyczki (raport 05, B.1). Tabela konstrukcji PHP 7.4–8.6 z odnośnikami do RFC i nazwami węzłów php-parser jest w raporcie 05, B.1; z niej pochodzą pola „od wersji” schematu wtyczki PHP.

## 6. Wnioski dla specyfikacji

| Wniosek | Miejsce w specyfikacji |
|---|---|
| własny parser na język, nie LSP | dokument 03, rozdział 6 |
| krok selektora z CSS, ścieżka z XPath, kombinator świadomy granic deklaracji | dokument 02, rozdziały 3 i 7 |
| słownik wspólny rodzajów + rodzaje swoiste z przedrostkiem języka | dokument 02, rozdziały 2.4 i 2.5 |
| selektor tekstowy i łańcuch metod budują jeden obiekt zapytania; wykonanie odroczone | dokument 03, rozdział 3 |
| zmiany jako odroczone edycje tekstowe, zatwierdzane z ponownym parsowaniem | dokument 03, rozdziały 4 i 5 |
| poziomy semantyki S0–S3; wersja 0.1 kończy na nazwach w pliku | dokument 03, rozdział 7 |
| reguły zewnętrzne w YAML: selektor + komunikat + dyrektywy | dokument 03, rozdział 4.2 |
| testy zgodności jako dane wspólne dla implementacji w PHP, Pythonie i Rust | dokument 03, rozdział 10 |
