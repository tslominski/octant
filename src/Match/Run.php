<?php

declare(strict_types=1);

namespace Octant\Match;

use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Step;
use Octant\Tree\TreeNode;

/**
 * Stan jednego przejścia drzewa (dokument 03, rozdział 8.3): selektory złożone, konteksty, wynik.
 *
 * @internal
 */
final class Run
{
    /** @var list<list<Step>> */
    public array $plans = [];
    /** @var list<int> liczba kroków każdego selektora złożonego */
    public array $finals = [];
    /** @var array<int, true> identyfikatory węzłów kontekstu */
    public array $contexts = [];
    /** @var array<int, true> przodkowie węzłów kontekstu; ich poddrzew nie wolno pominąć */
    public array $contextAncestors = [];
    public bool $capturing = false;
    /** @var array<int, list<int>> zbiory M odwiedzonych węzłów, potrzebne przechwyceniom */
    public array $state = [];
    /** @var array<int, array{TreeNode, int, array<string, TreeNode>}> węzeł, numer selektora, przechwycenia */
    public array $hits = [];
    public bool $stopOnFirst = false;
    public bool $found = false;
    public bool $needCode = false;
    public bool $needLines = false;
    /** Selektor używa poziomu S2: bez odsiewu po literałach i bez listy deklaracji z indeksu. */
    public bool $semantic = false;
    /** Przejście daje ten sam wynik na liście deklaracji z indeksu co na drzewie pliku. */
    public bool $indexable = false;
    /** @var array<int, true|array{string, mixed}> warunki odsiewu po literałach, po jednym na selektor złożony */
    private array $conditions = [];

    /**
     * @param list<ComplexSelector> $selectors
     */
    public function __construct(array $selectors)
    {
        foreach ($selectors as $complex) {
            $this->plans[] = $complex->steps;
            $this->finals[] = count($complex->steps);
            foreach ($complex->steps as $step) {
                if ($step->kind === 'line') {
                    $this->needLines = true;
                } elseif ($step->kind !== 'dir' && $step->kind !== 'file') {
                    $this->needCode = true;
                }
                foreach ($step->pseudos as $pseudo) {
                    if ($pseudo->name === 'as') {
                        $this->capturing = true;
                    }
                }
            }
        }
        $this->semantic = Prefilter::semantic($selectors);
        $this->indexable = !$this->semantic && Prefilter::indexable($selectors);
    }

    /**
     * @return true|array{string, mixed}
     */
    public function condition(int $plan): bool|array
    {
        return $this->conditions[$plan] ??= Prefilter::plan($this->plans[$plan]);
    }

    /**
     * @param list<TreeNode> $contexts
     */
    public function setContexts(array $contexts): void
    {
        foreach ($contexts as $node) {
            $this->contexts[spl_object_id($node)] = true;
            for ($ancestor = $node->parent; $ancestor !== null; $ancestor = $ancestor->parent) {
                $id = spl_object_id($ancestor);
                if (isset($this->contextAncestors[$id])) {
                    break;
                }
                $this->contextAncestors[$id] = true;
            }
        }
    }
}
