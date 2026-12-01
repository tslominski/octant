<?php

declare(strict_types=1);

namespace Octant;

use Octant\Selector\Ast\AttrTest;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Name;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;
use Octant\Selector\Parser;
use Octant\Selector\SelectorCompiler;
use Octant\Schema\Names;

/**
 * Wariant funkcyjny (dokument 03, rozdział 3.3): metody budują to samo drzewo selektora co zapis tekstowy.
 * Wspólny dla selekcji i dla obiektu `Q`.
 */
trait SelectorChain
{
    /**
     * Kroki budowanego selektora złożonego; pusta lista przed pierwszym krokiem.
     *
     * @return list<Step>
     */
    abstract protected function chainSteps(): array;

    /**
     * @param list<Step> $steps
     */
    abstract protected function withChainSteps(array $steps): static;

    abstract protected function chainCompiler(): SelectorCompiler;

    /**
     * Kombinator kroku dodanego metodą rodzaju: `//` na obszarze roboczym, `/` na selekcji,
     * brak dla pierwszego kroku obiektu `Q`. Druga wartość mówi, czy kombinator jest zapisany jawnie.
     *
     * @return array{?string, bool}
     */
    abstract protected function kindCombinator(): array;

    /**
     * Selektor z kilkoma częściami po przecinku nie da się dokleić do budowanego selektora złożonego.
     */
    abstract protected function stage(SelectorList $list): static;

    public function find(string|Q|Selector $selector): static
    {
        return $this->descendBy($selector, '//', true);
    }

    public function members(string|Q|Selector $selector): static
    {
        return $this->descendBy($selector, '/', false);
    }

    public function children(string|Q|Selector $selector): static
    {
        return $this->descendBy($selector, '>', false);
    }

    public function next(string|Q|Selector $selector): static
    {
        return $this->descendBy($selector, '+', false);
    }

    public function nextAll(string|Q|Selector $selector): static
    {
        return $this->descendBy($selector, '~', false);
    }

    /**
     * Krok o podanym rodzaju, także swoistym dla języka (`declare`) i natywnym (`php|Expr_FuncCall`).
     */
    public function kind(string $kind, ?string $name = null): static
    {
        [$combinator, $explicit] = $this->kindCombinator();
        $names = $name === null ? [] : [self::namePattern($name)];

        return $this->withChainSteps([...$this->chainSteps(), new Step($combinator, $explicit, $kind, $names)]);
    }

    /**
     * Metody rodzajów: `class()`, `method()`, `enumCase()` (rodzaj z łącznikiem w zapisie camelCase).
     *
     * @param array<int, mixed> $arguments
     */
    public function __call(string $method, array $arguments): static
    {
        $kind = strtolower((string) preg_replace('/(?<=[a-z0-9])[A-Z]/', '-$0', $method));

        return $this->kind($kind, isset($arguments[0]) ? (string) $arguments[0] : null);
    }

    public function named(string $pattern): static
    {
        return $this->qualify(static fn (Step $step): array => ['names' => [...$step->names, self::namePattern($pattern)]]);
    }

    /**
     * Jedna flaga zawęża krok; kilka flag łączy alternatywa `:is(.a, .b)`.
     */
    public function is(Flag|string ...$flags): static
    {
        $flags = array_map(Names::of(...), array_values($flags));
        if (count($flags) === 1) {
            return $this->qualify(static fn (Step $step): array => ['flags' => [...$step->flags, new Name($flags[0])]]);
        }
        $alternatives = [];
        foreach ($flags as $flag) {
            $alternatives[] = new ComplexSelector([new Step(null, false, Step::ANY_KIND, flags: [new Name($flag)])]);
        }

        return $this->withPseudo('is', Value::selectors(new SelectorList($alternatives), Value::MODE_NESTED));
    }

    /**
     * Liczba daje wartość bez cudzysłowu, napis wartość w cudzysłowie; sam klucz testuje istnienie atrybutu.
     */
    public function where(Attr|string $key, ?string $operator = null, string|int|float|null $value = null): static
    {
        $key = Names::of($key);
        $test = $operator === null || $value === null
            ? new AttrTest($key)
            : new AttrTest($key, $operator, is_string($value) ? Value::string($value) : Value::raw((string) $value));

        return $this->qualify(static fn (Step $step): array => ['attrs' => [...$step->attrs, $test]]);
    }

