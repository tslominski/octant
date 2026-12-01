#!/usr/bin/env bash
# Te same czynności z wiersza poleceń. Korzeniem obszaru roboczego jest katalog bieżący,
# więc skrypt przechodzi do example/sample. Żadne polecenie nie używa --write.
#
# Kody wyjścia bin/octant: 0 — powodzenie; 1 — brak dopasowań (find, apply) albo wpis
# severity: error w raporcie (run); 2 — błąd.

set -u
cd "$(dirname "$0")/sample"
octant() { php ../../bin/octant "$@"; }

section() { printf '\n== %s ==\n' "$1"; }

# --- polecenia, które muszą zakończyć się kodem 0 -------------------------------------------
set -e

section "find: metody statyczne klas final"
octant find 'class.final/method.static'

section "find z zawężeniem do katalogu: importy w src/Domain"
octant find 'import' src/Domain

section "count: liczba metod publicznych bez typu zwracanego"
octant count 'method.public:not([returns]):not(#__construct)'

section "find --format=json: dopasowanie jako dane"
octant find 'class#Money/const' --format=json

section "apply --diff: typ zwracany string dla Product::name()"
octant apply 'class#Product/method#name' --attr returns=string --diff

section "explain: zapis tekstowy selektora po rozwinięciu skrótów"
octant explain 'method.static//iconv()' | head -n 6

set +e
# --- polecenia z kodem innym niż 0 -----------------------------------------------------------

section "find bez dopasowań: kod 1"
octant find 'class#NieMaTakiej'
echo "kod wyjścia: $?"

section "run ../octant.yaml --diff: raport zawiera wpisy severity error, kod 1"
octant run ../octant.yaml --diff
echo "kod wyjścia: $?"

section "błąd w selektorze: kod 2, komunikat na wyjściu błędów"
octant find 'metod.static' 2>&1
echo "kod wyjścia: $?"

exit 0
