<?php

namespace App\Support {
    const VERSION = '1.0';

    function tap($value)
    {
        return $value;
    }

    class Arr
    {
    }
}

namespace {
    function app()
    {
        return new class extends \App\Models\Model {
            public function table(): string
            {
                return 'anonymous';
            }
        };
    }
}
