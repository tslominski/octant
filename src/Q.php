<?php

declare(strict_types=1);

namespace Octant;

use Octant\Selector\Ast\SelectorList;

/**
 * Selektor budowany bez obszaru roboczego (dokument 03, rozdział 3.3): `Q::class('*Factory')->is('final')`.
 * Nie ma kombinatora początkowego; nadaje go metoda, która obiekt przyjmuje. Każda metoda wariantu
 * funkcyjnego jest dostępna statycznie (pierwszy krok) i na obiekcie (dalsze kroki i kwalifikatory).
 *
 * @method static self kind(string $kind, ?string $name = null)
 * @method static self named(string $pattern)
 * @method static self is(string ...$flags)
 * @method static self where(string $key, ?string $operator = null, string|int|float|null $value = null)
 */
final class Q implements \Stringable
{
    private function __construct(
        private readonly QChain $chain,
    ) {
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public static function __callStatic(string $method, array $arguments): self
    {
        return new self((new QChain())->$method(...$arguments));
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        return new self($this->chain->$method(...$arguments));
    }

    public function toList(): SelectorList
    {
        return $this->chain->toList();
    }

    public function __toString(): string
    {
        return (string) $this->toList();
    }
}
