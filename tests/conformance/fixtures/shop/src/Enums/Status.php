<?php

namespace App\Enums;

use JsonSerializable;

enum Status: string implements JsonSerializable
{
    case Active = 'active';
    case Blocked = 'blocked';

    const DEFAULT = self::Active;

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
