<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Błąd modyfikacji (dokument 03, rozdział 5.4).
 */
final class EditError extends \RuntimeException
{
    /**
     * @param EditErrorCode  $errorCode kod błędu; napis kodu daje `->value`
     * @param ?string        $path      plik, którego dotyczy błąd
     * @param list<TextEdit> $edits     edycje pliku, gdy błąd zgłasza zatwierdzenie
     */
    public function __construct(
        public readonly EditErrorCode $errorCode,
        string $message,
        public readonly ?string $path = null,
        public readonly array $edits = [],
    ) {
        parent::__construct($path === null ? $message : sprintf('%s: %s', $path, $message));
    }
}
