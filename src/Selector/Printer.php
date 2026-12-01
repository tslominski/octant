<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Selector\Ast\AttrTest;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;

/**
 * Zapis tekstowy drzewa selektora. Jedyny wymóg (dokument 03, rozdział 3.3): ponowne sparsowanie
 * tekstu daje to samo drzewo. Skróty zapisuje w formie podstawowej.
 */
final class Printer
{
    public static function selectorList(SelectorList $list): string
    {
        $parts = [];
        foreach ($list->selectors as $complex) {
            $text = '';
            foreach ($complex->steps as $index => $step) {
                if ($index > 0 || $step->explicitCombinator) {
                    $text .= $step->combinator;
                }
                $text .= self::step($step);
            }
            $parts[] = $text;
        }

        return implode(', ', $parts);
    }

    private static function step(Step $step): string
    {
        $qualifiers = '';
        foreach ($step->names as $name) {
            $qualifiers .= '#' . self::pattern($name);
        }
        foreach ($step->flags as $flag) {
            $qualifiers .= '.' . $flag->text;
        }
        foreach ($step->roles as $role) {
            $qualifiers .= '@' . $role->text;
        }
        foreach ($step->attrs as $attr) {
            $qualifiers .= self::attr($attr);
        }
        foreach ($step->pseudos as $pseudo) {
            $qualifiers .= self::pseudo($pseudo);
        }
        if ($step->kind !== Step::ANY_KIND) {
            return $step->kind . $qualifiers;
        }

        return $qualifiers === '' ? '*' : $qualifiers;
    }

    private static function attr(AttrTest $attr): string
    {
        if ($attr->operator === null || $attr->value === null) {
            return '[' . $attr->key . ']';
        }

        // Spacje wokół operatora: wartość bez cudzysłowu może zaczynać się od "=" i bez spacji
        // skleiłaby się z operatorem ("<" i "=5" dałyby "<=5").
        return '[' . $attr->key . ' ' . $attr->operator . ' ' . self::value($attr->value) . ']';
    }

    private static function pseudo(Pseudo $pseudo): string
    {
        if (!$pseudo->hasParens) {
            return ':' . $pseudo->name;
        }

        return ':' . $pseudo->name . '(' . implode(', ', array_map(self::value(...), $pseudo->args)) . ')';
    }

    private static function pattern(Value $name): string
    {
        if ($name->type === Value::GLOB && Chars::isBare($name->text)) {
            return Chars::escape($name->text);
        }

        return self::value($name);
    }

    private static function value(Value $value): string
    {
        return match ($value->type) {
            Value::RAW => Chars::escape($value->text),
            Value::STRING, Value::GLOB => self::quote(Chars::escape($value->text)),
            Value::REGEX => 'r' . self::quote($value->text) . $value->flags,
            Value::SELECTORS => self::selectorList($value->selectors ?? throw new \LogicException('Brak listy selektorów.')),
        };
    }

    /**
     * Znak `\` nie chroni cudzysłowu, a parser kończy napis na pierwszym cudzysłowie otwierającym,
     * więc tekst pochodzący z parsera nigdy nie zawiera obu rodzajów cudzysłowu naraz.
     */
    private static function quote(string $text): string
    {
        if (!str_contains($text, '"')) {
            return '"' . $text . '"';
        }
        if (!str_contains($text, "'")) {
            return "'" . $text . "'";
        }
        throw new \LogicException('Napisu z cudzysłowem i apostrofem nie da się zapisać w selektorze.');
    }
}
