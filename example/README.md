# Przykłady Octant

Skrypty uruchamia się z korzenia projektu. Każdy jest samodzielny i czyta projekt przykładowy `example/sample/` (sklep: `src/Domain`, `src/Infrastructure`, `src/Http`, `tests`; 14 plików PHP i `composer.json` z wymaganiem `php ^8.2`).

Żaden skrypt nie zmienia plików w `example/sample/`. Modyfikacje są pokazywane jako diff, a pliki generowane trafiają do `example/out/` (katalog jest w `example/.gitignore`).

Fragmenty wyjścia poniżej pochodzą z uruchomienia 2026-11-22 (PHP 8.4.6, nikic/php-parser 5.9.0) na stanie biblioteki po etapach 1–7 i 10, z enumami słownika i poprawkami opisanymi w sekcji „Poprawione po pierwszej wersji przykładów”.

| Skrypt | Co pokazuje | Polecenie |
|---|---|---|
| `01-wyszukiwanie.php` | selektory tekstowe i wariant funkcyjny, flagi, atrybuty, `:has()`, `:not()`, przechwycenia, `pluck()`, `format()`, pliki po atrybutach | `php example/01-wyszukiwanie.php` |
| `02-modyfikacje.php` | `attr`, `addFlag`, `replaceWith` z szablonem, `remove`, `wrap`, `unwrap`, `rename` z `commit()` przed zmianą zależną, `removeFlag()` z `addFlag()` na jednym węźle, zapis z enumami `Attr`, `Flag` i `match` po kodzie błędu, `append()` fragmentu do `namespace` bez klamr z `addImport()` | `php example/02-modyfikacje.php` |
| `03-generowanie-od-zera.php` | klasy DTO, wyliczenia, interfejsy i implementacje repozytoriów z tablicy opisującej encje; wynik zależny od wersji docelowej PHP | `php example/03-generowanie-od-zera.php` |
| `04-analiza-statyczna.php` | plik reguł `example/octant.yaml`, reguły architektury jako selektory, kontrole w PHP przez `filter(Closure)` i zapytania względem dopasowania (`$hit->find()`) | `php example/04-analiza-statyczna.php` |
| `05-mutate-ast.php` | `mutate()` na węzłach nikic/php-parser z zachowaniem formatowania, błąd `mutate-conflict` | `php example/05-mutate-ast.php` |
| `06-kod-z-kodu.php` | dekorator logujący wygenerowany z każdego interfejsu `*Repository` | `php example/06-kod-z-kodu.php` |
| `07-szkielety-testow.php` | klasy testów PHPUnit dla klas z `src/Domain`, które testu nie mają | `php example/07-szkielety-testow.php` |
| `08-dokumentacja-i-metryki.php` | plik `example/out/API.md`: spis typów z sygnaturami i tabela metryk na katalog | `php example/08-dokumentacja-i-metryki.php` |
| `09-cli.sh` | polecenia `bin/octant`: `find`, `count`, `apply --diff`, `explain`, `run` i ich kody wyjścia | `bash example/09-cli.sh` |
| `10-odwrocenie-zaleznosci.php` | refaktoryzacja: import z `Infrastructure` w `Domain` zastąpiony interfejsem wyprowadzonym z używanych metod | `php example/10-odwrocenie-zaleznosci.php` |
| `11-semantyka.php` | poziom S2: martwy kod (`:unused`, `refs`), hierarchia typów (`:subtype-of()`), `renameSymbol()` w kilku plikach, błąd `ambiguous-reference` | `php example/11-semantyka.php` |

Kody wyjścia: skrypt 04 kończy się kodem 1, bo raport zawiera wpisy `severity: error`; pozostałe kończą się kodem 0.

## 01 — wyszukiwanie

