<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Operacja dyrektywy modyfikacji (dokument 03, rozdział 4.1). Wartość przypadku jest nazwą
 * operacji w postaci danych: `apply([['op' => 'attr', …]])` i plik reguł.
 */
enum Op: string
{
    case Rename = 'rename';
    case Attr = 'attr';
    case AddFlag = 'addFlag';
    case RemoveFlag = 'removeFlag';
    case ToggleFlag = 'toggleFlag';
    case ReplaceWith = 'replaceWith';
    case Remove = 'remove';
    case Before = 'before';
    case After = 'after';
    case Prepend = 'prepend';
    case Append = 'append';
    case Wrap = 'wrap';
    case Unwrap = 'unwrap';
    case Text = 'text';
    case RenameSymbol = 'renameSymbol';
    case AddImport = 'addImport';
}
