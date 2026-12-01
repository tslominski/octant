<?php

declare(strict_types=1);

namespace Octant\Rules;

/**
 * Reguła pliku reguł po kontroli budowy.
 */
final readonly class Rule
{
    /**
     * @param ?list<array<string, mixed>> $do      dyrektywy w postaci skróconej; null dla reguły, która tylko raportuje
     * @param ?string                     $message szablon komunikatu; null dla reguły bez raportu
     */
    public function __construct(
        public string $id,
        public string $select,
        public ?array $do,
        public ?string $message,
        public Severity $severity,
    ) {
    }
}
