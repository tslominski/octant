<?php

declare(strict_types=1);

namespace App\Infrastructure;

final class TextEncoder
{
    public static function toAscii(string $text): string
    {
        return iconv('UTF-8', 'ASCII//TRANSLIT', $text);
    }

    public function toLatin2(string $text): string
    {
        return iconv('UTF-8', 'ISO-8859-2', $text);
    }

    public static function slug(string $text): string
    {
        $ascii = self::toAscii($text);

        return strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $ascii), '-'));
    }
}
