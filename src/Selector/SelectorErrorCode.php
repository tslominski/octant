<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\ErrorCode;

/**
 * Kody błędów kompilacji selektora (dokument 02, rozdział 8).
 */
enum SelectorErrorCode: string implements ErrorCode
{
    case Syntax = 'syntax';
    case MissingCombinator = 'missing-combinator';
    case UnknownKind = 'unknown-kind';
    case UnknownFlag = 'unknown-flag';
    case UnknownAttr = 'unknown-attr';
    case UnknownRole = 'unknown-role';
    case UnknownPseudo = 'unknown-pseudo';
    case AttrNotOnKind = 'attr-not-on-kind';
    case BadValue = 'bad-value';
    case BadArgument = 'bad-argument';
    case BadRegex = 'bad-regex';
    case NthZero = 'nth-zero';
    case AsNested = 'as-nested';
    case LineRelation = 'line-relation';
    /** Tylko tryb ścisły; zgłasza go wykonanie zapytania, bo zależy od plików w kontekście. */
    case FlagNotInLanguage = 'flag-not-in-language';
    /** Tylko tryb ścisły; zgłasza go wykonanie zapytania. */
    case KindNotInVersion = 'kind-not-in-version';
}