```
== Atrybuty: metody z co najmniej 5 parametrami, metody dłuższe niż 10 linii ==
  Order::addLine — 5 parametrów
  Order::addLine — 16 linii
  OrderController::pay — 11 linii
  ProductController::show — 14 linii

== Wywołanie w kontekście: iconv() w metodzie statycznej ==
  src/Infrastructure/TextEncoder.php:11 w toAscii(): iconv('UTF-8', 'ASCII//TRANSLIT', $text)

== Wariant funkcyjny: ten sam selektor zbudowany metodami ==
  selektor: class#*Controller.final/method.public[returns = "string"]
  App\Http\OrderController::pay
  App\Http\OrderController::open
  App\Http\ProductController::show
```

## 02 — modyfikacje

```
== replaceWith() z szablonem: iconv(z, na, tekst) → mb_convert_encoding(tekst, na, z) ==
--- a/src/Infrastructure/TextEncoder.php
+++ b/src/Infrastructure/TextEncoder.php
@@ -8,12 +8,12 @@
 {
     public static function toAscii(string $text): string
     {
-        return iconv('UTF-8', 'ASCII//TRANSLIT', $text);
+        return mb_convert_encoding($text, 'ASCII//TRANSLIT', 'UTF-8');
     }
```

Sekcja „Zmiany zależne” zmienia nazwę metody, wywołuje `commit()` i dopiero wtedy wybiera metodę po nowej nazwie. Na tej metodzie wykonuje `removeFlag('private')->addFlag('protected')`; obie zmiany modyfikatorów jednego węzła zatwierdzenie przelicza łącznie:

```
== Zmiany zależne: rename(), commit(), potem zmiana na węźle o nowej nazwie ==
-    private function legacyRound(float $value): int
+    protected function roundHalfUp(float $value): int
```

Ostatnia sekcja powtarza dwie dyrektywy z enumami (`attr(Attr::Returns, 'string')`, `addFlag(Flag::Final)`) i rozpoznaje błąd przez `match` po `EditErrorCode`:

```
== Enumy zamiast napisów: Attr, Flag i kod błędu ==
-class Product
+final class Product
-    public function name()
+    public function name(): string
  kod not-applicable: dyrektywa nie pasuje do rodzaju węzła
```

Ostatnia sekcja dopisuje fragment do istniejącego pliku: `find('file#"Money.php"/namespace')->append($fragment)->addImport('InvalidArgumentException')`. Klasa trafia na koniec ciała `namespace App\Domain;`, a deklaracja `use` po deklaracji `namespace`:

```
+use InvalidArgumentException;
+final class InvalidMoney extends InvalidArgumentException
+        $message = sprintf('Kwota ujemna: %d', $amount);
+        return new self($message);
```

## 03 — generowanie od zera

Opis encji w tablicy PHP ma pola, typy, `nullable`, listę dozwolonych wartości (`values`), znacznik `immutable` i `editable`. Warunki generatora:

- `readonly` i `enum` powstają tylko dla wersji docelowej PHP 8.1 lub nowszej; dla 8.0 pole z listą wartości zostaje napisem, a wartości nazywa klasa ze stałymi;
- dla PHP 8.0 lub nowszej pola są parametrami promowanymi konstruktora (flaga widoczności na fragmencie `param`); dla 7.4 powstają właściwości i przypisania w ciele konstruktora;
- pole `nullable` dostaje typ `?T`, wartość domyślną `null` i miejsce na końcu listy parametrów konstruktora;
- encja z więcej niż 4 polami dostaje metodę `fromArray()`;
- encja zmienna dostaje metody `withXxx()` dla pól `editable`.

```
== PHP 8.2: selektory potwierdzające zgodność kodu z opisem ==
  Customer parametry promowane: 4 z 4, akcesory: 4 z 4, fromArray: brak (oczekiwane: brak), readonly: 4 (oczekiwane: 4)
  Invoice  parametry promowane: 6 z 6, akcesory: 6 z 6, fromArray: jest (oczekiwane: jest), readonly: 0 (oczekiwane: 0)
  CustomerSegment::Retail = 'retail'
  CustomerSegment::Wholesale = 'wholesale'
  CustomerSegment::Vip = 'vip'

== PHP 8.0: CustomerSegment.php (klasa ze stałymi zamiast enum) ==
final class CustomerSegment
{
    public const RETAIL = 'retail';
    public const WHOLESALE = 'wholesale';
    public const VIP = 'vip';
}

== PHP 8.0: biblioteka odrzuca konstrukcję spoza wersji pliku ==
  Wyliczenie istnieje od wersji 8.1 języka php; wydruk ma wersję 8.0.

== PHP 7.4: biblioteka odrzuca parametr promowany ==
  Parametr promowany istnieje od wersji 8.0 języka php; wydruk ma wersję 7.4.
```

