<?php

declare(strict_types=1);

namespace Octant\Index;

use Octant\Range;
use Octant\Tree\TreeNode;
use Octant\Workspace\FileNode;

/**
 * Węzeł deklaracji odtworzony z indeksu poziomu 1, bez parsowania pliku (dokument 03, rozdział 9,
 * zasada 3). Rodzaj, nazwy, flagi, atrybuty i zakres ma od razu. Pola, które wymagają drzewa
 * pliku (`parent`, `role`, `index`, `roles`, `native`), są nieustawione: pierwszy odczyt parsuje
 * plik i wstawia ten obiekt do drzewa w miejsce odpowiadającego mu węzła, więc obiekt przekazany
 * wcześniej użytkownikowi staje się pełnym węzłem.
 */
final class StubNode extends TreeNode
{
    private const LAZY = ['parent' => true, 'role' => true, 'index' => true, 'roles' => true, 'native' => true];

    public bool $materialized = false;
    /** @var list<StubNode> deklaracje bezpośrednio podrzędne na liście deklaracji; puste po wstawieniu do drzewa */
    public array $stubChildren = [];

    /**
     * @param list<mixed> $row wiersz listy deklaracji z Indexer::build()
     */
    public function __construct(FileNode $file, array $row)
    {
        [$kind, $name, $short, $full, $flags, $attrs, $range, , $bits, $separator, $extraKinds] = $row;
        parent::__construct($kind, $name, array_fill_keys($flags, true), Indexer::decode($attrs), new Range(...$range));
        $this->shortName = $short;
        $this->fullName = $full;
        $this->boundary = ($bits & 1) === 1;
        $this->caseInsensitive = ($bits & 2) === 2;
        $this->separator = $separator;
        foreach ($extraKinds as $extra) {
            $this->kinds[$extra] = true;
        }
        $this->file = $file;
        // Nieustawione pole deklarowane kieruje odczyt do __get().
        unset($this->parent, $this->role, $this->index, $this->roles, $this->native);
    }

    public function __get(string $name): mixed
    {
        if (!isset(self::LAZY[$name]) || $this->materialized) {
            throw new \LogicException(sprintf('Węzeł z indeksu nie ma pola "%s".', $name));
        }
        $this->file?->roleLists();
        if (!$this->materialized) {
            throw new \RuntimeException(sprintf('Węzła z indeksu nie udało się połączyć z drzewem pliku "%s".', (string) $this->file?->path));
        }

        return $this->$name;
    }

    public function __isset(string $name): bool
    {
        return isset(self::LAZY[$name]) && $this->__get($name) !== null;
    }

    /**
     * Przejmuje miejsce węzła `$real` w drzewie sparsowanego pliku.
     */
    public function graft(TreeNode $real): void
    {
        if ($real->kind !== $this->kind || $real->range()->startByte !== $this->range->startByte) {
            throw new \RuntimeException(sprintf(
                'Wpis indeksu pliku "%s" nie odpowiada jego treści; usuń katalog pamięci podręcznej.',
                (string) $this->file?->path,
            ));
        }
        $this->parent = $real->parent;
        $this->role = $real->role;
        $this->index = $real->index;
        $this->roles = $real->roles;
        $this->native = $real->native;
        $this->attrs = $real->attrs;
        foreach ($this->roles as $list) {
            foreach ($list as $child) {
                $child->parent = $this;
            }
        }
        if ($this->parent !== null && $this->role !== null) {
            $position = array_search($real, $this->parent->roles[$this->role] ?? [], true);
            if ($position !== false) {
                $this->parent->roles[$this->role][$position] = $this;
            }
        }
        $this->stubChildren = [];
        $this->materialized = true;
    }
}
