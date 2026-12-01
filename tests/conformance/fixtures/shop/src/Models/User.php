<?php

namespace App\Models;

use App\Contracts\HasName;
use App\Support\{Arr, Str as S};
use JsonSerializable;

/**
 * Użytkownik sklepu.
 */
#[Entity('users')]
final class User extends Model implements HasName, JsonSerializable
{
    use Timestamps;

    public const TABLE = 'users', KEY = 'id';
    private const SECRET = 'x';

    public string $name = '', $email = '';
    protected static int $count = 0;
    private readonly ?int $age;

    /** Nazwa tabeli. */
    public function table(): string
    {
        return self::TABLE;
    }

    public function jsonSerialize(): array
    {
        return ['name' => $this->name];
    }
}
