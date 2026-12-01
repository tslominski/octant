<?php

declare(strict_types=1);

namespace Octant\Match;

/**
 * Zamiana globów na wyrażenia regularne (dokument 02, rozdział 3.3, tabela znaków globa).
 */
final class Glob
{
    /** @var array<string, string> */
    private static array $cache = [];

    /**
     * Glob ścieżki: `?` i `*` nie zastępują `/`, `**` zastępuje dowolny ciąg, `**​/` zero albo więcej katalogów.
     */
    public static function path(string $glob): string
    {
        return self::$cache["p\0" . $glob] ??= self::compile($glob, '/', true, false);
    }

    /**
     * Glob nazwy: `?` i `*` nie zastępują separatora przestrzeni nazw, `**` zastępuje dowolny ciąg.
     *
     * @param bool $foldAscii wzorzec porównywany z nazwą sprowadzoną do małych liter ASCII
     */
    public static function name(string $glob, string $separator, bool $foldAscii): string
    {
        return self::$cache["n\0" . $separator . "\0" . ($foldAscii ? '1' : '0') . "\0" . $glob]
            ??= self::compile($glob, $separator, false, $foldAscii);
    }

    public static function matchesPath(string $glob, string $path): bool
    {
        return preg_match(self::path($glob), $path) === 1;
    }

    /**
     * Małe litery tylko dla A–Z; litery spoza ASCII zostają bez zmian (dokument 02, rozdział 3.3).
     */
    public static function foldAscii(string $text): string
    {
        return strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    private static function compile(string $glob, string $separator, bool $directories, bool $foldAscii): string
    {
        if ($foldAscii) {
            $glob = self::foldAscii($glob);
        }
        $notSeparator = strlen($separator) === 1
            ? '[^' . preg_quote($separator, '~') . ']'
            : '(?:(?!' . preg_quote($separator, '~') . ').)';
        $regex = '';
        $length = strlen($glob);
        for ($i = 0; $i < $length; $i++) {
            $char = $glob[$i];
            if ($char === '*' && ($glob[$i + 1] ?? '') === '*') {
                $i++;
                if ($directories && ($glob[$i + 1] ?? '') === '/') {
                    $i++;
                    $regex .= '(?:.*/)?';
                } else {
                    $regex .= '.*';
                }
            } elseif ($char === '*') {
                $regex .= $notSeparator . '*';
            } elseif ($char === '?') {
                $regex .= $notSeparator;
            } else {
                $regex .= preg_quote($char, '~');
            }
        }
        // Tryb UTF-8 liczy `?` w punktach kodowych; wzorzec, który nie jest poprawnym UTF-8, porównuje bajty.
        $utf = mb_check_encoding($glob, 'UTF-8') ? 'u' : '';

        return '~\A' . $regex . '\z~s' . $utf;
    }
}
