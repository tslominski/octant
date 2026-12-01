<?php

declare(strict_types=1);

namespace Octant\Selector;

/**
 * Klasy znaków z gramatyki (dokument 02, rozdział 4). Każdy argument to jeden punkt kodowy
 * albo pusty napis (koniec tekstu).
 */
final class Chars
{
    public const WHITESPACE = [' ', "\t", "\n", "\r"];

    public static function isWhitespace(string $c): bool
    {
        return in_array($c, self::WHITESPACE, true);
    }

    public static function isLetter(string $c): bool
    {
        return $c === '_' || ($c !== '' && preg_match('/^\p{L}$/u', $c) === 1);
    }

    public static function isDigit(string $c): bool
    {
        return $c !== '' && strlen($c) === 1 && $c >= '0' && $c <= '9';
    }

    public static function isMark(string $c): bool
    {
        return $c !== '' && preg_match('/^[\p{Mn}\p{Mc}]$/u', $c) === 1;
    }

    public static function isIdentChar(string $c): bool
    {
        return self::isLetter($c) || self::isDigit($c) || $c === '-' || self::isMark($c);
    }

    public static function isBareChar(string $c): bool
    {
        return self::isLetter($c) || self::isDigit($c) || self::isMark($c)
            || $c === '-' || $c === '\\' || $c === '*' || $c === '?';
    }

    public static function isVarChar(string $c): bool
    {
        return self::isLetter($c) || self::isDigit($c) || $c === '*' || $c === '?';
    }

    public static function isIdent(string $text): bool
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false || $chars === [] || !self::isLetter($chars[0])) {
            return false;
        }
        foreach ($chars as $c) {
            if (!self::isIdentChar($c)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Zamienia sekwencję dwóch znaków `\` na jeden, od lewej, bez nakładania.
     */
    public static function unescape(string $text): string
    {
        return str_replace('\\\\', '\\', $text);
    }

    /**
     * Zapis tekstu w selektorze: ciąg dwóch i więcej znaków `\` jest podwajany, pojedynczy zostaje,
     * bo parser czyta go dosłownie. Postać kanoniczna drukarki.
     */
    public static function escape(string $text): string
    {
        return (string) preg_replace_callback('/\\\\{2,}/', static fn (array $m): string => $m[0] . $m[0], $text);
    }

    public static function isBare(string $text): bool
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false || $chars === []) {
            return false;
        }
        foreach ($chars as $c) {
            if (!self::isBareChar($c)) {
                return false;
            }
        }

        return true;
    }
}
