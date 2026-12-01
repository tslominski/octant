<?php

declare(strict_types=1);

namespace Octant\Language;

/**
 * Wersja jako ciąg liczb rozdzielonych kropkami (dokument 02, rozdział 2.7).
 */
final class Version
{
    /**
     * Porównanie składnik po składniku; brakujący składnik ma wartość 0.
     */
    public static function compare(string $a, string $b): int
    {
        $left = explode('.', $a);
        $right = explode('.', $b);
        $count = max(count($left), count($right));
        for ($i = 0; $i < $count; $i++) {
            $result = (int) ($left[$i] ?? 0) <=> (int) ($right[$i] ?? 0);
            if ($result !== 0) {
                return $result;
            }
        }

        return 0;
    }

    public static function test(string $actual, string $operator, string $expected): bool
    {
        $result = self::compare($actual, $expected);

        return match ($operator) {
            '=' => $result === 0,
            '!=' => $result !== 0,
            '<' => $result < 0,
            '<=' => $result <= 0,
            '>' => $result > 0,
            '>=' => $result >= 0,
            default => false,
        };
    }
}
