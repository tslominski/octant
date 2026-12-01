<?php

declare(strict_types=1);

namespace Octant\Cli;

use Octant\ErrorCode;

/**
 * Kod błędu wywołania wiersza poleceń (dokument 03, rozdział 6.5).
 */
enum CliErrorCode: string implements ErrorCode
{
    case Usage = 'usage';
}
