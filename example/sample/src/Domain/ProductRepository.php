<?php

declare(strict_types=1);

namespace App\Domain;

interface ProductRepository
{
    public function find(int $id): ?Product;

    /** @return list<Product> */
    public function findByName(string $name, int $limit = 20): array;

    public function save(Product $product): void;

    public function remove(int $id): bool;
}
