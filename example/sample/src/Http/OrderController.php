<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\OrderRepository;
use App\Domain\OrderStatus;

final class OrderController
{
    public function __construct(private OrderRepository $orders)
    {
    }

    public function pay(int $id): string
    {
        $order = $this->orders->find($id);
        if ($order === null) {
            return json_encode(['error' => 'not found']);
        }
        $order->pay();
        $this->orders->save($order);

        return json_encode(['status' => $order->status()->value]);
    }

    public function open(): string
    {
        $ids = [];
        foreach ($this->orders->findByStatus(OrderStatus::Paid) as $order) {
            $ids[] = $order->id();
        }

        return json_encode($ids);
    }
}
