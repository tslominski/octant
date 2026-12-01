<?php

declare(strict_types=1);

namespace Octant\Match;

use Octant\Index\Indexer;
use Octant\Schema\CommonSchema;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;

/**
 * Warunki konieczne, które plik musi spełnić, żeby jego kod mógł zawierać dopasowanie
 * (dokument 03, rozdział 8.2), oraz rozpoznanie selektorów wykonywanych na liście deklaracji
 * z indeksu (rozdział 9, zasada 3).
 *
 * Podstawa odsiewu po literałach: węzeł kodu dopasowany przez krok selektora, którego ostatni krok
 * dopasował węzeł kodu pliku F, leży w pliku F. Nazwa węzła kodu składa się z fragmentów zapisanych
 * w treści pliku (deklaracja, `namespace`, `use`), więc każdy stały ciąg znaków identyfikatora
 * ze wzorca nazwy występuje w treści pliku, z dokładnością do wielkości liter ASCII.
 *
 * Warunek jest wartością `true` (brak warunku) albo tablicą: `['and', lista]`, `['or', lista]`,
 * `['i', napis]` (podciąg bez rozróżniania wielkości liter ASCII), `['s', napis]` (podciąg dokładny).
 *
 * @internal
 */
final class Prefilter
{
    /** Pseudoklasy testujące sam węzeł, jego zakres, tekst, plik albo atrybuty zapisane w indeksie. */
    private const INDEXED_PSEUDOS = [
        'path' => true, 'lang' => true, 'line' => true, 'lines' => true, 'contains' => true, 'matches' => true,
        'extends' => true, 'implements' => true, 'uses' => true,
    ];

    /** Pseudoklasy poziomu S2: wynik zależy od tablicy symboli całego obszaru roboczego. */
    private const SEMANTIC_PSEUDOS = ['subtype-of' => true, 'referenced' => true, 'unused' => true];

