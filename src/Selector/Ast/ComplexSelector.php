<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

final readonly class ComplexSelector
{
    /**
     * @param non-empty-list<Step> $steps
     */
    public function __construct(
        public array $steps,
    ) {
    }
}
