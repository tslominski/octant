<?php

declare(strict_types=1);

namespace Octant\Cli;

/**
 * Błąd wywołania: nieznane polecenie albo opcja, brak argumentu, ścieżka, która nie istnieje.
 */
final class UsageError extends \RuntimeException
{
    public readonly CliErrorCode $errorCode;

    public function __construct(string $message)
    {
        $this->errorCode = CliErrorCode::Usage;
        parent::__construct($message);
    }
}
