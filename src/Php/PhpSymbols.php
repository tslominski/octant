<?php

declare(strict_types=1);

namespace Octant\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Symbole i odwołania jednego pliku PHP dla poziomu S2 (dokument 03, rozdział 7.1).
 * Wejściem jest drzewo po `NameResolver` z `replaceNodes: false`.
 *
 * Klucze: typ `c:` + nazwa pełna małymi literami (klasa anonimowa: `anon:` + ścieżka + pozycja),
 * funkcja `f:` + nazwa pełna małymi literami, stała poza klasą `k:` + nazwa pełna,
 * składowa `m:`/`p:`/`cc:` + klucz typu + `::` + nazwa w postaci porównywanej.
 *
 * @internal
 */
final class PhpSymbols
{
    /** @var list<array<string, mixed>> */
    private array $types = [];
    /** @var list<array<string, mixed>> */
    private array $symbols = [];
    /** @var list<array<string, mixed>> */
    private array $refs = [];
    /** @var list<array<string, mixed>> */
    private array $imports = [];
    /** @var array<string, array<string, mixed>> typy pliku według klucza */
    private array $local = [];

    private function __construct(
        private readonly string $path,
        private readonly string $source,
    ) {
    }

    /**
     * @param list<Node> $statements
     *
     * @return array<string, mixed>
     */
    public static function of(string $path, string $source, array $statements): array
    {
        $self = new self($path, $source);
        $self->declare($statements, null);
        $self->collect($statements, null);

        return ['types' => $self->types, 'symbols' => $self->symbols, 'refs' => $self->refs, 'imports' => $self->imports];
    }

    public static function lower(string $name): string
    {
        return strtolower($name);
    }

    public static function lookup(?string $member, string $kind, string $name): string
    {
        // PHP porównuje bez wielkości liter nazwy klas, funkcji i metod; właściwości i stałe dokładnie.
        return $member === 'method' || ($member === null && $kind !== 'const') ? self::lower($name) : $name;
    }

    private static function nameOf(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return ltrim(($resolved instanceof Name ? $resolved : $name)->toString(), '\\');
    }

    /**
     * @return array{string, string} klucz typu i nazwa pełna
     */
    private static function typeRef(Name $name): array
    {
        $full = self::nameOf($name);

        return ['c:' . self::lower($full), $full];
    }

