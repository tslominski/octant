<?php

declare(strict_types=1);

namespace Octant\Rules;

use Octant\ErrorCode;

/**
 * Kod błędu budowy pliku reguł (dokument 03, rozdział 4.2).
 */
enum RuleErrorCode: string implements ErrorCode
{
    case BadRules = 'bad-rules';
}
