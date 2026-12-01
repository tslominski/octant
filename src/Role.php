<?php

declare(strict_types=1);

namespace Octant;

/**
 * Role ze słownika wspólnego (dokument 02, rozdział 2.8).
 * Wartość przypadku jest zapisem z selektora; nazwy spoza słownika (wtyczki) podaje się napisem.
 */
enum Role: string
{
    case Params = 'params';
    case Returns = 'returns';
    case Body = 'body';
    case Extends = 'extends';
    case Implements = 'implements';
    case Cond = 'cond';
    case Then = 'then';
    case Elseifs = 'elseifs';
    case Else = 'else';
    case Init = 'init';
    case Step = 'step';
    case Subject = 'subject';
    case Key = 'key';
    case Value = 'value';
    case Arms = 'arms';
    case Catches = 'catches';
    case Finally = 'finally';
    case Callee = 'callee';
    case Receiver = 'receiver';
    case Args = 'args';
    case Lines = 'lines';
    case Doc = 'doc';
    case Comments = 'comments';
    case Annotations = 'annotations';
    case Left = 'left';
    case Right = 'right';
    case Type = 'type';
    case Default = 'default';
    case Var = 'var';
    case Items = 'items';
    case Uses = 'uses';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
