<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\Money;
use App\Domain\Product;
use App\Domain\ProductRepository;

class PdoProductRepository implements ProductRepository
{
    public function __construct(private \PDO $pdo, private Logger $logger)
    {
    }

    public function find(int $id): ?Product
    {
        $statement = $this->pdo->prepare('SELECT id, name, price FROM product WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new Product((int) $row['id'], $row['name'], new Money((int) $row['price']));
    }

    public function findByName(string $name, int $limit = 20): array
    {
        $statement = $this->pdo->prepare('SELECT id, name, price FROM product WHERE name LIKE ? LIMIT ' . $limit);
        $statement->execute(['%' . $name . '%']);
        $products = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $products[] = new Product((int) $row['id'], $row['name'], new Money((int) $row['price']));
        }

        return $products;
    }

    public function save(Product $product): void
    {
        $this->logger->info('Zapis produktu ' . $product->id());
        $statement = $this->pdo->prepare('REPLACE INTO product (id, name, price) VALUES (?, ?, ?)');
        $statement->execute([$product->id(), $product->name(), $product->price()->amount()]);
    }

    public function remove(int $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM product WHERE id = ?');

        return $statement->execute([$id]);
    }
}
