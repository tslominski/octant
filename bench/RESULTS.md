# Pomiar etapu 7

- Data: 2026-11-22 13:50:19 +00:00
- PHP: 8.4.6; nikic/php-parser: v5.9.0; Octant: 0.1.0
- Maszyna: Linux algol 6.8.0-137-generic #137-Ubuntu SMP PREEMPT_DYNAMIC Fri Jul 17 20:28:23 UTC 2026 x86_64
- Polecenie: `php bench/run.php vendor 3`
- Korpus: `/home/ts/projects/code-selectors/vendor`, 1552 plików `*.php`, 4661392 bajtów (RecursiveDirectoryIterator, suma `getSize()`)
- Budowa ciepłego indeksu (`buildIndex()`, jeden przebieg): 1552 plików sparsowanych, 6268 ms
- Czas: mediana z 3 przebiegów `find(selektor)->get()` w nowym obszarze roboczym, `hrtime`; jedna maszyna, jeden pomiar
- Wyniki między trybami: identyczne dla wszystkich selektorów (skrót SHA-1 listy plik:zakres:rodzaj:nazwa)

| Klasa selektora | Selektor | Tryb | Dopasowania | Sparsowane pliki | Czas [ms] |
|---|---|---|---|---|---|
| deklaracja po nazwie | `class#Parser` | bez odsiewu | 3 | 1552 | 6389.4 |
| deklaracja po nazwie | `class#Parser` | odsiew | 3 | 324 | 3108.3 |
| deklaracja po nazwie | `class#Parser` | odsiew + indeks zimny | 3 | 324 | 3372.3 |
| deklaracja po nazwie | `class#Parser` | odsiew + indeks ciepły | 3 | 0 | 135.7 |
| glob nazwy | `class#*Exception` | bez odsiewu | 177 | 1552 | 6474.8 |
| glob nazwy | `class#*Exception` | odsiew | 177 | 484 | 3125.5 |
| glob nazwy | `class#*Exception` | odsiew + indeks zimny | 177 | 484 | 3422.2 |
| glob nazwy | `class#*Exception` | odsiew + indeks ciepły | 177 | 0 | 128.4 |
| wywołanie po nazwie | `sprintf()` | bez odsiewu | 575 | 1552 | 6704.7 |
| wywołanie po nazwie | `sprintf()` | odsiew | 575 | 276 | 2077.1 |
| wywołanie po nazwie | `sprintf()` | odsiew + indeks zimny | 575 | 276 | 2246.4 |
| wywołanie po nazwie | `sprintf()` | odsiew + indeks ciepły | 575 | 275 | 1973.8 |
| bez literału | `call.new` | bez odsiewu | 2999 | 1552 | 6659.1 |
| bez literału | `call.new` | odsiew | 2999 | 1552 | 6675.4 |
| bez literału | `call.new` | odsiew + indeks zimny | 2999 | 1552 | 7353.5 |
| bez literału | `call.new` | odsiew + indeks ciepły | 2999 | 414 | 4855.0 |
| z :has | `class:has(/method#__toString)` | bez odsiewu | 5 | 1552 | 7427.9 |
| z :has | `class:has(/method#__toString)` | odsiew | 5 | 12 | 336.9 |
| z :has | `class:has(/method#__toString)` | odsiew + indeks zimny | 5 | 12 | 361.0 |
| z :has | `class:has(/method#__toString)` | odsiew + indeks ciepły | 5 | 0 | 87.3 |
| pliki po atrybucie | `file[lines>1000]` | bez odsiewu | 24 | 0 | 26.8 |
| pliki po atrybucie | `file[lines>1000]` | odsiew | 24 | 0 | 26.9 |
| pliki po atrybucie | `file[lines>1000]` | odsiew + indeks zimny | 24 | 0 | 26.8 |
| pliki po atrybucie | `file[lines>1000]` | odsiew + indeks ciepły | 24 | 0 | 26.9 |
| w pełni indeksowalny | `class.final#*Factory/method.static` | bez odsiewu | 1 | 1552 | 6992.8 |
| w pełni indeksowalny | `class.final#*Factory/method.static` | odsiew | 1 | 20 | 490.3 |
| w pełni indeksowalny | `class.final#*Factory/method.static` | odsiew + indeks zimny | 1 | 20 | 528.2 |
| w pełni indeksowalny | `class.final#*Factory/method.static` | odsiew + indeks ciepły | 1 | 0 | 88.1 |
| lista selektorów | `class#*Test, interface#*Interface` | bez odsiewu | 7 | 1552 | 6858.6 |
| lista selektorów | `class#*Test, interface#*Interface` | odsiew | 7 | 618 | 5014.7 |
| lista selektorów | `class#*Test, interface#*Interface` | odsiew + indeks zimny | 7 | 618 | 5415.0 |
| lista selektorów | `class#*Test, interface#*Interface` | odsiew + indeks ciepły | 7 | 0 | 169.3 |
| ścieżka i deklaracja | `"**/Node/**"//class.abstract` | bez odsiewu | 12 | 1552 | 6758.5 |
| ścieżka i deklaracja | `"**/Node/**"//class.abstract` | odsiew | 12 | 199 | 364.3 |
| ścieżka i deklaracja | `"**/Node/**"//class.abstract` | odsiew + indeks zimny | 12 | 199 | 400.1 |
| ścieżka i deklaracja | `"**/Node/**"//class.abstract` | odsiew + indeks ciepły | 12 | 0 | 60.6 |
| deklaracja i parametr | `method#__construct/param.promoted` | bez odsiewu | 7 | 1552 | 6802.9 |
| deklaracja i parametr | `method#__construct/param.promoted` | odsiew | 7 | 536 | 2141.9 |
| deklaracja i parametr | `method#__construct/param.promoted` | odsiew + indeks zimny | 7 | 536 | 2334.8 |
| deklaracja i parametr | `method#__construct/param.promoted` | odsiew + indeks ciepły | 7 | 0 | 80.1 |
