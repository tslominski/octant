<?php

declare(strict_types=1);

namespace Octant\Schema;

use Octant\Attr;
use Octant\Flag;
use Octant\Role;

/**
 * Słownik wspólny (dokument 02, rozdziały 2.3–2.8). Znany niezależnie od załadowanych wtyczek.
 */
final class CommonSchema
{
    public const TYPE_NUMBER = 'number';
    public const TYPE_SIZE = 'size';
    public const TYPE_DATE = 'date';
    public const TYPE_VERSION = 'version';

    public const KINDS = [
        'dir', 'file', 'namespace', 'import', 'class', 'interface', 'trait', 'enum', 'enum-case',
        'function', 'method', 'closure', 'param', 'property', 'const', 'variable',
        'annotation', 'comment', 'doc', 'type',
        'block', 'if', 'elseif', 'else', 'switch', 'case', 'match', 'for', 'foreach', 'while', 'do',
        'try', 'catch', 'finally', 'return', 'throw', 'break', 'continue', 'yield', 'expression-statement',
        'call', 'arg', 'assign', 'binary', 'unary', 'ternary', 'member', 'index', 'cast',
        'string', 'int', 'float', 'bool', 'null', 'array', 'array-item', 'line',
        'class-like', 'function-like', 'declaration', 'statement', 'loop', 'control', 'expression', 'literal',
    ];

    /** Atrybuty każdego węzła; `name` ma węzeł z nazwą. */
    public const COMMON_ATTRS = ['lines', 'line', 'text', 'lang', 'name'];

    private const CLASS_LIKE_ATTRS = ['fqn', 'namespace', 'extends', 'implements', 'uses', 'modifiers'];
    private const FUNCTION_LIKE_ATTRS = ['fqn', 'visibility', 'returns', 'params', 'modifiers'];

    public const KIND_ATTRS = [
        'dir' => ['path', 'depth'],
        'file' => [
            'ext', 'path', 'dir', 'depth', 'size', 'mtime', 'ctime', 'lang-version', 'lang-version-max', 'encoding',
        ],
        'namespace' => ['fqn'],
        'import' => ['fqn', 'alias'],
        // `refs` mają rodzaje deklaracji symboli (dokument 03, rozdział 7.1); `closure` nie jest symbolem.
        'class' => [...self::CLASS_LIKE_ATTRS, 'refs'],
        'interface' => [...self::CLASS_LIKE_ATTRS, 'refs'],
        'trait' => [...self::CLASS_LIKE_ATTRS, 'refs'],
        'enum' => [...self::CLASS_LIKE_ATTRS, 'type', 'refs'],
        'class-like' => [...self::CLASS_LIKE_ATTRS, 'refs'],
        'function' => [...self::FUNCTION_LIKE_ATTRS, 'refs'],
        'method' => [...self::FUNCTION_LIKE_ATTRS, 'refs'],
        'closure' => self::FUNCTION_LIKE_ATTRS,
        'function-like' => self::FUNCTION_LIKE_ATTRS,
        'param' => ['type', 'default', 'index'],
        'property' => ['type', 'visibility', 'default', 'modifiers', 'refs'],
        'const' => ['type', 'visibility', 'value', 'modifiers', 'refs'],
        'enum-case' => ['value', 'refs'],
        'call' => ['args', 'fqn', 'class'],
        'arg' => ['index'],
        'string' => ['value'],
        'int' => ['value'],
        'float' => ['value'],
        'bool' => ['value'],
        'null' => ['value'],
        'array' => ['value'],
        'literal' => ['value'],
        'binary' => ['op'],
        'unary' => ['op'],
        'assign' => ['op'],
    ];

    /**
     * Rodzaje nadrzędne, których zbiór atrybutów jest sumą atrybutów rodzajów podrzędnych.
     * `class-like`, `function-like` i `literal` mają własne wiersze w KIND_ATTRS.
     */
    private const ATTR_UNION = [
        'declaration' => [
            'class-like', 'function-like', 'namespace', 'import', 'property', 'const', 'enum-case', 'param',
        ],
        'statement' => [
            'if', 'switch', 'loop', 'try', 'return', 'break', 'continue', 'block', 'expression-statement',
            'declaration',
        ],
        'loop' => ['for', 'foreach', 'while', 'do'],
        'control' => ['if', 'switch', 'match', 'loop', 'try'],
        'expression' => [
            'call', 'assign', 'binary', 'unary', 'ternary', 'match', 'variable', 'member', 'index', 'literal',
            'cast', 'closure', 'throw', 'yield',
        ],
    ];

