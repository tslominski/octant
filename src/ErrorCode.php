<?php

declare(strict_types=1);

namespace Octant;

/**
 * Kod błędu biblioteki. Implementują go enumy kodów: kompilacji selektora, modyfikacji,
 * pliku reguł i wiersza poleceń. Wartość przypadku (`->value`) jest kodem z dokumentów 02 i 03.
 */
interface ErrorCode extends \BackedEnum
{
}
