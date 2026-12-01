<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Range;
use Octant\Schema\CommonSchema;
use Octant\Tree\CompositeValue;
use Octant\Tree\TreeNode;
use Octant\Workspace\FileNode;
use PhpParser\Comment;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * Odwzorowanie drzewa nikic/php-parser na węzły Octant (dokument 03, rozdział 10.3).
 */
final class PhpTreeBuilder
{
    private const READ = ['read' => true];
    private const WRITE = ['write' => true];
    private const READ_WRITE = ['read' => true, 'write' => true];

    private const CASE_INSENSITIVE = [
        'class' => true, 'interface' => true, 'trait' => true, 'enum' => true, 'function' => true, 'method' => true,
        'namespace' => true, 'import' => true, 'annotation' => true, 'call' => true, 'type' => true,
    ];
    private const BOUNDARY = [
        'class' => true, 'interface' => true, 'trait' => true, 'enum' => true,
        'function' => true, 'method' => true, 'closure' => true,
    ];
    private const UNARY = [
        Expr\UnaryMinus::class => '-', Expr\UnaryPlus::class => '+', Expr\BooleanNot::class => '!',
        Expr\BitwiseNot::class => '~', Expr\PreInc::class => '++', Expr\PostInc::class => '++',
        Expr\PreDec::class => '--', Expr\PostDec::class => '--',
    ];

    /** @var list<int> bajt początku każdej linii */
    private array $lineStarts = [0];
    /** @var list<?string> pełne nazwy otaczających klas; null dla klasy anonimowej */
    private array $classes = [];
    private string $namespace = '';
    /** @var array<int, true> komentarze już zamienione na węzły */
    private array $seenComments = [];

    public function __construct(
        private readonly FileNode $file,
        private readonly string $source,
    ) {
        $offset = 0;
        while (($eol = strpos($source, "\n", $offset)) !== false) {
            $offset = $eol + 1;
            $this->lineStarts[] = $offset;
        }
    }

    /**
     * @param list<Stmt> $statements drzewo po przejściu NameResolver bez zamiany węzłów
     *
     * @return array<string, list<TreeNode>> dzieci węzła pliku według roli
     */
    public function build(array $statements): array
    {
        $holder = new TreeNode('file', null, [], [], new Range(0, strlen($this->source), 1, 1, 1, 1));
        $this->statements($holder, 'body', $statements);

        return $holder->roles;
    }

    /**
     * @param array<Node> $statements
     */
    private function statements(TreeNode $parent, string $role, array $statements): void
    {
        foreach ($statements as $statement) {
            $this->add($parent, $role, $statement);
        }
    }

    /**
     * @param array<?Node> $nodes
     * @param array<string, true> $access flagi zmiennych stojących bezpośrednio na tej pozycji
     */
    private function addAll(TreeNode $parent, string $role, array $nodes, array $access = self::READ): void
    {
        foreach ($nodes as $node) {
            $this->add($parent, $role, $node, $access);
        }
    }

    /**
     * Buduje węzeł dla węzła parsera i dopina go do rodzica w podanej roli.
     *
     * @param array<string, true> $access
     */
    private function add(TreeNode $parent, string $role, ?Node $n, array $access = self::READ): ?TreeNode
    {
        if ($n === null) {
            return null;
        }
        if ($n instanceof Stmt\Nop) {
            $this->comments($parent, $n, false);

            return null;
        }
        $declaration = $n instanceof Stmt\ClassLike || $n instanceof Node\FunctionLike || $n instanceof Stmt\Property
            || $n instanceof Stmt\ClassConst || $n instanceof Stmt\Const_ || $n instanceof Stmt\EnumCase
            || $n instanceof Node\Param || $n instanceof Stmt\Namespace_ || $n instanceof Stmt\TraitUse;
        $doc = $this->comments($parent, $n, $declaration);
        $node = $this->convert($n, $access);
        if ($node === null) {
            return null;
        }
        $parent->append($role, $node);
        if ($doc !== null) {
            $node->append('doc', $doc);
        }

        return $node;
    }

    /**
     * Komentarze węzła parsera stoją przed nim, więc należą do węzła otaczającego w roli `comments`.
     * Ostatni komentarz `/** *​/` przed deklaracją jest jej komentarzem dokumentującym.
     */
    private function comments(TreeNode $parent, Node $n, bool $declaration): ?TreeNode
    {
        $comments = $n->getComments();
        $doc = null;
        if ($declaration && $comments !== [] && end($comments) instanceof Comment\Doc) {
            $doc = array_pop($comments);
        }
        foreach ($comments as $comment) {
            $node = $this->comment($comment);
            if ($node !== null) {
                $parent->append('comments', $node);
            }
        }

        return $doc === null ? null : $this->comment($doc);
    }

