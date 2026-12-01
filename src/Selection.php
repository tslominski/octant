<?php

declare(strict_types=1);

namespace Octant;

use Octant\Build\Fragment;
use Octant\Edit\Directive;
use Octant\Edit\EditError;
use Octant\Edit\Template;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;
use Octant\Selector\SelectorCompiler;
use Octant\Selector\SelectorError;
use Octant\Tree\TreeNode;
use Octant\Selector\SelectorErrorCode;
use Octant\Edit\Op;
use Octant\Schema\Names;

/**
 * Leniwy, uporządkowany zbiór dopasowań (dokument 03, rozdziały 2, 3.3 i 3.4). Zapytanie wykonuje się
 * przy metodzie końcowej albo iteracji; wykonanie materializuje selekcję.
 *
 * @implements \IteratorAggregate<int, Hit>
 */
final class Selection implements \IteratorAggregate, \Countable
{
    use SelectorChain {
        filter as private filterBySelector;
    }

    /** @var ?list<Hit> */
    private ?array $hits = null;
    /** Selekcja o ustalonej liście węzłów (first(), filter(Closure), parent()); nie ma selektora. */
    private bool $fixed = false;

    /**
     * @param ?Selection    $context  selekcja, której węzły są kontekstem; null = korzeń obszaru roboczego
     * @param ?SelectorList $tree     selektor liczony względem kontekstu; null = same węzły kontekstu
     * @param ?Selection    $previous poprzednia selekcja łańcucha, zwracana przez end()
     * @param ?Selection    $scope    selekcja, do której doklejono ostatni krok; jej pliki sprawdza tryb ścisły
     */
    public function __construct(
        private readonly Workspace $workspace,
        private readonly ?Selection $context = null,
        private readonly ?SelectorList $tree = null,
        private readonly ?Selection $previous = null,
        private readonly ?Selection $scope = null,
    ) {
    }

    /**
     * Selekcja o ustalonej liście dopasowań.
     *
     * @param list<Hit> $hits
     *
     * @internal
     */
    public static function ofHits(Workspace $workspace, array $hits): self
    {
        $selection = new self($workspace);
        $selection->hits = $hits;
        $selection->fixed = true;

        return $selection;
    }

    /**
     * Selektor zbudowany łańcuchem. Selekcja wieloetapowa albo zawężona funkcją PHP nie ma jednego selektora.
     */
    public function selector(): Selector
    {
        if ($this->tree === null || $this->context !== null) {
            throw new \LogicException('Selekcja nie ma zapisu jednym selektorem.');
        }

        return new Selector($this->tree);
    }

    /**
     * Wykonuje zapytanie i zwraca dopasowania w kolejności dokumentu.
     *
     * @return list<Hit>
     */
    public function get(): array
    {
        return $this->hits ??= $this->execute($this->workspace->isStrict());
    }

    /**
     * Tryb ścisły sprawdza pliki w kontekście zapytania (dokument 02, rozdział 8). Łańcuch
     * `find(a)->find(b)` wykonuje się jako jeden selektor `a//b`, ale kontekstem kroku `b`
     * są węzły selekcji `a`, więc to ich pliki podlegają kontroli.
     *
     * @return list<Hit>
     */
    private function execute(bool $strict): array
    {
        if ($this->tree === null) {
            return $this->context?->get() ?? [];
        }
        $contexts = $this->context === null ? [$this->workspace->root()] : $this->context->treeNodes();
        $scope = null;
        if ($strict && $this->scope !== null) {
            $scope = array_map(static fn (Hit $hit): TreeNode => $hit->node, $this->scope->hits ?? $this->scope->execute(false));
        }

        return $this->workspace->run($this->tree, $contexts, $strict, $scope);
    }

    /**
     * @return list<Node>
     */
    public function nodes(): array
    {
        return $this->treeNodes();
    }