Konstruktor encji `Customer` dla wersji docelowych 8.2 i 7.4. Linia sygnatury z parametrami promowanymi przekracza 120 znaków, więc wydruk łamie ją na parametry; sygnatura dla 7.4 mieści się w jednej linii:

```
    public function __construct(
        private readonly int $id,
        private readonly string $email,
        private readonly CustomerSegment $segment,
        private readonly ?string $phone = null,
    ) {
    }
    public function __construct(int $id, string $email, string $segment, ?string $phone = null)
```

Ciało metody `withXxx()` powstaje jednym wywołaniem `append()` z kilkoma tekstami:

```
+        $copy = clone $this;
+        $copy->totalCents = $totalCents;
+        return $copy;
```

Pliki: `example/out/generated-8.2/` i `example/out/generated-8.0/`, po 8 plików. Wariant 7.4 jest tylko wypisywany.

## 04 — analiza statyczna

```
== Plik reguł: error (3) ==
  src/Infrastructure/TextEncoder.php:11 [no-iconv-in-static] iconv() w metodzie statycznej toAscii(): iconv('UTF-8', 'ASCII//TRANSLIT', $text)
  src/Http/ProductController.php:22 [no-var-dump] var_dump() w kodzie: var_dump($product);
  src/helpers.php:12 [no-var-dump] var_dump() w kodzie: var_dump($value);

== Architektura: niedozwolone importy między warstwami ==
  Domain nie może zależeć od App\Infrastructure: src/Domain/PriceCalculator.php:7 importuje App\Infrastructure\Logger

== Kontrola w PHP: metody z więcej niż 3 instrukcjami if ==
  Order::addLine() — 4 instrukcji if

== Tablica symboli: metody prywatne bez odwołania ==
  App\Domain\PriceCalculator::legacyRound() (src/Domain/PriceCalculator.php:28)

== Wynik ==
  wpisy error: 3, naruszenia architektury: 1, kod wyjścia: 1
```

Reguła `no-var-dump` ma klucz `do` i usuwa instrukcję; skrypt pokazuje jej zmiany jako diff.

## 05 — mutate() na węźle natywnym

```
== Dodatkowy argument w wywołaniu statycznym TextEncoder::slug() ==
@@ -24,7 +24,7 @@
         return json_encode([
             'id' => $product->id(),
             'name' => $product->name(),
-            'slug' => TextEncoder::slug($product->name()),
+            'slug' => TextEncoder::slug($product->name(), '-'),
         ]);

== mutate() i dyrektywa na tym samym pliku w jednym zatwierdzeniu ==
  src/Domain/Product.php: Plik ma w jednym zatwierdzeniu mutate() i edycje z dyrektyw.
```

## 06 — kod z kodu

Dla interfejsów `OrderRepository` i `ProductRepository` powstają klasy `LoggingOrderRepository` i `LoggingProductRepository`. Sygnatury metod (parametry, typy, wartości domyślne, typ zwracany) pochodzą z zapytań względem dopasowania: `$interface->members('method')`, a dla każdej metody `$method->members('param')->pluck('name', 'type', 'default')`. Zależności dekoratora są parametrami promowanymi konstruktora; metoda `void` nie dostaje instrukcji `return`.

```
== Kontrola selektorami: każda metoda interfejsu ma odpowiednik w dekoratorze ==
  LoggingOrderRepository     implementuje App\Domain\OrderRepository metody: 3, brakujące: brak
  LoggingProductRepository   implementuje App\Domain\ProductRepository metody: 4, brakujące: brak
```

## 07 — szkielety testów

