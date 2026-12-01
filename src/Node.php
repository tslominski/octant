<?php

declare(strict_types=1);

namespace Octant;

/**
 * Jednolity widok węzła drzewa obszaru roboczego (dokument 03, rozdział 6.2).
 */
interface Node
{
    /** Rodzaj ze schematu, także gdy selektor użył rodzaju natywnego. */
    public function kind(): string;

    public function name(): ?string;

    /** @return list<string> */
    public function flags(): array;

    /** Skalar, lista, CompositeValue albo null, gdy węzeł nie ma atrybutu. */
    public function attr(Attr|string $key): mixed;

    public function role(): ?string;

    public function range(): Range;

    public function parent(): ?Node;

    /** @return list<Node> dzieci wszystkich ról w kolejności źródła */
    public function children(): array;

    public function child(Role|string $role, int $index = 0): ?Node;

    public function text(): string;

    public function native(): mixed;
}
