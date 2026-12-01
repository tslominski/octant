<?php

declare(strict_types=1);

namespace Octant;

/**
 * Flagi ze słownika wspólnego (dokument 02, rozdział 2.6).
 * Wartość przypadku jest zapisem z selektora; nazwy spoza słownika (wtyczki) podaje się napisem.
 */
enum Flag: string
{
    case Hidden = 'hidden';
    case Executable = 'executable';
    case Generated = 'generated';
    case Abstract = 'abstract';
    case Final = 'final';
    case Sealed = 'sealed';
    case Readonly = 'readonly';
    case Static = 'static';
    case Partial = 'partial';
    case Anonymous = 'anonymous';
    case Async = 'async';
    case Generator = 'generator';
    case Public = 'public';
    case Protected = 'protected';
    case Private = 'private';
    case Arrow = 'arrow';
    case Variadic = 'variadic';
    case ByRef = 'by-ref';
    case Optional = 'optional';
    case Promoted = 'promoted';
    case Nullable = 'nullable';
    case Read = 'read';
    case Write = 'write';
    case Function = 'function';
    case Method = 'method';
    case New = 'new';
    case Dynamic = 'dynamic';
    case Nullsafe = 'nullsafe';
    case CallableRef = 'callable-ref';
    case AmbiguousNamespace = 'ambiguous-namespace';
    case Spread = 'spread';
    case Named = 'named';
    case Default = 'default';
    case Interpolated = 'interpolated';
    case Doc = 'doc';
    case Block = 'block';
    case Line = 'line';
    case From = 'from';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
