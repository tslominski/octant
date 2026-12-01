<?php

declare(strict_types=1);

namespace Octant\Rules;

/**
 * Waga wpisu raportu pliku reguł (dokument 03, rozdział 4.2).
 */
enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Info = 'info';

    public const DEFAULT = self::Warning;
}
