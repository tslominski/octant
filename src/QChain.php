<?php

declare(strict_types=1);

namespace Octant;

use Octant\Schema\SchemaSet;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\SelectorCompiler;

/**
 * Kroki obiektu `Q`. Osobna klasa, bo metody łańcucha zadeklarowane w `Q` nie dałyby się
 * wywołać statycznie (`Q::is('final')`).
 *
 * @internal
 */
final class QChain
{
    use SelectorChain;

    /**
     * @param list<Step> $steps
     */
    public function __construct(
        private readonly array $steps = [],
    ) {
    }

    public function toList(): SelectorList
    {
        if ($this->steps === []) {
            throw new \LogicException('Obiekt Q nie ma żadnego kroku.');
        }

        return new SelectorList([new ComplexSelector($this->steps)]);
    }

    protected function chainSteps(): array
    {
        return $this->steps;
    }

    protected function withChainSteps(array $steps): static
    {
        return new self($steps);
    }

    protected function chainCompiler(): SelectorCompiler
    {
        return new SelectorCompiler(new SchemaSet());
    }

    protected function kindCombinator(): array
    {
        return $this->steps === [] ? [null, false] : ['/', true];
    }

    protected function stage(SelectorList $list): static
    {
        throw new \LogicException('Obiekt Q przyjmuje selektor złożony bez przecinka.');
    }
}
