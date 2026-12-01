<?php

declare(strict_types=1);

namespace App\Infrastructure;

final class Logger
{
    /** @var list<string> */
    private array $lines = [];

    public function info(string $message): void
    {
        $this->lines[] = '[info] ' . $message;
    }

    public function error(string $message): void
    {
        $this->lines[] = '[error] ' . $message;
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->lines;
    }
}
