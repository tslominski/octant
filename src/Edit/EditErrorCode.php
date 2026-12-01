<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\ErrorCode;

/**
 * Kody błędów modyfikacji (dokument 03, rozdziały 5.4 i 13.4).
 */
enum EditErrorCode: string implements ErrorCode
{
    case NotApplicable = 'not-applicable';
    case BadTemplate = 'bad-template';
    case StaleNode = 'stale-node';
    case Version = 'version';
    case EditConflict = 'edit-conflict';
    case MutateConflict = 'mutate-conflict';
    case FileChanged = 'file-changed';
    case SyntaxAfterEdit = 'syntax-after-edit';
    case FileExists = 'file-exists';
    case SymbolExists = 'symbol-exists';
    case AmbiguousReference = 'ambiguous-reference';
}