```
== Klasy z src/Domain ==
  Money            pominięta: test istnieje (tests/Domain/MoneyTest.php)
  Order            utworzono tests/Domain/OrderTest.php, metody testowe: 6
  PriceCalculator  utworzono tests/Domain/PriceCalculatorTest.php, metody testowe: 1
  Product          utworzono tests/Domain/ProductTest.php, metody testowe: 6
```

## 08 — dokumentacja i metryki

```
| Katalog | Pliki | Klasy | Metody | Najdłuższa metoda | Wywołania funkcji globalnych |
|---|---|---|---|---|---|
| `src/Domain` | 7 | 4 | 31 | `Order::addLine` (16 linii) | 4 |
| `src/Http` | 2 | 2 | 6 | `ProductController::show` (14 linii) | 7 |
| `src/Infrastructure` | 3 | 3 | 11 | `PdoProductRepository::find` (11 linii) | 5 |
```

Liczby w tabeli wylicza skrypt selektorami `file:path("<katalog>/**")`, `//class`, `//method`, `//call.function` i atrybutem `lines`. Kolumna „Klasy” nie obejmuje interfejsów ani wyliczeń, kolumna „Metody” obejmuje metody interfejsów i wyliczeń.

## 09 — wiersz poleceń

```
== count: liczba metod publicznych bez typu zwracanego ==
4

== find bez dopasowań: kod 1 ==
kod wyjścia: 1

== błąd w selektorze: kod 2, komunikat na wyjściu błędów ==
octant: unknown-kind: Nieznany rodzaj "metod". Podobne: method. (kolumna 1)
kod wyjścia: 2
```

Korzeniem obszaru roboczego w CLI jest katalog bieżący, dlatego skrypt przechodzi do `example/sample` i podaje plik reguł jako `../octant.yaml`.

## 10 — odwrócenie zależności

Skrypt usuwa naruszenie wykryte w przykładzie 04. Metody klasy `Logger` używane w `Domain` wskazuje atrybut `refs` z tablicy symboli zawężonej do warstwy `Domain` i pliku klasy. Listę `implements` klasy `Logger` ustawia dyrektywa `attr('implements', […])`, a deklarację `use` interfejsu dopisuje `addImport()`. Interfejs `App\Domain\LoggerInterface` dostaje tylko metodę `info()`, bo tylko ją wywołuje kod w `Domain`; metody `error()` i `lines()` klasy `Logger` do interfejsu nie trafiają.

```
== 2. Metody klasy Logger używane w Domain ==
  info() — odwołań z Domain: 1
  metody publiczne klasy: info, error, lines; do interfejsu trafiają: info

--- a/src/Infrastructure/Logger.php
+++ b/src/Infrastructure/Logger.php
-final class Logger
+use App\Domain\LoggerInterface;
+final class Logger implements LoggerInterface

== 6. Kontrola po zmianie ==
  importy z Infrastructure w Domain: 0
  App\Infrastructure\Logger implementuje App\Domain\LoggerInterface
```

## 11 — semantyka

```
== 1a. Metody prywatne bez odwołań ==
  src/Domain/PriceCalculator.php:28 App\Domain\PriceCalculator::legacyRound

== 1b. Funkcje i stałe bez odwołań ==
  src/Domain/Product.php:9 const App\Domain\Product::MAX_NAME_LENGTH
  src/helpers.php:5 function format_price
  src/helpers.php:10 function debug_value

== 2. Implementacje interfejsów ==
  OrderRepository: (brak w obszarze roboczym)
  ProductRepository: App\Infrastructure\PdoProductRepository

== 3. renameSymbol(): klasa Money → Amount ==
  zmienione pliki: 6
  po zmianie: App\Domain\Amount, odwołań: 17

== 4. Odwołania możliwe ==
  odwołania możliwe: Symbol "name" ma odwołania możliwe: src/Http/ProductController.php:26, src/Http/ProductController.php:27, src/Http/ProductController.php:35, src/Infrastructure/PdoProductRepository.php:45. Podaj unresolved: Unresolved::Skip albo Unresolved::Rename.
  z Unresolved::Skip: zmienione pliki: 1, zmienione linie: 1
```

