<?php

namespace App\Contracts;

interface HasName extends \Countable
{
    public const PREFIX = 'n_';

    public function name(): string;
}
