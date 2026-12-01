<?php

declare(strict_types=1);

namespace Octant\Tests\Support;

use Octant\Hit;
use Octant\Tree\CompositeValue;
use Octant\Tree\TreeNode;
use Octant\Workspace;

/**
 * Tryby wykonania zapytań porównywane w testach równoważności (dokument 03, rozdział 9, zasada 2):
 * bez odsiewu i indeksu, z odsiewem, z odsiewem i zimnym indeksem, z odsiewem i ciepłym indeksem.
 */
final class Modes
{
    public const PLAIN = 'bez odsiewu';
    public const PREFILTER = 'odsiew';
    public const COLD = 'indeks zimny';
    public const WARM = 'indeks ciepły';
    public const ALL = [self::PLAIN, self::PREFILTER, self::COLD, self::WARM];

    /**
     * Ustawia tryb na świeżym obszarze roboczym. Zimny indeks dostaje pusty katalog; ciepły dostaje
     * katalog wypełniony wpisami wszystkich plików.
     *
     * @param \Closure(): Workspace $open otwiera obszar roboczy przypadku bez opcji odsiewu i indeksu
     * @param string                $cache katalog pamięci podręcznej przypadku
     */
    public static function open(string $mode, \Closure $open, string $cache): Workspace
    {
        $workspace = $open();
        switch ($mode) {
            case self::PLAIN:
                return $workspace->prefilter(false);
            case self::PREFILTER:
                return $workspace;
            case self::COLD:
                CaseFiles::removeDir($cache . '/cold');

                return $workspace->cache($cache . '/cold');
            default:
                $open()->cache($cache . '/warm')->buildIndex();

                return $workspace->cache($cache . '/warm');
        }
    }

    /**
     * Opis dopasowań z danych dostępnych bez parsowania pliku.
     *
     * @param list<Hit> $hits
     *
     * @return list<array<string, mixed>>
     */
    public static function describe(array $hits): array
    {
        $out = [];
        foreach ($hits as $hit) {
            $node = $hit->node;
            $flags = $node->flags();
            sort($flags);
            $attrs = array_map(self::plain(...), $node->attrs);
            ksort($attrs);
            $captures = [];
            foreach ($hit->captures() as $name => $capture) {
                $captures[$name] = self::locate($capture);
            }
            $out[] = [
                'file' => $hit->file,
                'range' => $hit->range->toArray(),
                'kind' => $node->kind(),
                'name' => $node->name(),
                'short' => $node->shortName,
                'full' => $node->fullName,
                'flags' => $flags,
                'attrs' => $attrs,
                'text' => $hit->text(),
                'via' => $hit->selectorIndex,
                'selector' => $hit->selector,
                'captures' => $captures,
                'lang' => [$hit->lang, $hit->langVersion],
            ];
        }

        return $out;
    }

    /**
     * Opis położenia dopasowań w drzewie; odczyt tych pól parsuje plik węzła odtworzonego z indeksu.
     *
     * @param list<Hit> $hits
     *
     * @return list<array<string, mixed>>
     */
    public static function structure(array $hits): array
    {
        $out = [];
        foreach ($hits as $hit) {
            $node = $hit->node;
            $children = [];
            foreach ($node->roleLists() as $role => $list) {
                $children[$role] = array_map(self::locate(...), $list);
            }
            $ancestors = [];
            for ($a = $node->parent; $a !== null; $a = $a->parent) {
                $ancestors[] = self::locate($a);
            }
            $siblings = array_map(self::locate(...), $node->siblings());
            $out[] = [
                'role' => $node->role,
                'index' => $node->index,
                'ancestors' => $ancestors,
                'children' => $children,
                'siblings' => $siblings,
                'self-in-siblings' => array_search($node, $node->siblings(), true),
                'native' => is_object($node->native) ? $node->native::class : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{string, ?string, int, int}
     */
    private static function locate(TreeNode $node): array
    {
        return [$node->kind, $node->name, $node->range()->startByte, $node->range()->endByte];
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof CompositeValue) {
            return ['text' => $value->text, 'parts' => $value->parts];
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