    public function role(Role|string $role): static
    {
        $role = Names::of($role);
        return $this->qualify(static fn (Step $step): array => ['roles' => [...$step->roles, new Name($role)]]);
    }

    public function filter(string|Q|Selector $selector): static
    {
        return $this->withPseudo('is', Value::selectors($this->argument($selector, Value::MODE_NESTED), Value::MODE_NESTED));
    }

    public function not(string|Q|Selector $selector): static
    {
        return $this->withPseudo('not', Value::selectors($this->argument($selector, Value::MODE_NESTED), Value::MODE_NESTED));
    }

    public function has(string|Q|Selector $selector): static
    {
        return $this->withPseudo('has', Value::selectors($this->argument($selector, Value::MODE_RELATIVE), Value::MODE_RELATIVE));
    }

    public function in(string|Q|Selector $selector): static
    {
        return $this->withPseudo('in', Value::selectors($this->argument($selector, Value::MODE_NESTED), Value::MODE_NESTED));
    }

    public function as(string $name): static
    {
        return $this->withPseudo('as', Value::string($name));
    }

    private function withPseudo(string $name, Value $argument): static
    {
        $pseudo = new Pseudo($name, [$argument], true);

        return $this->qualify(static fn (Step $step): array => ['pseudos' => [...$step->pseudos, $pseudo]]);
    }

    /**
     * Dodaje kwalifikator do ostatniego kroku; bez kroków tworzy krok bez rodzaju.
     *
     * @param \Closure(Step): array<string, mixed> $change
     */
    private function qualify(\Closure $change): static
    {
        $steps = $this->chainSteps();
        if ($steps === []) {
            [$combinator, $explicit] = $this->kindCombinator();
            $steps = [new Step($combinator, $explicit)];
        }
        $last = array_key_last($steps);
        $steps[$last] = $steps[$last]->with($change($steps[$last]));

        return $this->withChainSteps($steps);
    }

    private function descendBy(string|Q|Selector $selector, string $combinator, bool $allowLeading): static
    {
        if (is_string($selector)) {
            $list = $this->chainCompiler()->parseAs($selector, $allowLeading ? Parser::MODE_TOP : Value::MODE_NESTED);
        } elseif ($selector instanceof Q) {
            $list = $selector->toList();
        } else {
            $list = $selector->tree();
        }
        $selectors = [];
        foreach ($list->selectors as $complex) {
            $steps = $complex->steps;
            if ($steps[0]->combinator === null || (!$steps[0]->explicitCombinator && !$allowLeading)) {
                $steps[0] = $steps[0]->with(['combinator' => $combinator, 'explicitCombinator' => !$allowLeading]);
            }
            $selectors[] = new ComplexSelector($steps);
        }
        if (count($selectors) > 1) {
            return $this->stage(new SelectorList($selectors));
        }

        return $this->withChainSteps([...$this->chainSteps(), ...$selectors[0]->steps]);
    }

    private function argument(string|Q|Selector $selector, string $mode): SelectorList
    {
        if (is_string($selector)) {
            return $this->chainCompiler()->parseAs($selector, $mode);
        }
        $list = $selector instanceof Q ? $selector->toList() : $selector->tree();
        $selectors = [];
        foreach ($list->selectors as $complex) {
            $steps = $complex->steps;
            $steps[0] = $mode === Value::MODE_RELATIVE
                ? ($steps[0]->combinator === null ? $steps[0]->with(['combinator' => '//', 'explicitCombinator' => false]) : $steps[0])
                : $steps[0]->with(['combinator' => null, 'explicitCombinator' => false]);
            $selectors[] = new ComplexSelector($steps);
        }

        return new SelectorList($selectors);
    }

    private static function namePattern(string $pattern): Value
    {
        if (preg_match('/\Ar(["\'])(.*)\1([isux]*)\z/s', $pattern, $m) === 1) {
            return Value::regex($m[2], $m[3]);
        }

        return Value::glob($pattern);
    }
}
