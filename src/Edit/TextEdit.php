<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Edycja tekstowa: zakres półotwarty w bajtach i nowy tekst (dokument 03, rozdział 5.1).
 * Wstawienie ma zakres pusty, usunięcie pusty tekst.
 */
final readonly class TextEdit
{
    /**
     * @param int $order kolejność dodania do zbioru zmian; rozstrzyga kolejność wstawień w jednym punkcie
     * @param int $rank  pierwszeństwo wstawienia w jednym punkcie przed kolejnością dodania; mniejsza wartość stoi wcześniej
     * @param bool $once wstawienie idempotentne: identyczne wstawienia w jednym punkcie liczą się jako jedno (import)
     */
    public function __construct(
        public string $file,
        public int $start,
        public int $end,
        public string $text,
        public int $order = 0,
        public int $rank = 0,
        public bool $once = false,
    ) {
        if ($start < 0 || $end < $start) {
            throw new \InvalidArgumentException(sprintf('Niepoprawny zakres edycji [%d, %d).', $start, $end));
        }
    }

    public function isInsertion(): bool
    {
        return $this->start === $this->end;
    }

    public function isRemoval(): bool
    {
        return $this->text === '' && $this->start < $this->end;
    }

    public function with(string $text, int $order): self
    {
        return new self($this->file, $this->start, $this->end, $text, $order, $this->rank, $this->once);
    }

    /**
     * @return array{file: string, start: int, end: int, text: string}
     */
    public function toArray(): array
    {
        return ['file' => $this->file, 'start' => $this->start, 'end' => $this->end, 'text' => $this->text];
    }
}
