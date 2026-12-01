<?php

namespace App\Models;

trait Timestamps
{
    public ?int $createdAt = null;

    public function touch(): void
    {
        $this->createdAt = time();
    }
}