    /**
     * @return list<Node>
     */
    private static function children(Node $node): array
    {
        $out = [];
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->$name;
            if ($value instanceof Node) {
                $out[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $out[] = $item;
                    }
                }
            }
        }

        return $out;
    }

    private function typeKey(Stmt\ClassLike $node): string
    {
        return $node->name === null || $node->namespacedName === null
            ? 'anon:' . $this->path . ':' . $node->getStartFilePos()
            : 'c:' . self::lower($node->namespacedName->toString());
    }

    /**
     * @param list<Node>|Node $node
     */
    private function declare(array|Node $node, ?string $type): void
    {
        if (is_array($node)) {
            foreach ($node as $item) {
                $this->declare($item, $type);
            }

            return;
        }
        if ($node instanceof Stmt\ClassLike) {
            $this->declareType($node);

            return;
        }
        if ($node instanceof Stmt\Function_ && $node->namespacedName !== null) {
            $full = $node->namespacedName->toString();
            $this->symbol('f:' . self::lower($full), 'function', null, $node->name->toString(), self::lower($full), null, $node->name, false, $node->getStartFilePos());
        }
        if ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $const) {
                $full = $const->namespacedName?->toString() ?? $const->name->toString();
                $this->symbol('k:' . $full, 'const', null, $const->name->toString(), $full, null, $const->name, false, $const->getStartFilePos());
            }
        }
        foreach (self::children($node) as $child) {
            $this->declare($child, $type);
        }
    }

    private function declareType(Stmt\ClassLike $node): void
    {
        $kind = match (true) {
            $node instanceof Stmt\Interface_ => 'interface',
            $node instanceof Stmt\Trait_ => 'trait',
            $node instanceof Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $key = $this->typeKey($node);
        $anonymous = str_starts_with($key, 'anon:');
        $extends = [];
        $implements = [];
        if ($node instanceof Stmt\Class_) {
            if ($node->extends !== null) {
                $extends[] = self::typeRef($node->extends);
            }
            $implements = array_map(self::typeRef(...), $node->implements);
        } elseif ($node instanceof Stmt\Interface_) {
            $extends = array_map(self::typeRef(...), $node->extends);
        } elseif ($node instanceof Stmt\Enum_) {
            $implements = array_map(self::typeRef(...), $node->implements);
        }
        $traits = [];
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = self::typeRef($trait);
            }
        }
        $row = [
            'key' => $key, 'name' => $anonymous ? null : $node->namespacedName?->toString(), 'kind' => $kind, 'anon' => $anonymous,
            'extends' => $extends, 'implements' => $implements, 'traits' => $traits, 'start' => $node->getStartFilePos(),
        ];
        $this->types[] = $row;
        $this->local[$key] = $row;
        if (!$anonymous && $node->name !== null) {
            $full = (string) $row['name'];
            $this->symbol($key, $kind, null, $node->name->toString(), self::lower($full), null, $node->name, false, $node->getStartFilePos());
        }
        foreach ($node->stmts as $statement) {
            $this->member($statement, $key, $anonymous);
        }
        foreach (self::children($node) as $child) {
            $this->declare($child, $key);
        }
    }

    private function member(Node $statement, string $type, bool $hidden): void
    {
        if ($statement instanceof Stmt\ClassMethod) {
            $name = $statement->name->toString();
            $this->symbol('m:' . $type . '::' . self::lower($name), 'method', 'method', $name, null, $type, $statement->name, false, $statement->getStartFilePos(), $hidden, $statement->isPrivate());
            if (self::lower($name) === '__construct') {
                foreach ($statement->params as $param) {
                    if ($param->flags !== 0 && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        // Parametr promowany deklaruje właściwość, ale jego węzeł nie jest deklaracją symbolu.
                        $this->symbol('p:' . $type . '::' . $param->var->name, 'property', 'property', $param->var->name, null, $type, $param->var, true, null, true);
                    }
                }
            }
        } elseif ($statement instanceof Stmt\Property) {
            foreach ($statement->props as $property) {
                $name = $property->name->toString();
                $this->symbol('p:' . $type . '::' . $name, 'property', 'property', $name, null, $type, $property->name, true, $property->getStartFilePos(), $hidden);
            }
        } elseif ($statement instanceof Stmt\ClassConst) {
            foreach ($statement->consts as $const) {
                $name = $const->name->toString();
                $this->symbol('cc:' . $type . '::' . $name, 'const', 'const', $name, null, $type, $const->name, false, $const->getStartFilePos(), $hidden);
            }
        } elseif ($statement instanceof Stmt\EnumCase) {
            $name = $statement->name->toString();
            $this->symbol('cc:' . $type . '::' . $name, 'enum-case', 'const', $name, null, $type, $statement->name, false, $statement->getStartFilePos(), $hidden);
        }
    }

    private function symbol(string $key, string $kind, ?string $member, string $name, ?string $full, ?string $type, Node $nameNode, bool $dollar, ?int $start, bool $hidden = false, bool $private = false): void
    {
        $this->symbols[] = [
            'key' => $key, 'kind' => $kind, 'member' => $member, 'name' => $name, 'lookup' => self::lookup($member, $kind, $name), 'full' => $full,
            'type' => $type, 's' => $nameNode->getStartFilePos(), 'e' => $nameNode->getEndFilePos() + 1, 'dollar' => $dollar,
            'private' => $private, 'magic' => $member === 'method' && str_starts_with($name, '__'), 'hidden' => $hidden, 'start' => $start,
        ];
    }

    /**
     * @param list<Node>|Node $node
     */
    private function collect(array|Node $node, ?string $type): void
    {
        if (is_array($node)) {
            foreach ($node as $item) {
                $this->collect($item, $type);
            }

            return;
        }
        if ($node instanceof Stmt\ClassLike) {
            $type = $this->typeKey($node);
            if ($node instanceof Stmt\Class_) {
                if ($node->extends !== null) {
                    $this->typeUse($node->extends);
                }
                foreach ($node->implements as $name) {
                    $this->typeUse($name);
                }
            } elseif ($node instanceof Stmt\Interface_) {
                foreach ($node->extends as $name) {
                    $this->typeUse($name);
                }
            } elseif ($node instanceof Stmt\Enum_) {
                foreach ($node->implements as $name) {
                    $this->typeUse($name);
                }
            }
        }
        if ($node instanceof Stmt\TraitUse) {
            foreach ($node->traits as $trait) {
                $this->typeUse($trait);
            }
        }
        if ($node instanceof Stmt\Use_) {
            foreach ($node->uses as $use) {
                $this->import($use, $use->type !== Stmt\Use_::TYPE_UNKNOWN ? $use->type : $node->type, $use->name->toString());
            }

            return;
        }
        if ($node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                $this->import($use, $use->type !== Stmt\Use_::TYPE_UNKNOWN ? $use->type : $node->type, $node->prefix->toString() . '\\' . $use->name->toString());
            }

            return;
        }
        if ($node instanceof Node\Attribute) {
            $this->typeUse($node->name);
        }
        if (($node instanceof Expr\New_ || $node instanceof Expr\Instanceof_) && $node->class instanceof Name) {
            $this->typeUse($node->class);
        }
        if ($node instanceof Stmt\Catch_) {
            foreach ($node->types as $name) {
                $this->typeUse($name);
            }
        }
        if ($node instanceof Node\Param || $node instanceof Stmt\Property || $node instanceof Stmt\ClassConst) {
            $this->typeHint($node->type);
        }
        if ($node instanceof Node\FunctionLike) {
            $this->typeHint($node->getReturnType());
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            $this->free($node->name, 'f');
        }
        if ($node instanceof Expr\ConstFetch && !in_array(self::lower($node->name->toString()), ['true', 'false', 'null'], true)) {
            $this->free($node->name, 'k');
        }
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Identifier) {
            $this->instanceMember('method', $node->name, $node->var, $type);
        }
        if (($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) && $node->name instanceof Identifier) {
            $this->instanceMember('property', $node->name, $node->var, $type);
        }
        if ($node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch || $node instanceof Expr\ClassConstFetch) {
            $this->staticMember($node, $type);
        }
        if ($node instanceof Node\Scalar\String_) {
            $this->stringRef($node);
        }
        if ($node instanceof Expr\Array_ && count($node->items) === 2) {
            [$first, $second] = $node->items;
            if ($first instanceof Node\ArrayItem && $second instanceof Node\ArrayItem && $first->key === null && $second->key === null
                && !$first->unpack && !$second->unpack && $second->value instanceof Node\Scalar\String_
                && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $second->value->value) === 1) {
                $name = $second->value->value;
                $this->possible('method', $name, $this->stringTail($second->value, $name), false);
            }
        }
        foreach (self::children($node) as $child) {
            $this->collect($child, $type);
        }
    }

    /**
     * @return array{int, int} zakres ostatniego segmentu nazwy
     */
    private static function lastSegment(Name $name): array
    {
        $end = $name->getEndFilePos() + 1;

        return [$end - strlen($name->getLast()), $end];
    }

    private function typeUse(Name $name): void
    {
        if ($name->isSpecialClassName()) {
            return;
        }
        [$start, $end] = self::lastSegment($name);
        $this->refs[] = ['k' => 't', 'target' => 'c:' . self::lower(self::nameOf($name)), 's' => $start, 'e' => $end, 'dollar' => false, 'w' => self::lower($name->getLast())];
    }

    private function typeHint(?Node $type): void
    {
        if ($type instanceof Name) {
            $this->typeUse($type);
        } elseif ($type instanceof Node\NullableType) {
            $this->typeHint($type->type);
        } elseif ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $part) {
                $this->typeHint($part);
            }
        }
    }

    /**
     * Wywołanie funkcji albo odczyt stałej poza klasą. Nazwa bez kwalifikacji w przestrzeni nazw
     * ma dwóch kandydatów; którego wybrać, rozstrzyga tablica symboli.
     */
    private function free(Name $name, string $space): void
    {
        $fold = static fn (string $full): string => $space === 'f' ? self::lower($full) : $full;
        [$start, $end] = self::lastSegment($name);
        $resolved = $name->getAttribute('resolvedName');
        $first = null;
        if ($resolved instanceof Name || $name->isFullyQualified()) {
            $second = $space . ':' . $fold(ltrim(($resolved instanceof Name ? $resolved : $name)->toString(), '\\'));
        } else {
            $namespaced = $name->getAttribute('namespacedName');
            $second = $space . ':' . $fold($name->toString());
            if ($namespaced instanceof Name) {
                $first = $space . ':' . $fold($namespaced->toString());
            }
        }
        $this->refs[] = [
            'k' => 'f', 'first' => $first, 'second' => $second, 's' => $start, 'e' => $end, 'dollar' => false,
            'w' => self::lookup(null, $space === 'f' ? 'function' : 'const', $name->getLast()),
        ];
    }

    private function instanceMember(string $member, Identifier $name, Node $receiver, ?string $type): void
    {
        $range = [$name->getStartFilePos(), $name->getEndFilePos() + 1];
        if ($receiver instanceof Expr\Variable && $receiver->name === 'this' && $type !== null) {
            $this->refs[] = ['k' => 'm', 'member' => $member, 'lookup' => self::lookup($member, $member, $name->toString()), 'type' => $type, 'late' => true, 's' => $range[0], 'e' => $range[1], 'dollar' => false];

            return;
        }
        $this->possible($member, $name->toString(), $range, false);
    }

    private function staticMember(Expr\StaticCall|Expr\StaticPropertyFetch|Expr\ClassConstFetch $node, ?string $type): void
    {
        $classKeyword = $node instanceof Expr\ClassConstFetch && $node->name instanceof Identifier && self::lower($node->name->toString()) === 'class';
        $target = null;
        $late = false;
        $known = false;
        if ($node->class instanceof Name) {
            $known = true;
            $special = self::lower($node->class->toString());
            if ($special === 'self' || $special === 'static') {
                $target = $type;
                $late = $special === 'static';
            } elseif ($special === 'parent') {
                $target = $type !== null ? ($this->local[$type]['extends'][0][0] ?? null) : null;
            } else {
                $this->typeUse($node->class);
                $target = 'c:' . self::lower(self::nameOf($node->class));
            }
        }
        if ($classKeyword || !($node->name instanceof Identifier || $node->name instanceof Node\VarLikeIdentifier)) {
            return;
        }
        $member = $node instanceof Expr\StaticCall ? 'method' : ($node instanceof Expr\StaticPropertyFetch ? 'property' : 'const');
        $name = $node->name->toString();
        $range = [$node->name->getStartFilePos(), $node->name->getEndFilePos() + 1];
        $dollar = $member === 'property';
        if (!$known) {
            $this->possible($member, $name, $range, $dollar);

            return;
        }
        if ($target === null) {
            return;
        }
        $this->refs[] = ['k' => 'm', 'member' => $member, 'lookup' => self::lookup($member, $member, $name), 'type' => $target, 'late' => $late, 's' => $range[0], 'e' => $range[1], 'dollar' => $dollar];
        if ($member === 'method' && in_array(self::lower($name), ['cases', 'from', 'tryfrom'], true)) {
            $this->refs[] = ['k' => 'e', 'type' => $target, 's' => -1, 'e' => -1, 'dollar' => false];
        }
    }

    /**
     * @param ?array{int, int} $range
     */
    private function possible(string $member, string $name, ?array $range, bool $dollar, ?string $written = null): void
    {
        $this->refs[] = [
            'k' => 'p', 'member' => $member, 'lookup' => $member === 'function' ? self::lower($name) : self::lookup($member, $member, $name),
            's' => $range[0] ?? -1, 'e' => $range[1] ?? -1, 'dollar' => $dollar,
            'w' => $written ?? self::lookup($member === 'function' ? null : $member, $member, $name),
        ];
    }

    /**
     * Zakres końcówki napisu w źródle, przed zamykającym cudzysłowem, albo null, gdy źródło jej tam nie ma.
     *
     * @return ?array{int, int}
     */
    private function stringTail(Node\Scalar\String_ $node, string $tail): ?array
    {
        $end = $node->getEndFilePos();
        $start = $end - strlen($tail);
        if ($start <= $node->getStartFilePos() || substr($this->source, $start, strlen($tail)) !== $tail) {
            return null;
        }

        return [$start, $end];
    }

    private function stringRef(Node\Scalar\String_ $node): void
    {
        $value = $node->value;
        $name = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
        if (preg_match('/^\\\\?' . $name . '(?:\\\\' . $name . ')*::(' . $name . ')$/', $value, $m) === 1) {
            $this->possible('method', $m[1], $this->stringTail($node, $m[1]), false);

            return;
        }
        if (preg_match('/^\\\\?' . $name . '(?:\\\\' . $name . ')*$/', $value) === 1) {
            $full = ltrim($value, '\\');
            $position = strrpos($full, '\\');
            $last = $position === false ? $full : substr($full, $position + 1);
            $this->possible('function', $full, $this->stringTail($node, $last), false, self::lower($last));
        }
    }

    private function import(Node\UseItem $use, int $type, string $full): void
    {
        $space = match ($type) {
            Stmt\Use_::TYPE_FUNCTION => 'f',
            Stmt\Use_::TYPE_CONSTANT => 'k',
            default => 'c',
        };
        [$start, $end] = self::lastSegment($use->name);
        $this->imports[] = [
            'target' => $space . ':' . ($space === 'k' ? $full : self::lower($full)), 's' => $start, 'e' => $end,
            'w' => $space === 'k' ? $use->name->getLast() : self::lower($use->name->getLast()),
        ];
    }
}