    public const ATTR_TYPES = [
        'lines' => self::TYPE_NUMBER,
        'line' => self::TYPE_NUMBER,
        'depth' => self::TYPE_NUMBER,
        'params' => self::TYPE_NUMBER,
        'index' => self::TYPE_NUMBER,
        'args' => self::TYPE_NUMBER,
        'refs' => self::TYPE_NUMBER,
        'size' => self::TYPE_SIZE,
        'mtime' => self::TYPE_DATE,
        'ctime' => self::TYPE_DATE,
        'lang-version' => self::TYPE_VERSION,
        'lang-version-max' => self::TYPE_VERSION,
    ];

    /** Hierarchia rodzajów (dokument 02, rozdział 2.3): rodzaj nadrzędny → rodzaje podrzędne. */
    public const CHILD_KINDS = [
        'class-like' => ['class', 'interface', 'trait', 'enum'],
        'function-like' => ['function', 'method', 'closure'],
        'declaration' => [
            'class-like', 'function-like', 'namespace', 'import', 'property', 'const', 'enum-case', 'param',
        ],
        'statement' => [
            'if', 'switch', 'loop', 'try', 'return', 'break', 'continue', 'block', 'expression-statement',
            'function', 'class-like', 'namespace',
        ],
        'loop' => ['for', 'foreach', 'while', 'do'],
        'control' => ['if', 'switch', 'match', 'loop', 'try'],
        'expression' => [
            'call', 'assign', 'binary', 'unary', 'ternary', 'match', 'variable', 'member', 'index', 'literal',
            'cast', 'closure', 'throw', 'yield',
        ],
        'literal' => ['string', 'int', 'float', 'bool', 'null', 'array'],
        'comment' => ['doc'],
    ];

    /** Rodzaje graniczne dla kombinatora `/` (dokument 02, rozdział 3.5). */
    public const BOUNDARY_KINDS = ['dir', 'class-like', 'function-like'];

    /** @var array<string, array<string, true>> */
    private static array $kindSets = [];

    /**
     * Rodzaj razem ze wszystkimi rodzajami nadrzędnymi.
     *
     * @return array<string, true>
     */
    public static function kindSet(string $kind): array
    {
        if (isset(self::$kindSets[$kind])) {
            return self::$kindSets[$kind];
        }
        $set = [$kind => true];
        foreach (self::CHILD_KINDS as $parent => $children) {
            if (in_array($kind, $children, true)) {
                $set += self::kindSet($parent);
            }
        }

        return self::$kindSets[$kind] = $set;
    }

    /**
     * Flagi słownika wspólnego; źródłem jest enum `Octant\Flag`.
     *
     * @return list<string>
     */
    public static function flags(): array
    {
        static $all = null;

        return $all ??= Flag::values();
    }

    /**
     * Role słownika wspólnego; źródłem jest enum `Octant\Role`.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        static $all = null;

        return $all ??= Role::values();
    }

    /**
     * Atrybuty słownika wspólnego; źródłem jest enum `Octant\Attr`.
     *
     * @return list<string>
     */
    public static function attrs(): array
    {
        static $all = null;

        return $all ??= Attr::values();
    }

    /**
     * @return list<string>
     */
    public static function attrsOfKind(string $kind): array
    {
        $attrs = self::COMMON_ATTRS;
        if (isset(self::ATTR_UNION[$kind])) {
            foreach (self::ATTR_UNION[$kind] as $child) {
                $attrs = array_merge($attrs, self::attrsOfKind($child));
            }

            return array_values(array_unique($attrs));
        }

        return array_values(array_unique(array_merge($attrs, self::KIND_ATTRS[$kind] ?? [])));
    }
}
