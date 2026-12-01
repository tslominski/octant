<?php

declare(strict_types=1);

namespace Octant\Rules;

use Octant\ErrorCode;

/**
 * Błąd pliku reguł (dokument 03, rozdział 4.2): budowy (`bad-rules`), selektora reguły (kod błędu
 * kompilacji) albo wykonania reguły (kod błędu modyfikacji).
 */
final class RuleError extends \RuntimeException
{
    /**
     * @param ErrorCode $errorCode `RuleErrorCode`, `SelectorErrorCode` albo `EditErrorCode`
     * @param ?string   $rule `id` reguły; null, gdy błędu nie da się przypisać regule
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly ?string $rule = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($rule === null ? $message : sprintf('reguła "%s": %s', $rule, $message), 0, $previous);
    }
}
