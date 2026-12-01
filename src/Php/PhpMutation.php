<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Edit\EditError;
use Octant\Edit\MutationSession;
use Octant\Tree\TreeNode;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\Token;
use Octant\Edit\EditErrorCode;

/**
 * Kopia robocza drzewa nikic/php-parser jednego pliku i jej wydruk zachowujący formatowanie.
 */
final class PhpMutation implements MutationSession
{
    /** @var list<Node> kopia robocza */
    private array $working;
    /** @var array<string, Node> węzły kopii roboczej według klucza węzła oryginalnego */
    private array $index;
    /** @var ?array{list<Node>, array<string, Node>, list<array{int, int}>} wynik ostatniego attempt() */
    private ?array $pending = null;
    /** @var list<array{int, int}> zakresy węzłów, na których wykonano domknięcie */
    private array $targets = [];

    /**
     * @param list<Node>  $original drzewo sparsowane z treści pliku
     * @param list<Token> $tokens   tokeny tego parsowania
     */
    public function __construct(
        private readonly string $path,
        private readonly string $content,
        private readonly array $original,
        private readonly array $tokens,
        private readonly Standard $printer,
    ) {
        [$this->working, $this->index] = self::copy($original, true);
    }

    public function attempt(array $nodes, \Closure $callback): void
    {
        [$trial, $index] = self::copy($this->working, false);
        $ranges = [];
        foreach ($nodes as $node) {
            $native = $node->native;
            $target = $native instanceof Node ? ($index[self::key($native)] ?? null) : null;
            if ($target === null) {
                throw new EditError(EditErrorCode::StaleNode, sprintf('Węzeł "%s" został usunięty albo zastąpiony przez wcześniejszą mutację.', $node->kind), $this->path);
            }
            $callback($target);
            $ranges[] = [$native->getStartFilePos(), $native->getEndFilePos() + 1];
        }
        $this->pending = [$trial, $index, $ranges];
    }

    public function accept(): void
    {
        if ($this->pending !== null) {
            [$this->working, $this->index, $ranges] = $this->pending;
            $this->targets = [...$this->targets, ...$ranges];
            $this->pending = null;
        }
    }

    public function discard(): void
    {
        $this->pending = null;
    }

    public function edits(): array
    {
        $printed = $this->printer->printFormatPreserving($this->working, $this->original, $this->tokens);
        if ($printed === $this->content) {
            return [];
        }
        $outer = self::outermost($this->targets);
        $texts = self::split($this->content, $printed, $outer, 0, 0, 0);
        if ($texts === null) {
            // Domknięcie zmieniło tekst poza zakresem swojego węzła.
            return [[0, strlen($this->content), $printed]];
        }
        $edits = [];
        foreach ($outer as $i => [$start, $end]) {
            if ($texts[$i] !== substr($this->content, $start, $end - $start)) {
                $edits[] = [$start, $end, $texts[$i]];
            }
        }

        return $edits;
    }

    /**
     * Kopiuje drzewo. Pierwsza kopia zapisuje w atrybucie `origNode` węzeł oryginalny, którego wymaga
     * drukarka; kolejne kopie zachowują ten atrybut, bo `origNode` musi wskazywać węzeł z tokenami pliku,
     * a węzeł dodany przez domknięcie nie może go dostać.
     *
     * @param list<Node> $nodes
     *
     * @return array{list<Node>, array<string, Node>}
     */
    private static function copy(array $nodes, bool $first): array
    {
        $visitor = new class($first) extends NodeVisitorAbstract {
            /** @var array<string, Node> */
            public array $index = [];

            public function __construct(private readonly bool $first)
            {
            }

            public function enterNode(Node $node): Node
            {
                $copy = clone $node;
                if ($this->first) {
                    $copy->setAttribute('origNode', $node);
                }
                $original = $copy->getAttribute('origNode');
                if ($original instanceof Node) {
                    $this->index[PhpMutation::key($original)] = $copy;
                }

                return $copy;
            }
        };
        $copy = (new NodeTraverser($visitor))->traverse($nodes);

        return [$copy, $visitor->index];
    }

    /**
     * Węzeł migawki i węzeł ponownego parsowania tej samej treści mają tę samą klasę i zakres.
     */
    public static function key(Node $node): string
    {
        return $node::class . ':' . $node->getStartFilePos() . ':' . $node->getEndFilePos();
    }

    /**
     * @param list<array{int, int}> $ranges
     *
     * @return list<array{int, int}> zakresy niezagnieżdżone, w kolejności pliku
     */
    private static function outermost(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => [$a[0], -$a[1]] <=> [$b[0], -$b[1]]);
        $out = [];
        $limit = -1;
        foreach ($ranges as $range) {
            if ($range[1] <= $limit) {
                continue;
            }
            $out[] = $range;
            $limit = $range[1];
        }

        return $out;
    }

    /**
     * Rozkłada wydruk na teksty węzłów: fragmenty treści między zakresami muszą wystąpić w wydruku
     * bez zmian i w tej samej kolejności.
     *
     * @param list<array{int, int}> $ranges
     *
     * @return ?list<string> tekst każdego zakresu albo null, gdy rozkład nie istnieje
     */
    private static function split(string $old, string $new, array $ranges, int $i, int $oldPos, int $newPos): ?array
    {
        $count = count($ranges);
        if ($i === $count) {
            return substr($old, $oldPos) === substr($new, $newPos) ? [] : null;
        }
        $gap = substr($old, $oldPos, $ranges[$i][0] - $oldPos);
        if (substr($new, $newPos, strlen($gap)) !== $gap) {
            return null;
        }
        $from = $newPos + strlen($gap);
        $next = substr($old, $ranges[$i][1], ($ranges[$i + 1][0] ?? strlen($old)) - $ranges[$i][1]);
        if ($i === $count - 1) {
            // Ostatni zakres: reszta treści jest przyrostkiem wydruku.
            $end = strlen($new) - strlen($next);
            if ($end < $from || substr($new, $end) !== $next) {
                return null;
            }

            return [substr($new, $from, $end - $from)];
        }
        $search = $from;
        while (($at = $next === '' ? $search : strpos($new, $next, $search)) !== false && $at <= strlen($new)) {
            $rest = self::split($old, $new, $ranges, $i + 1, $ranges[$i][1], $at);
            if ($rest !== null) {
                return [substr($new, $from, $at - $from), ...$rest];
            }
            $search = $at + 1;
        }

        return null;
    }
}