    private function comment(Comment $comment): ?TreeNode
    {
        $start = $comment->getStartFilePos();
        if (isset($this->seenComments[$start])) {
            return null;
        }
        $this->seenComments[$start] = true;
        $isDoc = $comment instanceof Comment\Doc;
        $text = $comment->getText();
        $flags = str_starts_with($text, '/*') ? ['block' => true] : ['line' => true];
        if ($isDoc) {
            $flags['doc'] = true;
        }
        $node = new TreeNode($isDoc ? 'doc' : 'comment', null, $flags, [], $this->range($start, $comment->getEndFilePos()));
        $node->file = $this->file;
        $node->separator = '\\';

        return $node;
    }

    private function range(int $start, int $endInclusive): Range
    {
        $end = max($start, $endInclusive + 1);
        $startLine = $this->lineOf($start);
        // Linia końca to linia ostatniego bajtu zakresu (dokument 02, rozdział 2.2).
        $endLine = $this->lineOf(max($start, $end - 1));

        return new Range(
            $start,
            $end,
            $startLine,
            $start - $this->lineStarts[$startLine - 1] + 1,
            $endLine,
            $end - $this->lineStarts[$endLine - 1] + 1,
        );
    }

    private function lineOf(int $byte): int
    {
        $low = 0;
        $high = count($this->lineStarts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->lineStarts[$middle] <= $byte) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low + 1;
    }

    private function text(Node $n): string
    {
        return substr($this->source, $n->getStartFilePos(), $n->getEndFilePos() - $n->getStartFilePos() + 1);
    }

    /**
     * @param array<string, true>  $flags
     * @param array<string, mixed> $attrs
     * @param list<string>         $parents rodzaje nadrzędne rodzaju swoistego
     */
    private function node(string $kind, Node $n, ?string $name = null, array $flags = [], array $attrs = [], array $parents = []): TreeNode
    {
        $node = new TreeNode($kind, $name, $flags, array_filter($attrs, static fn (mixed $v): bool => $v !== null), $this->range($n->getStartFilePos(), $n->getEndFilePos()));
        $node->file = $this->file;
        $node->native = $n;
        $node->separator = '\\';
        $node->caseInsensitive = isset(self::CASE_INSENSITIVE[$kind]);
        $node->boundary = isset(self::BOUNDARY[$kind]);
        $node->kinds['php|' . $n->getType()] = true;
        foreach ($parents as $parent) {
            $node->kinds += CommonSchema::kindSet($parent);
        }

        return $node;
    }

    /**
     * @param array<string, true> $access
     */
    private function convert(Node $n, array $access): ?TreeNode
    {
        return match (true) {
            $n instanceof Stmt => $this->statement($n),
            $n instanceof Expr => $this->expression($n, $access),
            $n instanceof Node\Param => $this->param($n),
            $n instanceof Node\Arg => $this->arg($n),
            $n instanceof Node\Attribute => $this->annotation($n),
            $n instanceof Node\ArrayItem => $this->arrayItem($n, $access),
            $n instanceof Node\MatchArm => $this->matchArm($n),
            $n instanceof Node\Name, $n instanceof Node\Identifier, $n instanceof Node\ComplexType => $this->type($n),
            $n instanceof Node\ClosureUse => $this->expression($n->var, self::READ),
            $n instanceof Node\StaticVar => $this->staticVar($n),
            default => null,
        };
    }

