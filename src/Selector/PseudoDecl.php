<?php

declare(strict_types=1);

namespace Octant\Selector;

/**
 * Deklaracja pseudoklasy: typy argumentów (dokument 02, rozdział 3.6).
 */
final readonly class PseudoDecl
{
    /** Lista selektorów w :is(), :not(), :in(), :arg(); bez kombinatora początkowego. */
    public const SELECTORS = 'sel';
    /** Lista selektorów względnych w :has(). */
    public const RELATIVE = 'rel';
    public const STRING = 'string';
    public const REGEX = 'regex';
    public const PATTERN = 'pattern';
    public const INT = 'int';
    public const LINE_NUMBER = 'lineno';
    public const RANGE = 'range';
    public const LANG = 'lang';
    public const RAW = 'raw';

    public const USER_TYPES = [self::RAW, self::STRING, self::REGEX, self::PATTERN];

    /**
     * @param list<string> $types    typy kolejnych argumentów
     * @param int          $optional liczba argumentów opcjonalnych, liczona od końca listy
     */
    public function __construct(
        public array $types = [],
        public int $optional = 0,
    ) {
    }

    public function typeAt(int $index): string
    {
        return $this->types[$index] ?? self::RAW;
    }

    public function acceptsCount(int $count): bool
    {
        return $count >= count($this->types) - $this->optional && $count <= count($this->types);
    }
}
