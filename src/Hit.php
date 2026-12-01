<?php

declare(strict_types=1);

namespace Octant;

use Octant\Schema\CommonSchema;
use Octant\Tree\CompositeValue;
use Octant\Tree\TreeNode;
use Octant\Workspace\DirNode;
use Octant\Schema\Names;

/**
 * Dopasowanie: węzeł, plik, zakres, selektor, który dopasował, i przechwycenia (dokument 03, rozdział 3.4).
 */
final class Hit
{
    /** Ścieżka pliku względem korzenia; dla katalogu ścieżka katalogu. */
    public readonly string $file;
    public readonly int $line;
    public readonly Range $range;
    public readonly ?string $lang;
    public readonly ?string $langVersion;
    /** Obszar roboczy, z którego pochodzi dopasowanie; potrzebny zapytaniom względem węzła. */
    private ?Workspace $workspace = null;

    /**
     * @param int                     $selectorIndex numer (od 0) selektora złożonego z listy po przecinku
     * @param ?string                 $selector      zapis tekstowy tego selektora
     * @param array<string, TreeNode> $captures
     */
    public function __construct(
        public readonly TreeNode $node,
        public readonly int $selectorIndex = 0,
        public readonly ?string $selector = null,
        private readonly array $captures = [],
    ) {
        $this->file = $node instanceof DirNode ? $node->path : (string) $node->file?->path;
        $this->range = $node->range();
        $this->line = $this->range->startLine;
        $this->lang = $node->file?->attr('lang');
        $this->langVersion = $node->file?->attr('lang-version');
    }

    public function text(): string
    {
        return $this->node->text();
    }

    /**
     * @internal wywołuje obszar roboczy przy tworzeniu dopasowania
     */
    public function attach(Workspace $workspace): static
    {
        $this->workspace ??= $workspace;

        return $this;
    }

    /**
     * Zapytanie względem węzła dopasowania: potomkowie na dowolnej głębokości (`// s`).
     */
    public function find(string|Q|Selector $selector): Selection
    {
        return $this->selection()->find($selector);
    }

    /**
     * Węzły bezpośrednio w węźle dopasowania (`/ s`).
     */
    public function members(string|Q|Selector $selector): Selection
    {
        return $this->selection()->members($selector);
    }

    /**
     * Dzieci węzła dopasowania w drzewie składniowym (`> s`).
     */
    public function children(string|Q|Selector $selector): Selection
    {
        return $this->selection()->children($selector);
    }

    /**
     * Selekcja z jednym dopasowaniem: tym.
     */
    public function selection(): Selection
    {
        if ($this->workspace === null) {
            throw new \LogicException('Dopasowanie nie pochodzi z obszaru roboczego.');
        }

        return Selection::ofHits($this->workspace, [$this]);
    }

    public function native(): mixed
    {
        return $this->node->native();
    }

    /**
     * Czy `$field` jest nazwą pola dopasowania: `file`, `kind` albo atrybut ze słownika,
     * opcjonalnie poprzedzony nazwą przechwycenia i kropką (`c.name`).
     */
    public static function isField(Attr|string $field): bool
    {
        $field = Names::of($field);
        $attr = str_contains($field, '.') ? substr($field, strpos($field, '.') + 1) : $field;

        return $attr === 'file' || $attr === 'kind' || in_array($attr, CommonSchema::attrs(), true);
    }

    /**
     * Wartość pola dopasowania albo węzła przechwyconego (`c.name`). Brak atrybutu
     * i brak przechwycenia w tym dopasowaniu dają null.
     */
    public function field(Attr|string $field): mixed
    {
        $field = Names::of($field);
        $node = $this->node;
        if (str_contains($field, '.')) {
            [$capture, $field] = explode('.', $field, 2);
            $node = $this->captures[$capture] ?? null;
            if (!$node instanceof TreeNode) {
                return null;
            }
        }
        if ($field === 'file') {
            return $node instanceof DirNode ? $node->path : $node->file?->path;
        }
        if ($field === 'kind') {
            return $node->kind;
        }
        $value = $node->attr($field);

        // Atrybuty `type` i `returns` są w drzewie wartością złożoną; na zewnątrz wychodzi ich zapis źródłowy.
        return $value instanceof CompositeValue ? $value->text : $value;
    }

    public function capture(string $name): ?Node
    {
        return $this->captures[$name] ?? null;
    }

    /**
     * @return array<string, Node>
     */
    public function captures(): array
    {
        return $this->captures;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $captures = [];
        foreach ($this->captures as $name => $node) {
            $captures[$name] = ['kind' => $node->kind, 'name' => $node->name, 'line' => $node->range()->startLine];
        }

        return [
            'file' => $this->file,
            'lang' => $this->lang,
            'langVersion' => $this->langVersion,
            'kind' => $this->node->kind,
            'name' => $this->node->name,
            'flags' => $this->node->flags(),
            'range' => $this->range->toArray(),
            'selector' => $this->selector,
            'captures' => $captures,
            'text' => $this->text(),
        ];
    }
}
