<?php

declare(strict_types=1);

namespace Octant;

/**
 * Atrybuty węzła ze słownika wspólnego (dokument 02, rozdział 2.6).
 * Wartość przypadku jest zapisem z selektora; nazwy spoza słownika (wtyczki) podaje się napisem.
 */
enum Attr: string
{
    case Lines = 'lines';
    case Line = 'line';
    case Text = 'text';
    case Lang = 'lang';
    case Name = 'name';
    case Path = 'path';
    case Depth = 'depth';
    case Ext = 'ext';
    case Dir = 'dir';
    case Size = 'size';
    case Mtime = 'mtime';
    case Ctime = 'ctime';
    case LangVersion = 'lang-version';
    case LangVersionMax = 'lang-version-max';
    case Encoding = 'encoding';
    case Fqn = 'fqn';
    case Alias = 'alias';
    case NamespaceName = 'namespace';
    case Extends = 'extends';
    case Implements = 'implements';
    case Uses = 'uses';
    case Modifiers = 'modifiers';
    case Type = 'type';
    case Visibility = 'visibility';
    case Returns = 'returns';
    case Params = 'params';
    case Default = 'default';
    case Index = 'index';
    case Value = 'value';
    case Args = 'args';
    case ClassName = 'class';
    case Op = 'op';
    /** Liczba odwołań do deklaracji symbolu (dokument 03, rozdział 7.1). */
    case Refs = 'refs';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
