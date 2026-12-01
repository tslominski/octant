<?php

declare(strict_types=1);

namespace Octant;

/**
 * Co `renameSymbol()` robi z odwołaniami możliwymi (dokument 03, rozdział 7.1).
 */
enum Unresolved: string
{
    /** Błąd `ambiguous-reference` z listą miejsc, bez edycji. */
    case Fail = 'fail';
    /** Odwołania możliwe zostają bez zmian. */
    case Skip = 'skip';
    /** Odwołania możliwe są zmieniane. */
    case Rename = 'rename';
}
