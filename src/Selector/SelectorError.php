<?php

declare(strict_types=1);

namespace Octant\Selector;

/**
 * Błąd kompilacji selektora (dokument 02, rozdział 8).
 */
final class SelectorError extends \InvalidArgumentException
{
    /**
     * @param SelectorErrorCode $errorCode kod błędu; napis kodu daje `->value`
     * @param int    $column    numer punktu kodowego od 1, liczony od początku tekstu selektora
     * @param string $detail    komunikat bez kolumny
     */
    public function __construct(
        public readonly SelectorErrorCode $errorCode,
        public readonly int $column,
        public readonly string $detail,
    ) {
        parent::__construct(sprintf('%s (kolumna %d)', $detail, $column));
    }
}
