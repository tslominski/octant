<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Operacje na liniach i wcięciach treści pliku, wspólne dla szablonów i edytorów wtyczek.
 * Pozycje są bajtami; linia kończy się znakiem `\n`, a `\r` przed nim należy do znaku końca linii.
 */
final class SourceText
{
    public static function lineStart(string $text, int $pos): int
    {
        if ($pos <= 0) {
            return 0;
        }
        $eol = strrpos($text, "\n", $pos - strlen($text) - 1);

        return $eol === false ? 0 : $eol + 1;
    }

    /**
     * Koniec treści linii: pozycja znaku końca linii (`\r\n` albo `\n`) albo koniec tekstu.
     */
    public static function lineEnd(string $text, int $pos): int
    {
        $eol = strpos($text, "\n", $pos);
        if ($eol === false) {
            return strlen($text);
        }

        return ($eol > $pos && $text[$eol - 1] === "\r") ? $eol - 1 : $eol;
    }

    /**
     * Początek następnej linii albo koniec tekstu, gdy linia nie ma znaku końca linii.
     */
    public static function nextLineStart(string $text, int $pos): int
    {
        $eol = strpos($text, "\n", $pos);

        return $eol === false ? strlen($text) : $eol + 1;
    }

    /**
     * Białe znaki na początku linii, w której leży pozycja.
     */
    public static function indentAt(string $text, int $pos): string
    {
        $start = self::lineStart($text, $pos);

        return substr($text, $start, strspn($text, " \t", $start));
    }

    /**
     * Czy między początkiem linii a pozycją stoją tylko białe znaki.
     */
    public static function startsLine(string $text, int $pos): bool
    {
        $start = self::lineStart($text, $pos);

        return strspn($text, " \t", $start, $pos - $start) === $pos - $start;
    }

    /**
     * Czy między pozycją a końcem linii stoją tylko białe znaki.
     */
    public static function endsLine(string $text, int $pos): bool
    {
        $end = self::lineEnd($text, $pos);

        return strspn($text, " \t", $pos, $end - $pos) === $end - $pos;
    }

    public static function skipWhitespace(string $text, int $pos): int
    {
        return $pos + strspn($text, " \t\r\n", $pos);
    }

    public static function skipWhitespaceBack(string $text, int $pos): int
    {
        while ($pos > 0 && str_contains(" \t\r\n", $text[$pos - 1])) {
            $pos--;
        }

        return $pos;
    }

    public static function eol(string $text): string
    {
        return str_contains($text, "\r\n") ? "\r\n" : "\n";
    }

    /**
     * Tekst wstawiany dostaje znak końca linii pliku (dokument 03, rozdział 5.1).
     */
    public static function withEol(string $text, string $eol): string
    {
        $text = str_replace("\r\n", "\n", $text);

        return $eol === "\n" ? $text : str_replace("\n", $eol, $text);
    }

    /**
     * Przenosi tekst wieloliniowy na inne wcięcie: druga i dalsze linie tracą wcięcie `$from`
     * i dostają `$to` z zachowaniem wcięć względnych; pusta linia zostaje pusta.
     */
    public static function reindent(string $text, string $from, string $to): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        foreach ($lines as $index => $line) {
            if ($index === 0) {
                continue;
            }
            if (trim($line) === '') {
                $lines[$index] = '';
                continue;
            }
            $common = 0;
            $max = min(strlen($from), strspn($line, " \t"));
            while ($common < $max && $line[$common] === $from[$common]) {
                $common++;
            }
            $lines[$index] = $to . substr($line, $common);
        }

        return implode("\n", $lines);
    }
}
