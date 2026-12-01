<?php

declare(strict_types=1);

namespace App\Domain;

interface OrderRepository
{
    public function find(int $id): ?Order;

    public function save(Order $order): void;

    /** @return list<Order> */
    public function findByStatus(OrderStatus $status): array;
}
