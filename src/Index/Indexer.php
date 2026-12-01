<?php

declare(strict_types=1);

namespace Octant\Index;

use Octant\Match\Glob;
use Octant\Schema\CommonSchema;
use Octant\Tree\CompositeValue;
use Octant\Tree\TreeNode;

/**
 * Buduje część wpisu indeksu poziomu 1 z drzewa pliku: listę deklaracji oraz zbiory rodzajów,
 * flag i nazw obecnych w pliku (dokument 03, rozdział 9).
 */
final class Indexer
{
    public const DECLARATION = 'declaration';

    /**
     * Węzły deklaracji w kolejności przejścia w głąb. Ta sama kolejność numeruje wiersze wpisu
     * i łączy węzły z indeksu z węzłami drzewa po sparsowaniu pliku.
     *
     * @param array<string, list<TreeNode>> $roles dzieci węzła pliku według roli
     *
     * @return list<TreeNode>
     */
    public static function declarations(array $roles): array
    {
        $out = [];
        $stack = [];
        foreach (array_reverse($roles) as $list) {
            foreach (array_reverse($list) as $node) {
                $stack[] = $node;
            }
        }
        while ($stack !== []) {
            $node = array_pop($stack);
            if (isset($node->kinds[self::DECLARATION])) {
                $out[] = $node;
            }
            foreach (array_reverse($node->roles) as $list) {
                foreach (array_reverse($list) as $child) {
                    $stack[] = $child;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, list<TreeNode>> $roles
     *
     * @return array{decls: ?string, kinds: array<string, true>, flags: array<string, true>, names: string}
     *         `decls` jest null, gdy atrybutu deklaracji nie da się zapisać; plik korzysta wtedy tylko ze zbiorów
     */
    public static function build(array $roles): array
    {
        $kinds = [];
        $flags = [];
        $names = [];
        $decls = [];
        $encodable = true;
        // Stos: węzeł i numer wiersza najbliższej deklaracji nadrzędnej.
        $stack = [];
        foreach (array_reverse($roles) as $list) {
            foreach (array_reverse($list) as $node) {
                $stack[] = [$node, -1];
            }
        }
        while ($stack !== []) {
            [$node, $owner] = array_pop($stack);
            $kinds += $node->kinds;
            $flags += $node->flags;
            if (isset($node->kinds[self::DECLARATION])) {
                $row = count($decls);
                try {
                    $decls[] = self::row($node, $owner);
                } catch (\UnexpectedValueException) {
                    $encodable = false;
                    $decls[] = [];
                }
                foreach ([$node->name, $node->shortName, $node->fullName] as $name) {
                    if ($name !== null) {
                        $names[Glob::foldAscii($name)] = true;
                    }
                }
                $owner = $row;
            }
            foreach (array_reverse($node->roles) as $list) {
                foreach (array_reverse($list) as $child) {
                    $stack[] = [$child, $owner];
                }
            }
        }

        return [
            // Lista deklaracji jest osobno zserializowana: odsiew czyta same zbiory i nie płaci za jej odtworzenie.
            'decls' => $encodable ? serialize($decls) : null,
            'kinds' => $kinds,
            'flags' => $flags,
            'names' => implode("\n", array_map(strval(...), array_keys($names))),
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function row(TreeNode $node, int $owner): array
    {
        $range = $node->range();

        return [
            $node->kind,
            $node->name,
            $node->shortName,
            $node->fullName,
            array_map(strval(...), array_keys($node->flags)),
            self::encode($node->attrs),
            [$range->startByte, $range->endByte, $range->startLine, $range->startColumn, $range->endLine, $range->endColumn],
            $owner,
            ($node->boundary ? 1 : 0) | ($node->caseInsensitive ? 2 : 0),
            $node->separator,
            array_map(strval(...), array_keys(array_diff_key($node->kinds, CommonSchema::kindSet($node->kind)))),
        ];
    }

    private static function encode(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof CompositeValue) {
            return ['@composite' => [$value->text, $value->parts]];
        }
        if (is_array($value)) {
            return array_map(self::encode(...), $value);
        }

        throw new \UnexpectedValueException('Atrybutu nie da się zapisać w indeksie.');
    }

    public static function decode(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (count($value) === 1 && isset($value['@composite'])) {
            return new CompositeValue((string) $value['@composite'][0], array_values($value['@composite'][1]));
        }

        return array_map(self::decode(...), $value);
    }
}
