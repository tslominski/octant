<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ProductRepository;
use App\Infrastructure\TextEncoder;

final class ProductController
{
    public function __construct(private ProductRepository $products)
    {
    }

    public function show(int $id): string
    {
        $product = $this->products->find($id);
        if ($product === null) {
            return json_encode(['error' => 'not found']);
        }
        var_dump($product);

        return json_encode([
            'id' => $product->id(),
            'name' => $product->name(),
            'slug' => TextEncoder::slug($product->name()),
        ]);
    }

    public function search(string $query)
    {
        $names = [];
        foreach ($this->products->findByName($query) as $product) {
            $names[] = $product->name();
        }

        return json_encode($names);
    }
}