    private function statement(Stmt $n): ?TreeNode
    {
        switch (true) {
            case $n instanceof Stmt\Namespace_:
                $name = $n->name?->toString();
                $node = $this->node('namespace', $n, $name, [], ['fqn' => $name ?? '']);
                if ($name !== null) {
                    $node->shortName = $n->name->getLast();
                }
                $outer = $this->namespace;
                $this->namespace = $name ?? '';
                $this->statements($node, 'body', $n->stmts);
                $this->namespace = $outer;

                return $node;
            case $n instanceof Stmt\Use_:
            case $n instanceof Stmt\GroupUse:
                $node = $this->node('use-group', $n, null, [], [], ['statement']);
                $prefix = $n instanceof Stmt\GroupUse ? $n->prefix->toString() . '\\' : '';
                foreach ($n->uses as $use) {
                    $fqn = $prefix . $use->name->toString();
                    $alias = $use->alias?->toString();
                    $import = $this->node('import', $use, $alias ?? $use->name->getLast(), [], ['fqn' => $fqn, 'alias' => $alias]);
                    $import->fullName = $fqn;
                    $node->append('items', $import);
                }

                return $node;
            case $n instanceof Stmt\ClassLike:
                return $this->classLike($n);
            case $n instanceof Stmt\ClassMethod:
            case $n instanceof Stmt\Function_:
                return $this->functionLike($n);
            case $n instanceof Stmt\Property:
                return $this->propertyGroup($n);
            case $n instanceof Stmt\ClassConst:
                $node = $this->node('const-group', $n);
                $this->annotations($node, $n->attrGroups);
                $modifiers = self::modifiers($n->flags);
                $flags = self::visibilityFlags($n->flags, true);
                if (($n->flags & Modifiers::FINAL) !== 0) {
                    $flags['final'] = true;
                }
                $this->add($node, 'type', $n->type);
                foreach ($n->consts as $const) {
                    $item = $this->node('const', $const, $const->name->toString(), $flags, [
                        'type' => $this->typeValue($n->type),
                        'visibility' => self::visibility($n->flags, true),
                        'value' => $this->text($const->value),
                        'modifiers' => $modifiers,
                    ]);
                    $class = end($this->classes);
                    $item->fullName = is_string($class) ? $class . '::' . $item->name : $item->name;
                    $item->attrs['fqn'] = $item->fullName;
                    $this->add($item, 'value', $const->value);
                    $node->append('items', $item);
                }

                return $node;
            case $n instanceof Stmt\Const_:
                $node = $this->node('const-group', $n, null, [], [], ['statement']);
                foreach ($n->consts as $const) {
                    $item = $this->node('const', $const, $const->name->toString(), [], ['value' => $this->text($const->value)]);
                    $item->fullName = isset($const->namespacedName) ? $const->namespacedName->toString() : $item->name;
                    $item->attrs['fqn'] = $item->fullName;
                    $this->add($item, 'value', $const->value);
                    $node->append('items', $item);
                }

                return $node;
            case $n instanceof Stmt\EnumCase:
                $node = $this->node('enum-case', $n, $n->name->toString(), [], [
                    'value' => $n->expr === null ? null : $this->text($n->expr),
                ]);
                $this->annotations($node, $n->attrGroups);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Stmt\TraitUse:
                $node = $this->node('trait-use', $n);
                $this->addAll($node, 'type', $n->traits);

                return $node;
            case $n instanceof Stmt\If_:
                $node = $this->node('if', $n);
                $this->add($node, 'cond', $n->cond);
                $this->statements($node, 'then', $n->stmts);
                foreach ($n->elseifs as $elseif) {
                    $this->comments($node, $elseif, false);
                    $branch = $this->node('elseif', $elseif);
                    $node->append('elseifs', $branch);
                    $this->add($branch, 'cond', $elseif->cond);
                    $this->statements($branch, 'then', $elseif->stmts);
                }
                if ($n->else !== null) {
                    $this->comments($node, $n->else, false);
                    $branch = $this->node('else', $n->else);
                    $node->append('else', $branch);
                    $this->statements($branch, 'body', $n->else->stmts);
                }

                return $node;
            case $n instanceof Stmt\Switch_:
                $node = $this->node('switch', $n);
                $this->add($node, 'subject', $n->cond);
                foreach ($n->cases as $case) {
                    $this->comments($node, $case, false);
                    $arm = $this->node('case', $case, null, $case->cond === null ? ['default' => true] : []);
                    $node->append('arms', $arm);
                    $this->add($arm, 'cond', $case->cond);
                    $this->statements($arm, 'body', $case->stmts);
                }

                return $node;
            case $n instanceof Stmt\For_:
                $node = $this->node('for', $n);
                $this->addAll($node, 'init', $n->init);
                $this->addAll($node, 'cond', $n->cond);
                $this->addAll($node, 'step', $n->loop);
                $this->statements($node, 'body', $n->stmts);

                return $node;
            case $n instanceof Stmt\Foreach_:
                $node = $this->node('foreach', $n);
                $this->add($node, 'subject', $n->expr);
                $this->add($node, 'key', $n->keyVar, self::WRITE);
                $this->add($node, 'value', $n->valueVar, self::WRITE);
                $this->statements($node, 'body', $n->stmts);

                return $node;
            case $n instanceof Stmt\While_:
                $node = $this->node('while', $n);
                $this->add($node, 'cond', $n->cond);
                $this->statements($node, 'body', $n->stmts);

                return $node;
            case $n instanceof Stmt\Do_:
                $node = $this->node('do', $n);
                $this->statements($node, 'body', $n->stmts);
                $this->add($node, 'cond', $n->cond);

                return $node;
            case $n instanceof Stmt\TryCatch:
                $node = $this->node('try', $n);
                $this->statements($node, 'body', $n->stmts);
                foreach ($n->catches as $catch) {
                    $this->comments($node, $catch, false);
                    $branch = $this->node('catch', $catch);
                    $node->append('catches', $branch);
                    $this->addAll($branch, 'type', $catch->types);
                    $this->add($branch, 'var', $catch->var, self::WRITE);
                    $this->statements($branch, 'body', $catch->stmts);
                }
                if ($n->finally !== null) {
                    $this->comments($node, $n->finally, false);
                    $branch = $this->node('finally', $n->finally);
                    $node->append('finally', $branch);
                    $this->statements($branch, 'body', $n->finally->stmts);
                }

                return $node;
            case $n instanceof Stmt\Return_:
                $node = $this->node('return', $n);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Stmt\Break_:
            case $n instanceof Stmt\Continue_:
                $node = $this->node($n instanceof Stmt\Break_ ? 'break' : 'continue', $n);
                $this->add($node, 'value', $n->num);

                return $node;
            case $n instanceof Stmt\Expression:
                $node = $this->node('expression-statement', $n);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Stmt\Block:
                $node = $this->node('block', $n);
                $this->statements($node, 'body', $n->stmts);

                return $node;
            case $n instanceof Stmt\Echo_:
                $node = $this->node('echo', $n, null, [], [], ['statement']);
                $this->addAll($node, 'value', $n->exprs);

                return $node;
            case $n instanceof Stmt\Global_:
                $node = $this->node('global', $n, null, [], [], ['statement']);
                $this->addAll($node, 'value', $n->vars);

                return $node;
            case $n instanceof Stmt\Static_:
                $node = $this->node('static-var', $n, null, [], [], ['statement']);
                $this->addAll($node, 'value', $n->vars);

                return $node;
            case $n instanceof Stmt\Unset_:
                $node = $this->node('unset', $n, null, [], [], ['statement']);
                $this->addAll($node, 'value', $n->vars);

                return $node;
            case $n instanceof Stmt\Declare_:
                $node = $this->node('declare', $n, null, [], [], ['statement']);
                foreach ($n->declares as $declare) {
                    $this->add($node, 'value', $declare->value);
                }
                $this->statements($node, 'body', $n->stmts ?? []);

                return $node;
            case $n instanceof Stmt\InlineHTML:
                return $this->node('inline-html', $n, null, [], [], ['statement']);
            default:
                return $this->fallback($n, 'statement');
        }
    }

