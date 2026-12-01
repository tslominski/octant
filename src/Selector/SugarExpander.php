<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;

/**
 * Rozwinięcie skrótów pseudoklas (dokument 03, rozdział 8.1, etap 3): `:first`, `:last`, `:calls(x)`.
 * Skróty kroku (`iconv()`, `$x`, `"glob"`) rozwija już parser. Pseudoklasa o postaci niezgodnej
 * z deklaracją (`:first(1)`) zostaje bez zmian, żeby walidacja zgłosiła `bad-argument`.
 */
final class SugarExpander
{
    public static function expand(SelectorList $list): SelectorList
    {
        $selectors = [];
        foreach ($list->selectors as $complex) {
            $steps = [];
            foreach ($complex->steps as $step) {
                $steps[] = $step->withPseudos(array_map(self::pseudo(...), $step->pseudos));
            }
            $selectors[] = new ComplexSelector($steps);
        }

        return new SelectorList($selectors);
    }

    private static function pseudo(Pseudo $pseudo): Pseudo
    {
        $args = [];
        foreach ($pseudo->args as $arg) {
            $args[] = $arg->selectors !== null
                ? Value::selectors(self::expand($arg->selectors), $arg->mode, $arg->pos)
                : $arg;
        }
        if ($pseudo->name === 'first' && !$pseudo->hasParens) {
            return new Pseudo('nth', [Value::raw('1', $pseudo->pos)], true, $pseudo->pos);
        }
        if ($pseudo->name === 'last' && !$pseudo->hasParens) {
            return new Pseudo('nth', [Value::raw('-1', $pseudo->pos)], true, $pseudo->pos);
        }
        if ($pseudo->name === 'calls' && count($args) === 1 && !$args[0]->isSelectors()) {
            $inner = new Step('/', true, 'call', [$args[0]], pos: $args[0]->pos);
            $list = new SelectorList([new ComplexSelector([$inner])]);

            return new Pseudo('has', [Value::selectors($list, Value::MODE_RELATIVE, $args[0]->pos)], true, $pseudo->pos);
        }

        return new Pseudo($pseudo->name, $args, $pseudo->hasParens, $pseudo->pos);
    }
}
