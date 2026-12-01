<?php

declare(strict_types=1);

namespace Octant\Selector;

/**
 * Pseudoklasy wbudowane oraz zarejestrowane przez użytkownika i wtyczki (dokument 03, rozdział 6.4).
 */
final class PseudoRegistry
{
    /** @var array<string, PseudoDecl> */
    private array $decls;

    public function __construct()
    {
        $this->decls = [
            'is' => new PseudoDecl([PseudoDecl::SELECTORS]),
            'not' => new PseudoDecl([PseudoDecl::SELECTORS]),
            'has' => new PseudoDecl([PseudoDecl::RELATIVE]),
            'in' => new PseudoDecl([PseudoDecl::SELECTORS]),
            'nth' => new PseudoDecl([PseudoDecl::INT]),
            'first' => new PseudoDecl(),
            'last' => new PseudoDecl(),
            'empty' => new PseudoDecl(),
            'as' => new PseudoDecl([PseudoDecl::STRING]),
            'contains' => new PseudoDecl([PseudoDecl::STRING]),
            'matches' => new PseudoDecl([PseudoDecl::REGEX]),
            'line' => new PseudoDecl([PseudoDecl::LINE_NUMBER]),
            'lines' => new PseudoDecl([PseudoDecl::RANGE]),
            'lang' => new PseudoDecl([PseudoDecl::LANG]),
            'path' => new PseudoDecl([PseudoDecl::PATTERN]),
            'extends' => new PseudoDecl([PseudoDecl::PATTERN]),
            'implements' => new PseudoDecl([PseudoDecl::PATTERN]),
            'uses' => new PseudoDecl([PseudoDecl::PATTERN]),
            'calls' => new PseudoDecl([PseudoDecl::PATTERN]),
            'arg' => new PseudoDecl([PseudoDecl::INT, PseudoDecl::SELECTORS]),
            // Poziom S2 (dokument 03, rozdział 7.1).
            'subtype-of' => new PseudoDecl([PseudoDecl::PATTERN]),
            'referenced' => new PseudoDecl(),
            'unused' => new PseudoDecl(),
        ];
    }

    public function get(string $name): ?PseudoDecl
    {
        return $this->decls[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->decls);
    }

    /**
     * @param list<string> $types typy z PseudoDecl::USER_TYPES
     */
    public function with(string $name, array $types, int $optional = 0): self
    {
        foreach ($types as $type) {
            if (!in_array($type, PseudoDecl::USER_TYPES, true)) {
                throw new \InvalidArgumentException(sprintf(
                    'Typ argumentu "%s" pseudoklasy ":%s" jest niedozwolony; dozwolone: %s.',
                    $type,
                    $name,
                    implode(', ', PseudoDecl::USER_TYPES),
                ));
            }
        }
        if ($optional < 0 || $optional > count($types)) {
            throw new \InvalidArgumentException(sprintf(
                'Pseudoklasa ":%s" ma %d argumentów, a zadeklarowano %d opcjonalnych.',
                $name,
                count($types),
                $optional,
            ));
        }
        $copy = clone $this;
        $copy->decls[$name] = new PseudoDecl(array_values($types), $optional);

        return $copy;
    }
}