    private function classLike(Stmt\ClassLike $n): TreeNode
    {
        $kind = match (true) {
            $n instanceof Stmt\Interface_ => 'interface',
            $n instanceof Stmt\Trait_ => 'trait',
            $n instanceof Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $name = $n->name?->toString();
        $fqn = isset($n->namespacedName) ? $n->namespacedName->toString() : null;
        $flags = [];
        $modifiers = [];
        $extends = null;
        $implements = [];
        if ($n instanceof Stmt\Class_) {
            $modifiers = self::modifiers($n->flags);
            foreach (['abstract' => Modifiers::ABSTRACT, 'final' => Modifiers::FINAL, 'readonly' => Modifiers::READONLY] as $flag => $bit) {
                if (($n->flags & $bit) !== 0) {
                    $flags[$flag] = true;
                }
            }
            if ($name === null) {
                $flags['anonymous'] = true;
            }
            $extends = $n->extends === null ? null : self::resolved($n->extends);
            $implements = array_map(self::resolved(...), $n->implements);
        } elseif ($n instanceof Stmt\Interface_) {
            $extends = array_map(self::resolved(...), $n->extends);
        } elseif ($n instanceof Stmt\Enum_) {
            $implements = array_map(self::resolved(...), $n->implements);
        }
        $uses = [];
        foreach ($n->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                $uses[] = self::resolved($trait);
            }
        }
        $node = $this->node($kind, $n, $name, $flags, [
            'fqn' => $fqn,
            'namespace' => $name === null ? null : $this->namespace,
            'extends' => $extends === [] ? null : $extends,
            'implements' => $implements,
            'uses' => $uses,
            'modifiers' => $modifiers,
        ] + ($n instanceof Stmt\Enum_ ? ['type' => $this->typeValue($n->scalarType)] : []));
        $node->fullName = $fqn ?? $name;
        $this->annotations($node, $n->attrGroups);
        if ($n instanceof Stmt\Class_) {
            $this->add($node, 'extends', $n->extends);
            $this->addAll($node, 'implements', $n->implements);
        } elseif ($n instanceof Stmt\Interface_) {
            $this->addAll($node, 'extends', $n->extends);
        } elseif ($n instanceof Stmt\Enum_) {
            $this->add($node, 'type', $n->scalarType);
            $this->addAll($node, 'implements', $n->implements);
        }
        $this->classes[] = $fqn;
        $this->statements($node, 'body', $n->stmts);
        array_pop($this->classes);

        return $node;
    }

    private function functionLike(Node\FunctionLike $n): TreeNode
    {
        $flags = [];
        $attrs = [
            'returns' => $this->typeValue($n->getReturnType()),
            'params' => count($n->getParams()),
        ];
        if ($n instanceof Stmt\ClassMethod) {
            $kind = 'method';
            $name = $n->name->toString();
            $flags = self::visibilityFlags($n->flags, true);
            foreach (['static' => Modifiers::STATIC, 'abstract' => Modifiers::ABSTRACT, 'final' => Modifiers::FINAL] as $flag => $bit) {
                if (($n->flags & $bit) !== 0) {
                    $flags[$flag] = true;
                }
            }
            $class = end($this->classes);
            $attrs['fqn'] = is_string($class) ? $class . '::' . $name : null;
            $attrs['visibility'] = self::visibility($n->flags, true);
            $attrs['modifiers'] = self::modifiers($n->flags);
        } elseif ($n instanceof Stmt\Function_) {
            $kind = 'function';
            $name = $n->name->toString();
            $attrs['fqn'] = isset($n->namespacedName) ? $n->namespacedName->toString() : $name;
        } else {
            $kind = 'closure';
            $name = null;
            if ($n instanceof Expr\ArrowFunction) {
                $flags['arrow'] = true;
            }
            if ($n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) {
                if ($n->static) {
                    $flags['static'] = true;
                }
            }
        }
        $node = $this->node($kind, $n, $name, $flags, $attrs);
        if (isset($attrs['fqn'])) {
            $node->fullName = $attrs['fqn'];
        }
        $this->annotations($node, $n->getAttrGroups());
        $index = 0;
        foreach ($n->getParams() as $param) {
            $child = $this->add($node, 'params', $param);
            if ($child !== null) {
                $child->attrs['index'] = ++$index;
            }
        }
        if ($n instanceof Expr\Closure) {
            $this->addAll($node, 'uses', $n->uses);
        }
        $this->add($node, 'returns', $n->getReturnType());
        if ($n instanceof Expr\ArrowFunction) {
            $this->add($node, 'body', $n->expr);
        } else {
            $this->statements($node, 'body', $n->getStmts() ?? []);
        }
        if (self::containsDirectly($node, 'yield')) {
            $node->flags['generator'] = true;
        }

        return $node;
    }

