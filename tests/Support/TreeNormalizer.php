<?php

declare(strict_types=1);

namespace Octant\Tests\Support;

use Octant\Selector\Ast\AttrTest;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;

/**
 * Postać znormalizowana drzewa selektora z tests/conformance/README.md: wspólna dla drzewa
 * zbudowanego przez bibliotekę i dla pola `tree` przypadku testowego.
 */
final class TreeNormalizer
{
    /**
     * @return list<list<array<string, mixed>>>
     */
    public static function fromAst(SelectorList $list): array
    {
        $out = [];
        foreach ($list->selectors as $complex) {
            $out[] = array_map(self::step(...), $complex->steps);
        }

        return $out;
    }

    /**
     * @param list<list<array<string, mixed>>> $tree
     * @param ?string                          $firstCombinator domyślny kombinator pierwszego kroku
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function fromExpected(array $tree, ?string $firstCombinator = '//'): array
    {
        $out = [];
        foreach ($tree as $complex) {
            $steps = [];
            foreach (array_values($complex) as $index => $step) {
                $steps[] = [
                    'comb' => array_key_exists('comb', $step) ? $step['comb'] : ($index === 0 ? $firstCombinator : null),
                    'kind' => (string) ($step['kind'] ?? '*'),
                    'names' => self::unique(array_map(self::expectedValue(...), $step['names'] ?? [])),
                    'flags' => self::strings($step['flags'] ?? []),
                    'roles' => self::strings($step['roles'] ?? []),
                    'attrs' => self::unique(array_map(self::expectedAttr(...), $step['attrs'] ?? [])),
                    'pseudos' => self::unique(array_map(self::expectedPseudo(...), $step['pseudos'] ?? [])),
                ];
            }
            $out[] = $steps;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private static function step(Step $step): array
    {
        return [
            'comb' => $step->combinator,
            'kind' => $step->kind,
            'names' => self::unique(array_map(self::value(...), $step->names)),
            'flags' => self::strings(array_map(static fn ($flag): string => $flag->text, $step->flags)),
            'roles' => self::strings(array_map(static fn ($role): string => $role->text, $step->roles)),
            'attrs' => self::unique(array_map(self::attr(...), $step->attrs)),
            'pseudos' => self::unique(array_map(self::pseudo(...), $step->pseudos)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function value(Value $value): array
    {
        return match ($value->type) {
            Value::REGEX => ['flags' => $value->flags, 'regex' => $value->text],
            Value::SELECTORS => ['selectors' => self::fromAst($value->selectors)],
            default => [$value->type => $value->text],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function attr(AttrTest $attr): array
    {
        return $attr->value === null
            ? ['key' => $attr->key]
            : ['key' => $attr->key, 'op' => $attr->operator, 'value' => self::value($attr->value)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pseudo(Pseudo $pseudo): array
    {
        return ['args' => array_map(self::value(...), $pseudo->args), 'name' => $pseudo->name];
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function expectedValue(array $value, ?string $nestedCombinator = null): array
    {
        if (array_key_exists('regex', $value)) {
            $flags = array_unique(str_split((string) ($value['flags'] ?? '')));
            sort($flags);

            return ['flags' => implode('', array_filter($flags, static fn (string $f): bool => $f !== '')), 'regex' => (string) $value['regex']];
        }
        if (array_key_exists('selectors', $value)) {
            return ['selectors' => self::fromExpected($value['selectors'], $nestedCombinator)];
        }
        $type = (string) array_key_first($value);

        return [$type => (string) $value[$type]];
    }

    /**
     * @param array<string, mixed> $attr
     *
     * @return array<string, mixed>
     */
    private static function expectedAttr(array $attr): array
    {
        return array_key_exists('op', $attr)
            ? ['key' => $attr['key'], 'op' => $attr['op'], 'value' => self::expectedValue($attr['value'])]
            : ['key' => $attr['key']];
    }

    /**
     * @param array<string, mixed> $pseudo
     *
     * @return array<string, mixed>
     */
    private static function expectedPseudo(array $pseudo): array
    {
        // Selektor względny w :has() zaczyna się domyślnie od "//"; w :is(), :not(), :in(), :arg() od null.
        $nested = $pseudo['name'] === 'has' ? '//' : null;
        $args = [];
        foreach ($pseudo['args'] ?? [] as $arg) {
            $args[] = self::expectedValue($arg, $nested);
        }

        return ['args' => $args, 'name' => (string) $pseudo['name']];
    }

    /**
     * @param list<mixed> $items
     *
     * @return list<string>
     */
    private static function strings(array $items): array
    {
        $items = array_values(array_unique(array_map(strval(...), $items)));
        sort($items, SORT_STRING);

        return $items;
    }

    /**
     * Sortuje listę kwalifikatorów i usuwa powtórzenia (reguła normalizacji 2).
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private static function unique(array $items): array
    {
        $byKey = [];
        foreach ($items as $item) {
            $byKey[json_encode(self::sortKeys($item), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)] = self::sortKeys($item);
        }
        ksort($byKey, SORT_STRING);

        return array_values($byKey);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
