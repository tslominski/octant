<?php

declare(strict_types=1);

namespace Octant\Tree;

use Octant\Node;
use Octant\Range;
use Octant\Schema\CommonSchema;
use Octant\Workspace\FileNode;
use Octant\Attr;
use Octant\Role;
use Octant\Schema\Names;

/**
 * Węzeł zmaterializowany: buduje go rdzeń (katalogi, pliki, linie) albo wtyczka języka (kod).
 * Pola są publiczne, bo silnik dopasowania czyta je dla każdego węzła i każdego kroku selektora.
 */
class TreeNode implements Node
{
    public ?TreeNode $parent = null;
    public ?string $role = null;
    /** Pozycja na liście roli u rodzica, od 0. */
    public int $index = 0;
    /** @var array<string, list<TreeNode>> */
    public array $roles = [];
    public ?FileNode $file = null;
    /** Nazwa porównywana ze wzorcem bez separatora; domyślnie równa `name`. */
    public ?string $shortName;
    /** Nazwa porównywana ze wzorcem z separatorem; domyślnie równa `name`. */
    public ?string $fullName;
    /** @var array<string, true> rodzaj, rodzaje nadrzędne i rodzaj natywny */
    public array $kinds;
    public string $separator = '/';
    public bool $caseInsensitive = false;
    public bool $boundary = false;
    public mixed $native = null;

    /**
     * @param array<string, true>  $flags
     * @param array<string, mixed> $attrs
     */
    public function __construct(
        public string $kind,
        public ?string $name,
        public array $flags,
        public array $attrs,
        public Range $range,
    ) {
        $this->shortName = $name;
        $this->fullName = $name;
        $this->kinds = CommonSchema::kindSet($kind);
    }

    /**
     * Dodaje dziecko na koniec listy roli.
     */
    public function append(string $role, TreeNode $child): void
    {
        $child->parent = $this;
        $child->role = $role;
        $child->index = count($this->roles[$role] ?? []);
        $this->roles[$role][] = $child;
    }

    /**
     * @return array<string, list<TreeNode>>
     */
    public function roleLists(): array
    {
        return $this->roles;
    }

    /**
     * Lista roli, na której stoi węzeł.
     *
     * @return list<TreeNode>
     */
    public function siblings(): array
    {
        if ($this->parent === null || $this->role === null) {
            return [$this];
        }

        return $this->parent->roleList($this->role);
    }

    /**
     * @return list<TreeNode>
     */
    public function roleList(string $role): array
    {
        return $this->roleLists()[$role] ?? [];
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function flags(): array
    {
        return array_keys($this->flags);
    }

    public function attr(Attr|string $key): mixed
    {
        return match (Names::of($key)) {
            'name' => $this->name,
            'line' => $this->range()->startLine,
            'lines' => $this->range()->endLine - $this->range()->startLine + 1,
            'text' => $this->text(),
            'lang' => $this->file?->lang,
            'refs' => $this->file?->tree()->refsOf($this),
            default => $this->attrs[Names::of($key)] ?? null,
        };
    }

    public function role(): ?string
    {
        return $this->role;
    }

    public function range(): Range
    {
        return $this->range;
    }

    public function parent(): ?Node
    {
        return $this->parent;
    }

    public function children(): array
    {
        $all = [];
        foreach ($this->roleLists() as $list) {
            foreach ($list as $child) {
                $all[] = $child;
            }
        }
        usort($all, static fn (TreeNode $a, TreeNode $b): int => $a->range()->startByte <=> $b->range()->startByte);

        return $all;
    }

    public function child(Role|string $role, int $index = 0): ?Node
    {
        return $this->roleList(Names::of($role))[$index] ?? null;
    }

    public function text(): string
    {
        if ($this->file === null) {
            return '';
        }

        $range = $this->range();

        return substr($this->file->content(), $range->startByte, $range->endByte - $range->startByte);
    }

    public function native(): mixed
    {
        return $this->native;
    }
}