    /**
     * @return list<mixed>
     */
    public function natives(): array
    {
        return array_map(static fn (Hit $hit): mixed => $hit->native(), $this->get());
    }

    /**
     * Pola dopasowań. Jedno pole daje listę wartości, kilka pól listę wierszy z kluczami
     * równymi argumentom. Pole to `file`, `kind` albo atrybut węzła ze słownika (`name`,
     * `text`, `line`, `type`, `fqn`…); `c.name` czyta atrybut węzła przechwyconego jako `c`.
     * Brak atrybutu i brak przechwycenia w danym dopasowaniu dają null.
     *
     * @return list<mixed>|list<array<string, mixed>>
     *
     * @throws SelectorError kod `unknown-attr` dla nazwy spoza słownika, `bad-argument` bez pól
     */
    public function pluck(Attr|string ...$fields): array
    {
        $fields = array_map(Names::of(...), array_values($fields));
        if ($fields === []) {
            throw new SelectorError(SelectorErrorCode::BadArgument, 1, 'pluck() wymaga co najmniej jednego pola.');
        }
        foreach ($fields as $field) {
            if (!Hit::isField($field)) {
                throw new SelectorError(SelectorErrorCode::UnknownAttr, 1, sprintf('Nieznany atrybut "%s".', $field));
            }
        }
        if (count($fields) === 1) {
            $field = $fields[0];

            return array_map(static fn (Hit $hit): mixed => $hit->field($field), $this->get());
        }

        return array_map(static function (Hit $hit) use ($fields): array {
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = $hit->field($field);
            }

            return $row;
        }, $this->get());
    }

    /**
     * Rozwija szablon dla każdego dopasowania; wstawki jak w szablonach modyfikacji
     * (dokument 03, rozdział 4.1), także `{{atrybut}}` i `{{przechwycenie.atrybut}}`.
     *
     * @return list<string>
     *
     * @throws EditError kod `bad-template`
     */
    public function format(string $template): array
    {
        return array_map(static fn (Hit $hit): string => Template::expand($template, $hit, '', true), $this->get());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn (Hit $hit): array => $hit->toArray(), $this->get());
    }

    public function toJson(int $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): string
    {
        return json_encode($this->toArray(), $flags | JSON_THROW_ON_ERROR);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->get());
    }

    public function count(): int
    {
        return count($this->get());
    }

    public function exists(): bool
    {
        return $this->get() !== [];
    }

    /**
     * Czy którykolwiek węzeł selekcji pasuje do selektora jako jego ostatni krok.
     */
    public function matches(string|Q|Selector $selector): bool
    {
        $list = $this->argument($selector, Value::MODE_NESTED);
        $matcher = $this->workspace->matcher();
        foreach ($this->treeNodes() as $node) {
            if ($matcher->matches($list, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Zawężenie selektorem (`:is(s)`) albo funkcją PHP na dopasowaniu. Napis jest zawsze selektorem.
     */
    public function filter(string|Q|Selector|\Closure $selector): static
    {
        if ($selector instanceof \Closure) {
            return $this->fixed(array_values(array_filter($this->get(), $selector)));
        }

        return $this->filterBySelector($selector);
    }

    /**
     * @param \Closure(Hit, int): mixed $callback
     */
    public function each(\Closure $callback): static
    {
        foreach ($this->get() as $index => $hit) {
            $callback($hit, $index);
        }

        return $this;
    }

    /**
     * @template T
     *
     * @param \Closure(Hit, int): T $callback
     *
     * @return list<T>
     */
    public function map(\Closure $callback): array
    {
        $out = [];
        foreach ($this->get() as $index => $hit) {
            $out[] = $callback($hit, $index);
        }

        return $out;
    }

    public function first(): static
    {
        return $this->slice(0, 1);
    }

    public function last(): static
    {
        return $this->fixed(array_slice($this->get(), -1));
    }

    public function eq(int $index): static
    {
        return $this->fixed(array_slice($this->get(), $index, 1));
    }

    public function slice(int $offset, ?int $length = null): static
    {
        return $this->fixed(array_slice($this->get(), $offset, $length));
    }

    public function parent(): static
    {
        return $this->fromNodes(fn (TreeNode $node): array => $node->parent === null ? [] : [$node->parent]);
    }

    public function parents(string|Q|Selector|null $selector = null): static
    {
        return $this->fromNodes(static function (TreeNode $node): array {
            $out = [];
            for ($a = $node->parent; $a !== null; $a = $a->parent) {
                $out[] = $a;
            }

            return $out;
        }, $selector);
    }

    public function closest(string|Q|Selector $selector): static
    {
        $list = $this->argument($selector, Value::MODE_NESTED);
        $matcher = $this->workspace->matcher();

        return $this->fromNodes(static function (TreeNode $node) use ($list, $matcher): array {
            for ($a = $node->parent; $a !== null; $a = $a->parent) {
                if ($matcher->matches($list, $a)) {
                    return [$a];
                }
            }

            return [];
        });
    }

    public function prev(string|Q|Selector|null $selector = null): static
    {
        return $this->fromNodes(
            static fn (TreeNode $node): array => array_slice($node->siblings(), max(0, $node->index - 1), min(1, $node->index)),
            $selector,
        );
    }

    public function prevAll(string|Q|Selector|null $selector = null): static
    {
        return $this->fromNodes(static fn (TreeNode $node): array => array_slice($node->siblings(), 0, $node->index), $selector);
    }

    public function siblings(string|Q|Selector|null $selector = null): static
    {
        return $this->fromNodes(
            static fn (TreeNode $node): array => array_values(array_filter(
                $node->siblings(),
                static fn (TreeNode $other): bool => $other !== $node,
            )),
            $selector,
        );
    }

    /**
     * Suma z wynikiem selektora liczonego od korzenia obszaru roboczego.
     */
    public function add(string|Q|Selector $selector): static
    {
        $other = $this->workspace->find($selector)->get();

        return $this->fixed(self::inDocumentOrder([...$this->get(), ...$other]));
    }

    public function end(): static
    {
        return $this->previous ?? $this;
    }

    // --- modyfikacje (dokument 03, rozdział 4.1): dopisują edycje do zbioru zmian obszaru roboczego ---

    /**
     * Zmienia nazwę w deklaracji albo w miejscu użycia; nie szuka odwołań.
     */
    public function rename(string $name): static
    {
        return $this->directive(new Directive(Op::Rename, $name));
    }

    /**
     * Ustawia atrybut `type`, `returns`, `visibility`, `default` albo `value`; null usuwa.
     */
    public function attr(Attr|string $key, string|int|float|bool|array|null $value): static
    {
        return $this->directive(new Directive(Op::Attr, $value, Names::of($key)));
    }

    public function addFlag(Flag|string $flag): static
    {
        return $this->directive(new Directive(Op::AddFlag, Names::of($flag)));
    }

    public function removeFlag(Flag|string $flag): static
    {
        return $this->directive(new Directive(Op::RemoveFlag, Names::of($flag)));
    }

    public function toggleFlag(Flag|string $flag): static
    {
        return $this->directive(new Directive(Op::ToggleFlag, Names::of($flag)));
    }

    /**
     * @param string|object $replacement szablon tekstowy, węzeł natywny parsera albo funkcja `fn (Hit): string`
     */
    public function replaceWith(string|object $replacement): static
    {
        return $this->directive(new Directive(Op::ReplaceWith, self::detached($replacement)));
    }

    public function remove(): static
    {
        return $this->directive(new Directive(Op::Remove));
    }

    public function before(string|object $content): static
    {
        return $this->directive(new Directive(Op::Before, self::detached($content)));
    }

    public function after(string|object $content): static
    {
        return $this->directive(new Directive(Op::After, self::detached($content)));
    }

    public function prepend(string|object $content, Role|string|null $role = null): static
    {
        return $this->directive(new Directive(Op::Prepend, self::detached($content), null, Names::ofNullable($role)));
    }

    public function append(string|object $content, Role|string|null $role = null): static
    {
        return $this->directive(new Directive(Op::Append, self::detached($content), null, Names::ofNullable($role)));
    }

    public function wrap(string $template): static
    {
        return $this->directive(new Directive(Op::Wrap, $template));
    }

    public function unwrap(): static
    {
        return $this->directive(new Directive(Op::Unwrap));
    }

    /**
     * Podmienia tekst źródłowy węzła bez interpretacji wstawek.
     */
    public function text(string $text): static
    {
        return $this->directive(new Directive(Op::Text, $text));
    }

    /**
     * Dopisuje import `use` w przestrzeni nazw węzła (plik, przestrzeń nazw albo deklaracja);
     * istniejący import o tej nazwie pełnej i aliasie nie tworzy edycji (dokument 03, rozdział 4.1).
     *
     * @throws EditError kody `not-applicable` i `symbol-exists`
     */
    public function addImport(string $fqn, ?string $alias = null): static
    {
        return $this->directive(new Directive(Op::AddImport, $fqn, $alias));
    }

    /**
     * Zmienia nazwę deklaracji symbolu i jej odwołań w obszarze roboczym (dokument 03, rozdział 7.1).
     *
     * @throws EditError kody `not-applicable`, `symbol-exists`, `ambiguous-reference`
     */
    public function renameSymbol(string $name, Unresolved $unresolved = Unresolved::Fail): static
    {
        $this->workspace->renameSymbol($this->get(), $name, $unresolved);

        return $this;
    }

    /**
     * Zmienia w miejscu natywne węzły parsera; plik drukuje się z zachowaniem formatowania
     * (dokument 03, rozdział 4.5). Domknięcie wykonuje się od razu, raz dla każdego węzła selekcji.
     *
     * @param \Closure(mixed): mixed $callback dostaje węzeł natywny kopii drzewa pliku
     */
    public function mutate(\Closure $callback): static
    {
        $this->workspace->mutate($this->get(), $callback);

        return $this;
    }

    /**
     * Dyrektywy jako dane (dokument 03, rozdział 4.2): `['op' => 'attr', 'key' => 'type', 'value' => 'float']`
     * albo postać z pliku reguł `['attr' => ['type' => 'float']]`.
     *
     * @param list<array<string, mixed>> $directives
     */
    public function apply(array $directives): static
    {
        foreach ($directives as $data) {
            foreach (Directive::fromArray($data) as $directive) {
                $this->directive($directive);
            }
        }

        return $this;
    }

    /**
     * Dyrektywa kopiuje fragment: późniejsza zmiana fragmentu nie zmienia zbioru zmian (dokument 03, rozdział 13.3, reguła 4).
     */
    private static function detached(string|object $content): string|object
    {
        return $content instanceof Fragment ? $content->snapshot() : $content;
    }

    private function directive(Directive $directive): static
    {
        $this->workspace->directive($this->get(), $directive);

        return $this;
    }

    protected function chainSteps(): array
    {
        if ($this->tree === null) {
            return [];
        }
        if (count($this->tree->selectors) === 1) {
            return $this->tree->selectors[0]->steps;
        }
        if ($this->context === null && self::unbound($this->tree)) {
            // Lista po przecinku jako jeden krok: `a, b` z domyślnym `//` znaczy to samo co `:is(a, b)`.
            $nested = [];
            foreach ($this->tree->selectors as $complex) {
                $steps = $complex->steps;
                $steps[0] = $steps[0]->with(['combinator' => null, 'explicitCombinator' => false]);
                $nested[] = new ComplexSelector($steps);
            }
            $argument = Value::selectors(new SelectorList($nested), Value::MODE_NESTED);

            return [new Step('//', false, pseudos: [new Pseudo('is', [$argument], true)])];
        }

        throw new \LogicException('Tej selekcji nie da się zawęzić kwalifikatorem; użyj find() albo filter(Closure).');
    }

    protected function withChainSteps(array $steps): static
    {
        $tree = new SelectorList([new ComplexSelector($steps)]);
        $this->workspace->compiler()->check($tree);

        // Nowy krok zmienia zakres kontroli trybu ścisłego; sam kwalifikator go nie zmienia.
        $grown = $this->tree === null || count($steps) > count($this->tree->selectors[0]->steps);
        $scope = $grown ? ($this->tree === null || $this->fixed ? null : $this) : $this->scope;

        return new self($this->workspace, $this->fixed ? $this : $this->context, $tree, $this, $scope);
    }

    protected function chainCompiler(): SelectorCompiler
    {
        return $this->workspace->compiler();
    }

    protected function kindCombinator(): array
    {
        return $this->context === null && $this->tree === null && !$this->fixed ? ['//', false] : ['/', true];
    }

    protected function stage(SelectorList $list): static
    {
        $this->workspace->compiler()->check($list);
        if ($this->tree === null) {
            return new self($this->workspace, $this->fixed ? $this : $this->context, $list, $this);
        }

        return new self($this->workspace, $this, $list, $this);
    }

    /**
     * @return list<TreeNode>
     */
    private function treeNodes(): array
    {
        return array_map(static fn (Hit $hit): TreeNode => $hit->node, $this->get());
    }

    /**
     * @param list<Hit> $hits
     */
    private function fixed(array $hits): static
    {
        $selection = new self($this->workspace, null, null, $this);
        $selection->hits = $hits;
        $selection->fixed = true;

        return $selection;
    }

    /**
     * @param \Closure(TreeNode): list<TreeNode> $expand
     */
    private function fromNodes(\Closure $expand, string|Q|Selector|null $selector = null): static
    {
        $list = $selector === null ? null : $this->argument($selector, Value::MODE_NESTED);
        $matcher = $this->workspace->matcher();
        $root = $this->workspace->root();
        $hits = [];
        foreach ($this->treeNodes() as $node) {
            foreach ($expand($node) as $other) {
                if ($other !== $root && ($list === null || $matcher->matches($list, $other))) {
                    $hits[spl_object_id($other)] = (new Hit($other))->attach($this->workspace);
                }
            }
        }

        return $this->fixed(self::inDocumentOrder(array_values($hits)));
    }

    private static function unbound(SelectorList $tree): bool
    {
        foreach ($tree->selectors as $complex) {
            if ($complex->steps[0]->combinator !== '//') {
                return false;
            }
        }

        return true;
    }

    /**
     * Kolejność dokumentu (dokument 02, rozdział 3.8) dla węzłów zebranych poza przejściem drzewa.
     *
     * @param list<Hit> $hits
     *
     * @return list<Hit>
     */
    private static function inDocumentOrder(array $hits): array
    {
        $unique = [];
        foreach ($hits as $hit) {
            $unique[spl_object_id($hit->node)] ??= $hit;
        }
        $keys = [];
        foreach ($unique as $id => $hit) {
            $path = [];
            for ($node = $hit->node; $node->parent !== null; $node = $node->parent) {
                if ($node->file === null || $node === $node->file) {
                    array_unshift($path, $node->index);
                }
            }
            $keys[$id] = [$path, $hit->node->file === $hit->node ? -1 : $hit->node->range()->startByte, self::depth($hit->node)];
        }
        uksort($unique, static fn (int $a, int $b): int => $keys[$a] <=> $keys[$b]);

        return array_values($unique);
    }

    private static function depth(TreeNode $node): int
    {
        $depth = 0;
        for ($a = $node->parent; $a !== null; $a = $a->parent) {
            $depth++;
        }

        return $depth;
    }
}