    /**
     * Czy węzeł ma potomka danego rodzaju w relacji `/`, czyli bez węzła granicznego po drodze.
     */
    private static function containsDirectly(TreeNode $node, string $kind): bool
    {
        foreach ($node->roles as $list) {
            foreach ($list as $child) {
                if ($child->kind === $kind || (!$child->boundary && self::containsDirectly($child, $kind))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function param(Node\Param $n): TreeNode
    {
        $flags = [];
        if ($n->variadic) {
            $flags['variadic'] = true;
        }
        if ($n->byRef) {
            $flags['by-ref'] = true;
        }
        if ($n->variadic || $n->default !== null) {
            $flags['optional'] = true;
        }
        if ($n->flags !== 0) {
            $flags['promoted'] = true;
            // Parametr promowany deklaruje właściwość: jej modyfikatory są flagami parametru.
            foreach (['public' => Modifiers::PUBLIC, 'protected' => Modifiers::PROTECTED, 'private' => Modifiers::PRIVATE, 'readonly' => Modifiers::READONLY] as $flag => $bit) {
                if (($n->flags & $bit) !== 0) {
                    $flags[$flag] = true;
                }
            }
        }
        if ($this->nullable($n->type, $n->default)) {
            $flags['nullable'] = true;
        }
        $name = $n->var instanceof Expr\Variable && is_string($n->var->name) ? $n->var->name : null;
        $node = $this->node('param', $n, $name, $flags, [
            'type' => $this->typeValue($n->type),
            'default' => $n->default === null ? null : $this->text($n->default),
            'modifiers' => $n->flags === 0 ? null : self::modifiers($n->flags),
            'visibility' => $n->flags === 0 ? null : self::visibility($n->flags, false),
        ]);
        $this->annotations($node, $n->attrGroups);
        $this->add($node, 'type', $n->type);
        $this->add($node, 'default', $n->default);

        return $node;
    }

    private function propertyGroup(Stmt\Property $n): TreeNode
    {
        $group = $this->node('property-group', $n);
        $this->annotations($group, $n->attrGroups);
        $this->add($group, 'type', $n->type);
        // Słowo `var` nie ustawia w php-parserze żadnej flagi widoczności; właściwość jest wtedy publiczna.
        $flags = self::visibilityFlags($n->flags, true);
        if (($n->flags & Modifiers::STATIC) !== 0) {
            $flags['static'] = true;
        }
        if (($n->flags & Modifiers::READONLY) !== 0) {
            $flags['readonly'] = true;
        }
        $modifiers = self::modifiers($n->flags);
        foreach ($n->props as $property) {
            $itemFlags = $flags;
            if ($this->nullable($n->type, $property->default)) {
                $itemFlags['nullable'] = true;
            }
            $item = $this->node('property', $property, $property->name->toString(), $itemFlags, [
                'type' => $this->typeValue($n->type),
                'visibility' => self::visibility($n->flags, true),
                'default' => $property->default === null ? null : $this->text($property->default),
                'modifiers' => $modifiers,
            ]);
            $this->add($item, 'default', $property->default);
            $group->append('items', $item);
        }

        return $group;
    }

    private function staticVar(Node\StaticVar $n): ?TreeNode
    {
        $node = $this->expression($n->var, self::WRITE);
        if ($node !== null) {
            $this->add($node, 'default', $n->default);
        }

        return $node;
    }

    private function arg(Node\Arg $n): TreeNode
    {
        $flags = [];
        if ($n->unpack) {
            $flags['spread'] = true;
        }
        if ($n->name !== null) {
            $flags['named'] = true;
        }
        $node = $this->node('arg', $n, $n->name?->toString(), $flags);
        $this->add($node, 'value', $n->value);

        return $node;
    }

    private function annotation(Node\Attribute $n): TreeNode
    {
        $full = self::resolved($n->name);
        $node = $this->node('annotation', $n, self::last($full), [], ['fqn' => $full, 'args' => count($n->args)]);
        $node->fullName = $full;
        $this->args($node, $n->args);

        return $node;
    }

    /**
     * @param array<Node\AttributeGroup> $groups
     */
    private function annotations(TreeNode $node, array $groups): void
    {
        foreach ($groups as $group) {
            $this->addAll($node, 'annotations', $group->attrs);
        }
    }

    /**
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     */
    private function args(TreeNode $node, array $args): void
    {
        $index = 0;
        foreach ($args as $arg) {
            if ($arg instanceof Node\Arg) {
                $child = $this->add($node, 'args', $arg);
                if ($child !== null) {
                    $child->attrs['index'] = ++$index;
                }
            }
        }
    }

    /**
     * @param array<string, true> $access
     */
    private function arrayItem(Node\ArrayItem $n, array $access): TreeNode
    {
        $flags = [];
        if ($n->unpack) {
            $flags['spread'] = true;
        }
        if ($n->byRef) {
            $flags['by-ref'] = true;
        }
        $node = $this->node('array-item', $n, null, $flags);
        $this->add($node, 'key', $n->key);
        $this->add($node, 'value', $n->value, $access);

        return $node;
    }

    private function matchArm(Node\MatchArm $n): TreeNode
    {
        $node = $this->node('case', $n, null, $n->conds === null ? ['default' => true] : []);
        $this->addAll($node, 'cond', $n->conds ?? []);
        $this->add($node, 'body', $n->body);

        return $node;
    }

    private function type(Node $n): TreeNode
    {
        $full = $n instanceof Node\Name ? self::resolved($n) : $this->text($n);
        $node = $this->node('type', $n, $n instanceof Node\Name ? self::last($full) : $full);
        $node->fullName = $full;

        return $node;
    }

    /**
     * @param array<string, true> $access
     */
    private function expression(Expr $n, array $access): ?TreeNode
    {
        switch (true) {
            case $n instanceof Expr\Variable:
                $node = $this->node('variable', $n, is_string($n->name) ? $n->name : null, $access);
                if ($n->name instanceof Expr) {
                    $this->add($node, 'value', $n->name);
                }

                return $node;
            case $n instanceof Expr\FuncCall:
                return $this->functionCall($n);
            case $n instanceof Expr\MethodCall:
            case $n instanceof Expr\NullsafeMethodCall:
                $flags = ['method' => true];
                if ($n instanceof Expr\NullsafeMethodCall) {
                    $flags['nullsafe'] = true;
                }
                $name = $n->name instanceof Node\Identifier ? $n->name->toString() : null;
                if ($name === null) {
                    $flags['dynamic'] = true;
                }
                $node = $this->call($n, $name, $flags, []);
                $this->add($node, 'receiver', $n->var);
                if ($n->name instanceof Expr) {
                    $this->add($node, 'callee', $n->name);
                }
                $this->args($node, $n->args);

                return $node;
            case $n instanceof Expr\StaticCall:
                $flags = ['static' => true];
                $name = $n->name instanceof Node\Identifier ? $n->name->toString() : null;
                $class = $n->class instanceof Node\Name ? self::resolved($n->class) : null;
                if ($name === null || $class === null) {
                    $flags['dynamic'] = true;
                }
                $node = $this->call($n, $name, $flags, [
                    'class' => $class,
                    'fqn' => $class !== null && $name !== null ? $class . '::' . $name : null,
                ]);
                if ($n->class instanceof Expr) {
                    $this->add($node, 'receiver', $n->class);
                }
                if ($n->name instanceof Expr) {
                    $this->add($node, 'callee', $n->name);
                }
                $this->args($node, $n->args);

                return $node;
            case $n instanceof Expr\New_:
                $flags = ['new' => true];
                $class = $n->class instanceof Node\Name ? self::resolved($n->class) : null;
                if ($n->class instanceof Expr) {
                    $flags['dynamic'] = true;
                }
                $node = $this->call($n, $class === null ? null : self::last($class), $flags, ['class' => $class, 'fqn' => $class]);
                if ($n->class instanceof Expr || $n->class instanceof Stmt\Class_) {
                    $this->add($node, 'callee', $n->class);
                }
                $this->args($node, $n->args);

                return $node;
            case $n instanceof Expr\Assign:
            case $n instanceof Expr\AssignRef:
            case $n instanceof Expr\AssignOp:
                $op = match (true) {
                    $n instanceof Expr\Assign => '=',
                    $n instanceof Expr\AssignRef => '=&',
                    default => self::assignOperator($n),
                };
                $node = $this->node('assign', $n, null, [], ['op' => $op]);
                $this->add($node, 'left', $n->var, $n instanceof Expr\AssignOp ? self::READ_WRITE : self::WRITE);
                $this->add($node, 'right', $n->expr);

                return $node;
            case $n instanceof Expr\BinaryOp:
                $node = $this->node('binary', $n, null, [], ['op' => $n->getOperatorSigil()]);
                $this->add($node, 'left', $n->left);
                $this->add($node, 'right', $n->right);

                return $node;
            case isset(self::UNARY[$n::class]):
                $op = self::UNARY[$n::class];
                $node = $this->node('unary', $n, null, [], ['op' => $op]);
                $this->add($node, 'value', $n->expr ?? $n->var, $op === '++' || $op === '--' ? self::READ_WRITE : self::READ);

                return $node;
            case $n instanceof Expr\Ternary:
                $node = $this->node('ternary', $n);
                $this->add($node, 'cond', $n->cond);
                $this->add($node, 'then', $n->if);
                $this->add($node, 'else', $n->else);

                return $node;
            case $n instanceof Expr\Match_:
                $node = $this->node('match', $n);
                $this->add($node, 'subject', $n->cond);
                $this->addAll($node, 'arms', $n->arms);

                return $node;
            case $n instanceof Expr\PropertyFetch:
            case $n instanceof Expr\NullsafePropertyFetch:
            case $n instanceof Expr\StaticPropertyFetch:
                $name = $n->name instanceof Node\Identifier ? $n->name->toString() : null;
                $flags = $n instanceof Expr\StaticPropertyFetch ? ['static' => true] : [];
                if ($n instanceof Expr\NullsafePropertyFetch) {
                    $flags['nullsafe'] = true;
                }
                $node = $this->node('member', $n, $name, $flags + $access);
                if ($n instanceof Expr\StaticPropertyFetch) {
                    if ($n->class instanceof Expr) {
                        $this->add($node, 'receiver', $n->class);
                    } else {
                        $node->attrs['class'] = self::resolved($n->class);
                    }
                } else {
                    $this->add($node, 'receiver', $n->var);
                }
                if ($n->name instanceof Expr) {
                    $this->add($node, 'callee', $n->name);
                }

                return $node;
            case $n instanceof Expr\ArrayDimFetch:
                $node = $this->node('index', $n);
                $this->add($node, 'receiver', $n->var);
                $this->add($node, 'key', $n->dim);

                return $node;
            case $n instanceof Scalar\String_:
                $heredoc = in_array($n->getAttribute('kind'), [Scalar\String_::KIND_HEREDOC, Scalar\String_::KIND_NOWDOC], true);

                return $this->node('string', $n, null, [], ['value' => $n->value], $heredoc ? ['heredoc'] : []);
            case $n instanceof Scalar\InterpolatedString:
                $heredoc = $n->getAttribute('kind') === Scalar\String_::KIND_HEREDOC;
                $node = $this->node('string', $n, null, ['interpolated' => true], [], $heredoc ? ['heredoc'] : []);
                foreach ($n->parts as $part) {
                    if ($part instanceof Expr) {
                        $this->add($node, 'value', $part);
                    }
                }

                return $node;
            case $n instanceof Scalar\Int_:
                return $this->node('int', $n, null, [], ['value' => $n->value]);
            case $n instanceof Scalar\Float_:
                return $this->node('float', $n, null, [], ['value' => $n->value]);
            case $n instanceof Expr\Array_:
                $node = $this->node('array', $n, null, [], ['value' => $this->text($n)]);
                $this->addAll($node, 'items', $n->items, $access);

                return $node;
            case $n instanceof Expr\List_:
                $node = $this->fallbackNode($n, 'expression');
                $this->addAll($node, 'items', $n->items, $access);

                return $node;
            case $n instanceof Expr\ConstFetch:
                $lower = strtolower($n->name->toString());
                if ($lower === 'true' || $lower === 'false') {
                    return $this->node('bool', $n, null, [], ['value' => $lower]);
                }
                if ($lower === 'null') {
                    return $this->node('null', $n, null, [], ['value' => 'null']);
                }

                return $this->fallback($n, 'expression');
            case $n instanceof Expr\Cast:
                $node = $this->node('cast', $n);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Expr\Closure:
            case $n instanceof Expr\ArrowFunction:
                return $this->functionLike($n);
            case $n instanceof Expr\Throw_:
                $node = $this->node('throw', $n);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Expr\Yield_:
                $node = $this->node('yield', $n);
                $this->add($node, 'key', $n->key);
                $this->add($node, 'value', $n->value);

                return $node;
            case $n instanceof Expr\YieldFrom:
                $node = $this->node('yield', $n, null, ['from' => true]);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Expr\Include_:
                $node = $this->node('include', $n, null, [], [], ['expression']);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Expr\Exit_:
                $node = $this->node('exit', $n, null, [], [], ['expression']);
                $this->add($node, 'value', $n->expr);

                return $node;
            case $n instanceof Expr\Isset_:
                $node = $this->node('isset', $n, null, [], [], ['expression']);
                $this->addAll($node, 'value', $n->vars);

                return $node;
            case $n instanceof Expr\Empty_:
                $node = $this->node('empty', $n, null, [], [], ['expression']);
                $this->add($node, 'value', $n->expr);

                return $node;
            default:
                return $this->fallback($n, 'expression');
        }
    }

    private function functionCall(Expr\FuncCall $n): TreeNode
    {
        $flags = ['function' => true];
        $name = null;
        $fqn = null;
        if ($n->name instanceof Node\Name) {
            $resolved = $n->name->getAttribute('resolvedName');
            if ($resolved instanceof Node\Name) {
                $fqn = $resolved->toString();
            } else {
                // Nazwa bez kwalifikacji w przestrzeni nazw, bez `use function`: PHP rozstrzyga ją
                // w czasie wykonania, więc fqn jest nazwą globalną (dokument 02, rozdział 2.6).
                $fqn = $n->name->toString();
                if ($n->name->hasAttribute('namespacedName')) {
                    $flags['ambiguous-namespace'] = true;
                }
            }
            $name = self::last($fqn);
        } else {
            $flags['dynamic'] = true;
        }
        $node = $this->call($n, $name, $flags, ['fqn' => $fqn]);
        if ($n->name instanceof Expr) {
            $this->add($node, 'callee', $n->name);
        }
        $this->args($node, $n->args);

        return $node;
    }

    /**
     * @param array<string, true>  $flags
     * @param array<string, mixed> $attrs
     */
    private function call(Expr\CallLike $n, ?string $name, array $flags, array $attrs): TreeNode
    {
        if ($n->isFirstClassCallable()) {
            $flags['callable-ref'] = true;
            $attrs['args'] = 0;
        } else {
            $attrs['args'] = count($n->getArgs());
        }
        $node = $this->node('call', $n, $name, $flags, $attrs);
        $node->fullName = $attrs['fqn'] ?? $name;

        return $node;
    }

    /**
     * Węzeł parsera bez rodzaju w schemacie: rodzajem jest nazwa natywna.
     */
    private function fallback(Node $n, string $parent): TreeNode
    {
        $node = $this->fallbackNode($n, $parent);
        foreach ($n->getSubNodeNames() as $property) {
            $value = $n->$property;
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Expr || $child instanceof Stmt || $child instanceof Node\Arg) {
                    $this->add($node, $child instanceof Node\Arg ? 'args' : 'value', $child);
                }
            }
        }

        return $node;
    }

    private function fallbackNode(Node $n, string $parent): TreeNode
    {
        $name = null;
        if (property_exists($n, 'name') && ($n->name instanceof Node\Name || $n->name instanceof Node\Identifier)) {
            $name = $n->name->toString();
        }

        return $this->node('php|' . $n->getType(), $n, $name, [], [], [$parent]);
    }

    private function typeValue(?Node $type): ?CompositeValue
    {
        if ($type === null) {
            return null;
        }
        $parts = match (true) {
            $type instanceof Node\NullableType => [$this->text($type->type), 'null'],
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_map($this->text(...), $type->types),
            default => [$this->text($type)],
        };

        return new CompositeValue($this->text($type), $parts);
    }

    /**
     * Typ dopuszcza null: `?T`, unia ze składową null, `mixed`, samodzielny `null`
     * albo typ z wartością domyślną null (dokument 02, rozdział 2.6). Brak typu nie daje flagi.
     */
    private function nullable(?Node $type, ?Expr $default): bool
    {
        if ($type === null) {
            return false;
        }
        if ($default instanceof Expr\ConstFetch && strtolower($default->name->toString()) === 'null') {
            return true;
        }
        foreach ($this->typeValue($type)->parts ?? [] as $part) {
            if (in_array(strtolower($part), ['null', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function resolved(Node\Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        // Nazwy self, static i parent nie są rozwiązywane (dokument 02, rozdział 2.6).
        return $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
    }

    private static function last(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }

    private static function assignOperator(Expr\AssignOp $n): string
    {
        return match ($n::class) {
            Expr\AssignOp\Plus::class => '+=', Expr\AssignOp\Minus::class => '-=', Expr\AssignOp\Mul::class => '*=',
            Expr\AssignOp\Div::class => '/=', Expr\AssignOp\Concat::class => '.=', Expr\AssignOp\Mod::class => '%=',
            Expr\AssignOp\Pow::class => '**=', Expr\AssignOp\BitwiseAnd::class => '&=', Expr\AssignOp\BitwiseOr::class => '|=',
            Expr\AssignOp\BitwiseXor::class => '^=', Expr\AssignOp\ShiftLeft::class => '<<=',
            Expr\AssignOp\ShiftRight::class => '>>=', Expr\AssignOp\Coalesce::class => '??=',
            default => '=',
        };
    }

    /**
     * Modyfikatory zapisane w źródle (atrybut `modifiers`).
     *
     * @return list<string>
     */
    private static function modifiers(int $flags): array
    {
        $names = [];
        foreach ([
            'public' => Modifiers::PUBLIC, 'protected' => Modifiers::PROTECTED, 'private' => Modifiers::PRIVATE,
            'static' => Modifiers::STATIC, 'abstract' => Modifiers::ABSTRACT, 'final' => Modifiers::FINAL,
            'readonly' => Modifiers::READONLY,
        ] as $name => $bit) {
            if (($flags & $bit) !== 0) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private static function visibility(int $flags, bool $defaultPublic): ?string
    {
        return match (true) {
            ($flags & Modifiers::PRIVATE) !== 0 => 'private',
            ($flags & Modifiers::PROTECTED) !== 0 => 'protected',
            ($flags & Modifiers::PUBLIC) !== 0 || $defaultPublic => 'public',
            default => null,
        };
    }

    /**
     * @return array<string, true>
     */
    private static function visibilityFlags(int $flags, bool $defaultPublic): array
    {
        $visibility = self::visibility($flags, $defaultPublic);

        return $visibility === null ? [] : [$visibility => true];
    }
}
