<?php

declare(strict_types=1);

namespace App\Domain;

final class Order
{
    /** @var list<array{product: Product, quantity: int}> */
    private array $lines = [];
    private OrderStatus $status = OrderStatus::Draft;

    public function __construct(private int $id, private string $customerEmail)
    {
    }

    public function id(): int
    {
        return $this->id;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function addLine(Product $product, int $quantity, bool $gift, ?string $note, int $discountPercent): void
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Liczba sztuk musi być dodatnia.');
        }
        if ($discountPercent < 0 || $discountPercent > 100) {
            throw new \InvalidArgumentException('Rabat poza zakresem 0–100.');
        }
        if ($gift && $discountPercent > 0) {
            $discountPercent = 0;
        }
        if ($note !== null && strlen($note) > 200) {
            $note = substr($note, 0, 200);
        }
        $this->lines[] = ['product' => $product, 'quantity' => $quantity];
    }

    public function total(): Money
    {
        $total = new Money(0);
        foreach ($this->lines as $line) {
            $total = $total->add($line['product']->price()->multiply($line['quantity']));
        }

        return $total;
    }

    public function pay(): void
    {
        if ($this->status !== OrderStatus::Draft) {
            throw new \LogicException('Zapłacić można tylko zamówienie w stanie draft.');
        }
        $this->status = OrderStatus::Paid;
    }

    public function customerEmail()
    {
        return $this->customerEmail;
    }
}