Sekcja 3 wypisuje też pełny diff sześciu plików (deklaracja, typy, `new`, deklaracje `use`). `:unused` obejmuje kod wołany tylko spoza obszaru roboczego: 14 metod publicznych projektu przykładowego nie ma odwołań, bo kontrolery woła framework, którego w `sample/` nie ma.

## Ograniczenia widoczne w przykładach

1. **Odwołania przez wyrażenie o nieznanym typie.** Tablica symboli nie wyznacza typów wyrażeń: `$this->logger->info()` jest odwołaniem możliwym do każdej metody `info()` w obszarze roboczym. Przykład 10 zawęża dlatego obszar roboczy do warstwy `Domain` i pliku klasy; w większym projekcie metoda o tej samej nazwie w innej klasie zawyżyłaby `refs`.
2. **Pusta linia przed wstawioną deklaracją.** `append()` do przestrzeni nazw i do klasy wstawia tekst bezpośrednio pod ostatnią instrukcją, bez pustej linii (klasa `InvalidMoney` w przykładzie 02 stoi tuż pod klamrą zamykającą `Money`). Odstępy według konwencji projektu wymagają narzędzia formatującego.
3. **`addImport()` dotyczy klas.** Dyrektywa dopisuje `use Nazwa;`; importów `use function` i `use const` nie dopisuje.
4. **Próg łamania sygnatury jest stały.** Wydruk fragmentu łamie listę parametrów powyżej 120 znaków w linii; progu nie da się ustawić.

## Poprawione po pierwszej wersji przykładów

Pierwsza wersja przykładów (stan biblioteki po etapie 10) obchodziła siedem zachowań. Poprawki z 2026-11-22 i miejsca, w których przykłady z nich korzystają:

| Zachowanie w pierwszej wersji | Stan obecny | Przykład |
|---|---|---|
| `removeFlag('private')->addFlag('protected')` na jednej metodzie dawało metodę bez modyfikatora | zmiany modyfikatorów jednego węzła są liczone łącznie; dwie różne widoczności albo dodanie i usunięcie tego samego modyfikatora dają `edit-conflict` | 02 |
| `attr('implements', …)` na istniejącej klasie było `not-applicable` | `attr('implements', …)` i `attr('extends', …)` działają na klasie, interfejsie i wyliczeniu; `null` usuwa klauzulę | 10 |
| fragment `param` nie przyjmował flag widoczności | flagi `public`, `protected`, `private`, `readonly` na parametrze `__construct` dają parametr promowany (PHP 8.0, `readonly` 8.1) | 03, 06 |
| wydruk fragmentu bez pustych linii między składowymi | pusta linia między składowymi różnego rodzaju, między metodami i po bloku `use` | 03, 06, 07 |
| `remove()` jedynej deklaracji `use` zostawiało dwie puste linie | zostaje jedna | 10 |
| `Hit` bez zapytania względem siebie | `$hit->find()`, `members()`, `children()` | 04, 06, 08, 10 |
| `bin/octant explain` po angielsku | teksty `explain` i etykiety `schema` po polsku | 09 |
| drugi napis w `append()` fragmentu był zawsze rolą | napis spoza słownika ról jest kolejnym tekstem: `append('a;', 'b;', 'c;')` | 03, 02 |
| `\\` w napisie selektora nie dopasowywało niczego | `\\` oznacza jeden znak `\`; `"App\\Domain\\"` i `"App\Domain\"` są tym samym napisem | — |
| kontrola „metoda prywatna bez wywołania” porównywała nazwy | `method.private:unused` z tablicy symboli | 04 |
| `attr('implements', …)` nie dopisywało importu | dyrektywa `addImport(fqn, alias)` | 10, 02 |
| wszystkie parametry w jednej linii | sygnatura powyżej 120 znaków ma każdy parametr w osobnej linii | 03 |
| `append()` do pustej przestrzeni nazw bez klamr było `not-applicable` | ciałem `namespace X;` są instrukcje do następnej deklaracji `namespace` albo końca pliku | 02 |
