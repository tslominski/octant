<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Unresolved;

/**
 * Dyrektywa modyfikacji jako dane (dokument 03, rozdziały 4.1 i 4.2).
 */
final readonly class Directive
{
    private const WITH_TEXT = [
        Op::Rename, Op::AddFlag, Op::RemoveFlag, Op::ToggleFlag, Op::ReplaceWith,
        Op::Before, Op::After, Op::Prepend, Op::Append, Op::Wrap, Op::Text,
    ];

    /**
     * @param mixed   $value tekst, szablon, nazwa flagi, wartość atrybutu (null usuwa), węzeł natywny albo funkcja
     * @param ?string $key   nazwa atrybutu dla `attr`; wartość `unresolved` dla `renameSymbol`; alias dla `addImport`
     * @param ?string $role  rola listy dla `prepend` i `append`
     */
    public function __construct(
        public Op $op,
        public mixed $value = null,
        public ?string $key = null,
        public ?string $role = null,
    ) {
    }

    /**
     * Postać z pliku reguł (`['attr' => ['type' => 'float']]`, `['remove' => true]`) albo postać
     * z polem `op` (`['op' => 'attr', 'key' => 'type', 'value' => 'float']`).
     *
     * @param array<string, mixed> $data
     *
     * @return list<self>
     */
    public static function fromArray(array $data): array
    {
        if (isset($data['op'])) {
            $op = self::op($data['op']);
            if ($op === Op::RenameSymbol) {
                return [new self($op, $data['name'] ?? $data['value'] ?? null, self::unresolved($data['unresolved'] ?? null))];
            }
            if ($op === Op::AddImport) {
                return [new self($op, $data['fqn'] ?? $data['value'] ?? null, isset($data['alias']) ? (string) $data['alias'] : null)];
            }

            return [new self($op, $data['value'] ?? $data['text'] ?? null, isset($data['key']) ? self::name($data['key']) : null, isset($data['role']) ? self::name($data['role']) : null)];
        }
        $out = [];
        foreach ($data as $name => $argument) {
            $op = self::op($name);
            if ($op === Op::RenameSymbol) {
                $out[] = is_array($argument)
                    ? new self($op, $argument['name'] ?? null, self::unresolved($argument['unresolved'] ?? null))
                    : new self($op, $argument, self::unresolved(null));
            } elseif ($op === Op::AddImport) {
                $out[] = is_array($argument)
                    ? new self($op, $argument['fqn'] ?? null, isset($argument['alias']) ? (string) $argument['alias'] : null)
                    : new self($op, $argument);
            } elseif ($op === Op::Attr) {
                if (!is_array($argument)) {
                    throw new \InvalidArgumentException('Dyrektywa "attr" wymaga mapy atrybut → wartość.');
                }
                foreach ($argument as $key => $value) {
                    $out[] = new self($op, $value, (string) $key);
                }
            } elseif (($op === Op::Prepend || $op === Op::Append) && is_array($argument)) {
                $out[] = new self($op, $argument['text'] ?? null, null, isset($argument['role']) ? self::name($argument['role']) : null);
            } elseif (in_array($op, self::WITH_TEXT, true)) {
                $out[] = new self($op, $argument instanceof \BackedEnum ? $argument->value : $argument);
            } else {
                $out[] = new self($op);
            }
        }

        return $out;
    }

    private static function op(mixed $op): Op
    {
        if ($op instanceof Op) {
            return $op;
        }

        return Op::tryFrom((string) $op) ?? throw new \InvalidArgumentException(sprintf('Nieznana dyrektywa "%s".', (string) $op));
    }

    /** Wartość parametru `unresolved` dyrektywy `renameSymbol`; trafia do pola `key`. */
    private static function unresolved(mixed $mode): string
    {
        if ($mode === null) {
            return Unresolved::Fail->value;
        }
        if ($mode instanceof Unresolved) {
            return $mode->value;
        }

        return Unresolved::tryFrom((string) $mode)?->value
            ?? throw new \InvalidArgumentException(sprintf('Nieznana wartość unresolved "%s"; dozwolone: fail, skip, rename.', (string) $mode));
    }

    private static function name(mixed $name): string
    {
        return $name instanceof \BackedEnum ? (string) $name->value : (string) $name;
    }
}