    /**
     * Czy selektor używa pseudoklasy albo atrybutu poziomu S2 (dokument 03, rozdział 7.1), także
     * w argumencie innej pseudoklasy. Dla takich selektorów odsiew po literałach i przejście po liście
     * deklaracji z indeksu poziomu 1 są wyłączone (rozdział 9, zasada 7).
     *
     * @param list<ComplexSelector> $selectors
     */
    public static function semantic(array $selectors): bool
    {
        foreach ($selectors as $complex) {
            foreach ($complex->steps as $step) {
                foreach ($step->attrs as $attr) {
                    if ($attr->key === 'refs') {
                        return true;
                    }
                }
                foreach ($step->pseudos as $pseudo) {
                    if (isset(self::SEMANTIC_PSEUDOS[$pseudo->name])) {
                        return true;
                    }
                    foreach ($pseudo->args as $argument) {
                        if ($argument->selectors !== null && self::semantic($argument->selectors->selectors)) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Krok, który dopasowuje wyłącznie węzły kodu, czyli węzły leżące w pliku.
     */
    public static function codeStep(Step $step): bool
    {
        return $step->kind !== 'file' && $step->kind !== 'dir' && $step->kind !== 'line' && $step->kind !== Step::ANY_KIND;
    }

    /**
     * Krok, który może dopasować węzeł kodu.
     */
    public static function mayMatchCode(Step $step): bool
    {
        return $step->kind !== 'file' && $step->kind !== 'dir' && $step->kind !== 'line';
    }

    /**
     * Warunek dla selektora złożonego: koniunkcja warunków kroków dopasowujących węzły kodu.
     *
     * @param list<Step> $steps
     *
     * @return true|array{string, mixed}
     */
    public static function plan(array $steps): bool|array
    {
        $parts = [];
        foreach ($steps as $step) {
            if (!self::codeStep($step)) {
                continue;
            }
            foreach (self::nameRuns($step) as $run) {
                $parts[] = ['i', $run];
            }
            foreach ($step->pseudos as $pseudo) {
                $argument = $pseudo->args[$pseudo->name === 'arg' ? 1 : 0] ?? null;
                if ($pseudo->name === 'contains' && $argument !== null && $argument->text !== '') {
                    $parts[] = ['s', $argument->text];
                } elseif (in_array($pseudo->name, ['is', 'in', 'has', 'arg'], true) && $argument?->selectors !== null) {
                    // Węzeł dopasowany przez krok kodu w argumencie leży w tym samym pliku co węzeł testowany.
                    $nested = self::alternatives($argument->selectors);
                    if ($nested !== true) {
                        $parts[] = $nested;
                    }
                }
            }
        }

        return $parts === [] ? true : ['and', $parts];
    }

    /**
     * @return true|array{string, mixed}
     */
    private static function alternatives(SelectorList $list): bool|array
    {
        $parts = [];
        foreach ($list->selectors as $complex) {
            $part = self::plan($complex->steps);
            if ($part === true) {
                return true;
            }
            $parts[] = $part;
        }

        return $parts === [] ? true : ['or', $parts];
    }

    /**
     * Stałe ciągi znaków identyfikatora we wzorcach nazwy kroku, małymi literami ASCII.
     * Wyrażenie regularne nie daje literałów.
     *
     * @return list<string>
     */
    public static function nameRuns(Step $step): array
    {
        $runs = [];
        foreach ($step->names as $name) {
            if ($name->isRegex()) {
                continue;
            }
            preg_match_all('/[A-Za-z0-9_\x80-\xff]+/', $name->text, $matches);
            foreach ($matches[0] as $run) {
                $runs[] = Glob::foldAscii($run);
            }
        }

        return $runs;
    }

    /**
     * @param true|array{string, mixed} $condition
     */
    public static function satisfied(bool|array $condition, string $content): bool
    {
        if ($condition === true) {
            return true;
        }
        [$type, $value] = $condition;
        switch ($type) {
            case 'i':
                return stripos($content, $value) !== false;
            case 's':
                return str_contains($content, $value);
            case 'and':
                foreach ($value as $part) {
                    if (!self::satisfied($part, $content)) {
                        return false;
                    }
                }

                return true;
            default:
                foreach ($value as $part) {
                    if (self::satisfied($part, $content)) {
                        return true;
                    }
                }

                return false;
        }
    }

    /**
     * Czy plik o podanych zbiorach z indeksu może zawierać węzły dla wszystkich kroków kodu selektora
     * (dokument 03, rozdział 8.2, wiersz „rodzaje, nazwy, flagi obecne w pliku”).
     *
     * @param list<Step>           $steps
     * @param array<string, mixed> $entry wpis indeksu pliku
     */
    public static function entryAllows(array $steps, array $entry): bool
    {
        foreach ($steps as $step) {
            if (!self::codeStep($step)) {
                continue;
            }
            if (!isset($entry['kinds'][$step->kind])) {
                return false;
            }
            foreach ($step->flags as $flag) {
                if (!isset($entry['flags'][$flag->text])) {
                    return false;
                }
            }
            if (self::declarationKind($step->kind)) {
                foreach (self::nameRuns($step) as $run) {
                    if (!str_contains($entry['names'], $run)) {
                        return false;
                    }
                }
            }
            foreach ($step->pseudos as $pseudo) {
                $list = $pseudo->args[$pseudo->name === 'arg' ? 1 : 0]->selectors ?? null;
                if ($list === null || !in_array($pseudo->name, ['is', 'in', 'has', 'arg'], true)) {
                    continue;
                }
                // Węzły dopasowane przez kroki kodu argumentu leżą w tym samym pliku, więc wystarcza jedna możliwa gałąź.
                $possible = false;
                foreach ($list->selectors as $complex) {
                    if (self::entryAllows($complex->steps, $entry)) {
                        $possible = true;
                        break;
                    }
                }
                if (!$possible) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Rodzaj, którego każdy węzeł jest deklaracją, a więc ma wiersz na liście deklaracji indeksu.
     */
    public static function declarationKind(string $kind): bool
    {
        return isset(CommonSchema::kindSet($kind)[Indexer::DECLARATION]);
    }

    /**
     * Czy przejście dla tych selektorów daje na liście deklaracji z indeksu ten sam wynik co na
     * drzewie pliku. Lista deklaracji zachowuje relację przodek–potomek i wszystkie węzły graniczne,
     * więc dopuszczalne są kombinatory `//` i `/`; nie zachowuje rodzica, ról ani kolejności
     * rodzeństwa, więc `>`, `+`, `~`, role, `:nth()`, `:empty` i przechwycenia wymagają drzewa.
     *
     * @param list<ComplexSelector> $selectors
     */
    public static function indexable(array $selectors): bool
    {
        foreach ($selectors as $complex) {
            foreach ($complex->steps as $step) {
                if ($step->combinator !== '//' && $step->combinator !== '/') {
                    return false;
                }
                if ($step->kind !== 'file' && $step->kind !== 'dir' && !self::declarationKind($step->kind)) {
                    return false;
                }
                if (!self::indexableQualifiers($step)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function indexableQualifiers(Step $step): bool
    {
        if ($step->roles !== []) {
            return false;
        }
        foreach ($step->pseudos as $pseudo) {
            if (isset(self::INDEXED_PSEUDOS[$pseudo->name])) {
                continue;
            }
            $list = $pseudo->args[0]->selectors ?? null;
            if ($list === null) {
                return false;
            }
            if ($pseudo->name === 'has') {
                if (!self::indexable($list->selectors)) {
                    return false;
                }
            } elseif ($pseudo->name === 'is' || $pseudo->name === 'not') {
                // Argument jednokrokowy testuje sam węzeł; dłuższy idzie w górę drzewa po rodzicach.
                foreach ($list->selectors as $complex) {
                    if (count($complex->steps) !== 1 || !self::indexableQualifiers($complex->steps[0])) {
                        return false;
                    }
                }
            } else {
                return false;
            }
        }

        return true;
    }
}
