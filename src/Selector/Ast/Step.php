<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

final readonly class Step
{
    public const ANY_KIND = '*';

    /**
     * @param ?string        $combinator         kombinator przed krokiem; null tylko dla pierwszego kroku
     *                                           argumentu :is(), :not(), :in(), :arg()
     * @param bool           $explicitCombinator fałsz, gdy kombinator pierwszego kroku jest domyślny
     * @param list<Value>    $names
     * @param list<Name>     $flags
     * @param list<Name>     $roles
     * @param list<AttrTest> $attrs
     * @param list<Pseudo>   $pseudos
     * @param bool           $pathSugar          krok zapisany skrótem ścieżki `"…"`
     */
    public function __construct(
        public ?string $combinator,
        public bool $explicitCombinator,
        public string $kind = self::ANY_KIND,
        public array $names = [],
        public array $flags = [],
        public array $roles = [],
        public array $attrs = [],
        public array $pseudos = [],
        public int $pos = 0,
        public bool $pathSugar = false,
    ) {
    }

    /**
     * Kopia ze zmienionymi polami; klucze to nazwy parametrów konstruktora.
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /**
     * @param list<Pseudo> $pseudos
     */
    public function withPseudos(array $pseudos): self
    {
        return new self(
            $this->combinator,
            $this->explicitCombinator,
            $this->kind,
            $this->names,
            $this->flags,
            $this->roles,
            $this->attrs,
            $pseudos,
            $this->pos,
            $this->pathSugar,
        );
    }
}
