<?php

declare(strict_types=1);

namespace Octant\Semantic;

/**
 * Odmowa `renameSymbol()` z kodem z dokumentu 03, rozdział 7.1; obszar roboczy zamienia ją na `EditError`.
 *
 * @internal
 */
final class RenameFailure extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
