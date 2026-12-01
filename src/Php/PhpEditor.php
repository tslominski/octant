<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Build\Fragment;
use Octant\Edit\Directive;
use Octant\Edit\EditBatch;
use Octant\Edit\EditError;
use Octant\Edit\Editor;
use Octant\Edit\MutationSession;
use Octant\Edit\SourceText;
use Octant\Edit\Template;
use Octant\Edit\TreeMutator;
use Octant\Hit;
use Octant\Language\Version;
use Octant\Schema\CommonSchema;
use Octant\Tree\TreeNode;
use Octant\Workspace\FileNode;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;
use Octant\Edit\EditErrorCode;
use Octant\Edit\Op;

/**
 * Edytor PHP: tłumaczy dyrektywy na edycje tekstowe (dokument 03, rozdziały 4.1 i 5.1)
 * i sprawdza wynik zatwierdzenia (rozdział 5.3, krok 5).
 */
final class PhpEditor implements Editor, TreeMutator
{
    private const VISIBILITY = ['public' => true, 'protected' => true, 'private' => true];
    /** Kolejność modyfikatorów: `abstract` albo `final`, widoczność, `static`, `readonly`. */
    private const MODIFIER_RANK = [
        'abstract' => 0, 'final' => 0, 'public' => 1, 'protected' => 1, 'private' => 1, 'var' => 1, 'static' => 2, 'readonly' => 3,
    ];
    private const MODIFIERS_OF = [
        'class' => ['abstract', 'final', 'readonly'],
        'method' => ['final', 'static', 'public', 'protected', 'private'],
        'property' => ['static', 'readonly', 'public', 'protected', 'private'],
        'const' => ['final', 'public', 'protected', 'private'],
        'closure' => ['static'],
        'param' => ['readonly', 'public', 'protected', 'private'],
    ];
    private const BODY_ROLE = [
        'if' => 'then', 'elseif' => 'then', 'call' => 'args', 'array' => 'items', 'annotation' => 'args',
        'function' => 'body', 'method' => 'body', 'closure' => 'body',
        'class' => 'body', 'interface' => 'body', 'trait' => 'body', 'enum' => 'body',
        'else' => 'body', 'while' => 'body', 'for' => 'body', 'foreach' => 'body', 'do' => 'body',
        'try' => 'body', 'catch' => 'body', 'finally' => 'body', 'namespace' => 'body', 'block' => 'body', 'case' => 'body',
    ];
    private const LIST_ROLES = ['params' => true, 'args' => true, 'items' => true, 'annotations' => true, 'uses' => true, 'arms' => true];
    private const PRIMARY = [
        'variable' => true, 'string' => true, 'int' => true, 'float' => true, 'bool' => true, 'null' => true,
        'call' => true, 'member' => true, 'index' => true, 'array' => true,
        'php|Expr_ConstFetch' => true, 'php|Expr_ClassConstFetch' => true,
    ];
    private const TRAILING_COMMENT = '~\A[ \t]*(?:(?://|#(?!\[)).*|/\*.*\*/[ \t]*)?\z~s';

    /** @var \WeakMap<FileNode, PhpTokens> */
    private \WeakMap $tokens;
    /** @var \WeakMap<FileNode, string> */
    private \WeakMap $units;

    public function __construct(
        private readonly PhpLanguage $language,
        private readonly PhpSchema $schema,
    ) {
        $this->tokens = new \WeakMap();
        $this->units = new \WeakMap();
    }

    public function mutation(FileNode $file): MutationSession
    {
        $content = $file->content();
        // Ta sama kolejność prób co przy parsowaniu migawki: węzły obu drzew mają wtedy te same zakresy.
        try {
            [$statements, $tokens] = $this->language->native($content, (string) $file->langVersion);
        } catch (Error) {
            try {
                [$statements, $tokens] = $this->language->native($content, (string) $file->langVersionMax);
            } catch (Error $error) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Plik nie parsuje się: %s', $error->getMessage()), $file->path);
            }
        }
        $unit = $this->indentUnit($file);
        $printer = new Standard([
            'newline' => SourceText::eol($content),
            // Drukarka przyjmuje same spacje albo jeden tabulator.
            'indent' => str_contains($unit, "\t") ? "\t" : (trim($unit, ' ') === '' && $unit !== '' ? $unit : '    '),
            'phpVersion' => $this->language->parserVersion((string) $file->langVersion),
        ]);

        return new PhpMutation($file->path, $content, $statements, $tokens, $printer);
    }

    public function translate(Hit $hit, Directive $directive, EditBatch $batch): void
    {
        $node = $hit->node;
        if ($node->file === null) {
            throw self::notApplicable($directive, $node);
        }
        switch ($directive->op) {
            case Op::Rename:
                $this->rename($node, $directive, $batch);
                break;
            case Op::Attr:
                $this->attr($node, $directive, $batch);
                break;
            case Op::AddFlag:
            case Op::RemoveFlag:
            case Op::ToggleFlag:
                $this->flag($node, $directive, $batch);
                break;
            case Op::ReplaceWith:
            case Op::Wrap:
                $start = $this->declarationStart($node);
                $text = $this->content($directive, $hit, SourceText::indentAt($this->source($node), $start), true);
                $batch->replace($node, $start, $node->range()->endByte, $text);
                break;
            case Op::Remove:
                $this->remove($node, $directive, $batch);
                break;
            case Op::Before:
            case Op::After:
                $this->beside($hit, $node, $directive, $directive->op === Op::Before, $batch);
                break;
            case Op::Prepend:
            case Op::Append:
                $this->into($hit, $directive, $directive->op === Op::Prepend, $batch);
                break;
            case Op::Unwrap:
                $this->unwrap($node, $directive, $batch);
                break;
            case Op::AddImport:
                $this->addImport($node, $directive, $batch);
                break;
            default:
                throw self::notApplicable($directive, $node);
        }
    }

    // --- rename -----------------------------------------------------------------------------

    private function rename(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $name = (string) $directive->value;
        $n = $node->native;
        $target = match (true) {
            $n instanceof Stmt\Function_, $n instanceof Stmt\ClassMethod, $n instanceof Stmt\ClassLike,
            $n instanceof Stmt\EnumCase, $n instanceof Node\Const_, $n instanceof Node\Arg => $n->name,
            $n instanceof Node\Param => $n->var instanceof Expr\Variable && is_string($n->var->name) ? $n->var : null,
            $n instanceof Node\PropertyItem => $n->name,
            $n instanceof Expr\Variable => is_string($n->name) ? $n : null,
            $n instanceof Expr\FuncCall => $n->name instanceof Node\Name ? $n->name : null,
            $n instanceof Expr\MethodCall, $n instanceof Expr\NullsafeMethodCall, $n instanceof Expr\StaticCall,
            $n instanceof Expr\PropertyFetch, $n instanceof Expr\NullsafePropertyFetch,
            $n instanceof Expr\StaticPropertyFetch => $n->name instanceof Node\Identifier ? $n->name : null,
            $n instanceof Expr\New_ => $n->class instanceof Node\Name ? $n->class : null,
            $n instanceof Node\UseItem => $n->alias ?? $n->name,
            $n instanceof Stmt\Namespace_, $n instanceof Node\Attribute => $n->name,
            $n instanceof Node\Name, $n instanceof Node\Identifier => $n,
            default => null,
        };
        if (!$target instanceof Node) {
            throw self::notApplicable($directive, $node);
        }
        $source = $this->source($node);
        $start = $target->getStartFilePos();
        $end = $target->getEndFilePos() + 1;
        if ($source[$start] === '$') {
            // Nazwa zmiennej, parametru i właściwości nie zawiera znaku `$` (dokument 02, rozdział 3.3).
            $start++;
        } elseif ($target instanceof Node\Name && !$n instanceof Stmt\Namespace_) {
            // Nazwa kwalifikowana: zmienia się ostatni segment.
            $separator = strrpos(substr($source, $start, $end - $start), '\\');
            $start += $separator === false ? 0 : $separator + 1;
        }
        self::change($batch, $node, $source, $start, $end, $name);
    }

    // --- attr -------------------------------------------------------------------------------

    private function attr(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $value = $directive->value;
        if ($directive->key === 'extends' || $directive->key === 'implements') {
            $this->attrNames($node, $directive, $batch);

            return;
        }
        if ($value !== null && !is_scalar($value)) {
            throw new \InvalidArgumentException(sprintf('Wartość atrybutu "%s" musi być tekstem albo null.', (string) $directive->key));
        }
        $value = $value === null ? null : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        match ($directive->key) {
            'type' => $this->attrType($node, $directive, $value, $batch),
            'returns' => $this->attrReturns($node, $directive, $value, $batch),
            'visibility' => $this->attrVisibility($node, $directive, $value, $batch),
            'default' => $this->attrDefault($node, $directive, $value, $batch),
            'value' => $this->attrValue($node, $directive, $value, $batch),
            default => throw self::notApplicable($directive, $node),
        };
    }

    /**
     * Klauzula `extends` albo `implements` deklaracji klasy, interfejsu i wyliczenia: napis albo lista
     * nazw ustawia klauzulę, null ją usuwa.
     */
    private function attrNames(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $n = $node->native;
        $key = (string) $directive->key;
        $value = $directive->value;
        if ($value !== null && !is_string($value) && !is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Wartość atrybutu "%s" musi być nazwą, listą nazw albo null.', $key));
        }
        if (!($n instanceof Stmt\Class_ || $n instanceof Stmt\Interface_ || $n instanceof Stmt\Enum_) || $n->name === null) {
            throw self::notApplicable($directive, $node);
        }
        $anchor = $n->name->getEndFilePos() + 1;
        if ($key === 'extends') {
            if ($n instanceof Stmt\Enum_) {
                throw self::notApplicable($directive, $node);
            }
            $current = $n instanceof Stmt\Class_ ? ($n->extends === null ? [] : [$n->extends]) : $n->extends;
        } else {
            if ($n instanceof Stmt\Interface_) {
                throw self::notApplicable($directive, $node);
            }
            $current = $n->implements;
            if ($n instanceof Stmt\Class_ && $n->extends !== null) {
                $anchor = $n->extends->getEndFilePos() + 1;
            } elseif ($n instanceof Stmt\Enum_ && $n->scalarType !== null) {
                $anchor = $n->scalarType->getEndFilePos() + 1;
            }
        }
        $names = is_array($value)
            ? array_values(array_map(static fn (mixed $name): string => trim((string) $name), $value))
            : ($value === null ? [] : array_map(trim(...), explode(',', $value)));
        if (in_array('', $names, true) || ($key === 'extends' && $n instanceof Stmt\Class_ && count($names) > 1)) {
            throw self::notApplicable($directive, $node);
        }
        $source = $this->source($node);
        if ($current === []) {
            if ($names !== []) {
                // `extends` i `implements` wstawiane w tym samym punkcie: `extends` stoi pierwsze niezależnie od kolejności dyrektyw.
                $batch->insert($node, $anchor, sprintf(' %s %s', $key, implode(', ', $names)), $key === 'extends' ? -1 : 0);
            }

            return;
        }
        $first = $current[0]->getStartFilePos();
        $end = $current[count($current) - 1]->getEndFilePos() + 1;
        if ($names === []) {
            $batch->replace($node, $anchor, $end, '');

            return;
        }
        $written = array_map(static fn (Node\Name $name): string => substr($source, $name->getStartFilePos(), $name->getEndFilePos() + 1 - $name->getStartFilePos()), $current);
        if ($written !== $names) {
            $batch->replace($node, $first, $end, implode(', ', $names));
        }
    }

    private function attrType(TreeNode $node, Directive $directive, ?string $value, EditBatch $batch): void
    {
        $n = $node->native;
        $source = $this->source($node);
        $since = null;
        if ($n instanceof Node\Param) {
            $type = $n->type;
            $position = 'param';
        } elseif ($n instanceof Node\PropertyItem) {
            $group = $this->soleGroup($node, $directive);
            $type = $group->type;
            $position = 'property';
            $since = '7.4';
        } elseif ($n instanceof Node\Const_ && $node->parent?->native instanceof Stmt\ClassConst) {
            $group = $this->soleGroup($node, $directive);
            $type = $group->type;
            $position = 'const';
            $since = '8.3';
        } else {
            throw self::notApplicable($directive, $node);
        }
        if ($value === null) {
            if ($type !== null) {
                $batch->replace($node, $type->getStartFilePos(), SourceText::skipWhitespace($source, $type->getEndFilePos() + 1), '');
            }

            return;
        }
        $this->requireVersion($node, self::newest($since, $this->schema->typeSince($value, $position)), sprintf('typ "%s"', $value));
        if ($type !== null) {
            self::change($batch, $node, $source, $type->getStartFilePos(), $type->getEndFilePos() + 1, $value);

            return;
        }
        if ($position === 'const') {
            // Bezpośrednio po słowie `const` i białych znakach po nim.
            $tokens = $this->tokens($node);
            $at = $tokens->pos($tokens->next($this->modifierZone($node)[1]));
        } else {
            $at = $this->tokens($node)->pos($this->modifierZone($node)[1]);
        }
        $batch->insert($node, $at, $value . ' ');
    }

    private function attrReturns(TreeNode $node, Directive $directive, ?string $value, EditBatch $batch): void
    {
        $n = $node->native;
        if (!$n instanceof Node\FunctionLike) {
            throw self::notApplicable($directive, $node);
        }
        $source = $this->source($node);
        $type = $n->getReturnType();
        if ($value === null) {
            if ($type !== null) {
                $batch->replace($node, $this->afterSignature($node), $type->getEndFilePos() + 1, '');
            }

            return;
        }
        $this->requireVersion($node, $this->schema->typeSince($value, 'returns'), sprintf('typ zwracany "%s"', $value));
        if ($type !== null) {
            self::change($batch, $node, $source, $type->getStartFilePos(), $type->getEndFilePos() + 1, $value);
        } else {
            $batch->insert($node, $this->afterSignature($node), ': ' . $value);
        }
    }

    private function attrVisibility(TreeNode $node, Directive $directive, ?string $value, EditBatch $batch): void
    {
        if (!isset(self::MODIFIERS_OF[$node->kind]) || !in_array('public', self::MODIFIERS_OF[$node->kind], true)) {
            throw self::notApplicable($directive, $node);
        }
        if ($value !== null && !isset(self::VISIBILITY[$value])) {
            throw new \InvalidArgumentException(sprintf('Nieznana widoczność "%s".', $value));
        }
        $this->requireClassMember($node, $directive);
        if ($value !== null) {
            $batch->flagChange($node, $value, true, fn () => $this->addModifier($node, $value, $batch));

            return;
        }
        [$modifiers] = $this->modifierZone($node);
        foreach ([...array_keys(self::VISIBILITY), 'var'] as $modifier) {
            if (isset($modifiers[$modifier])) {
                $batch->flagChange($node, $modifier, false, fn () => $this->removeModifier($node, $directive, $modifier, $batch));
            }
        }
    }

    private function attrDefault(TreeNode $node, Directive $directive, ?string $value, EditBatch $batch): void
    {
        $n = $node->native;
        if ($n instanceof Node\Param) {
            $nameEnd = $n->var->getEndFilePos() + 1;
        } elseif ($n instanceof Node\PropertyItem) {
            $nameEnd = $n->name->getEndFilePos() + 1;
        } else {
            throw self::notApplicable($directive, $node);
        }
        $this->assigned($node, $nameEnd, $n->default, $value, $batch);
    }

    private function attrValue(TreeNode $node, Directive $directive, ?string $value, EditBatch $batch): void
    {
        $n = $node->native;
        if ($n instanceof Node\Const_ && $value !== null) {
            $this->assigned($node, $n->name->getEndFilePos() + 1, $n->value, $value, $batch);
        } elseif ($n instanceof Stmt\EnumCase) {
            $this->assigned($node, $n->name->getEndFilePos() + 1, $n->expr, $value, $batch);
        } else {
            throw self::notApplicable($directive, $node);
        }
    }

    /**
     * Wartość po znaku `=`: zastąpienie wyrażenia, wstawienie ` = x` po nazwie albo usunięcie ` = wartość`.
     */
    private function assigned(TreeNode $node, int $nameEnd, ?Expr $current, ?string $value, EditBatch $batch): void
    {
        if ($value === null) {
            if ($current !== null) {
                $batch->replace($node, $nameEnd, $current->getEndFilePos() + 1, '');
            }
        } elseif ($current !== null) {
            self::change($batch, $node, $this->source($node), $current->getStartFilePos(), $current->getEndFilePos() + 1, $value);
        } else {
            $batch->insert($node, $nameEnd, ' = ' . $value);
        }
    }

    // --- flagi ------------------------------------------------------------------------------

    private function flag(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $flag = (string) $directive->value;
        // `abstract` na metodzie wymaga dodania albo usunięcia ciała (dokument 03, rozdział 4.1).
        if (!in_array($flag, self::MODIFIERS_OF[$node->kind] ?? [], true)) {
            throw self::notApplicable($directive, $node);
        }
        $this->requireClassMember($node, $directive);
        $present = isset($this->modifierZone($node)[0][$flag]);
        $add = $directive->op === Op::AddFlag || ($directive->op === Op::ToggleFlag && !$present);
        $batch->flagChange($node, $flag, $add, function () use ($add, $present, $node, $flag, $directive, $batch): void {
            if ($add) {
                $this->addModifier($node, $flag, $batch);
            } elseif ($present) {
                $this->removeModifier($node, $directive, $flag, $batch);
            }
        });
    }

    public function flagEdits(TreeNode $node, array $add, array $remove): array
    {
        $clash = array_intersect($add, $remove);
        if ($clash !== []) {
            throw new EditError(EditErrorCode::EditConflict, sprintf('Modyfikator "%s" jest w jednym zatwierdzeniu dodawany i usuwany (linia %d).', reset($clash), $node->range()->startLine), $node->file?->path);
        }
        $visibility = array_values(array_filter($add, static fn (string $flag): bool => isset(self::VISIBILITY[$flag])));
        if (count($visibility) > 1) {
            throw new EditError(EditErrorCode::EditConflict, sprintf('Jedno zatwierdzenie ustawia dwie widoczności: %s (linia %d).', implode(', ', $visibility), $node->range()->startLine), $node->file?->path);
        }
        $tokens = $this->tokens($node);
        [$modifiers, $at] = $this->modifierZone($node);
        $edits = [];
        $insert = [];
        $left = $modifiers;
        $replaced = null;
        foreach ($add as $flag) {
            if (isset($modifiers[$flag])) {
                continue;
            }
            if (isset(self::VISIBILITY[$flag])) {
                foreach ([...array_keys(self::VISIBILITY), 'var'] as $other) {
                    if (isset($modifiers[$other])) {
                        $edits[] = [$tokens->pos($modifiers[$other]), $tokens->end($modifiers[$other]), $flag];
                        $replaced = $other;
                        continue 2;
                    }
                }
                // Brak modyfikatora oznacza już tę widoczność: stan docelowy równy faktycznemu.
                if (isset($node->flags[$flag])) {
                    continue;
                }
            }
            $insert[] = $flag;
        }
        foreach ($remove as $flag) {
            if ($flag === $replaced || !isset($modifiers[$flag])) {
                continue;
            }
            $index = $modifiers[$flag];
            $edits[] = [$tokens->pos($index), $tokens->pos($tokens->next($index)), ''];
            unset($left[$flag]);
        }
        if ($node->kind === 'property' && $left === [] && $insert === []) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Deklaracja właściwości w linii %d zostałaby bez modyfikatora.', $node->range()->startLine), $node->file?->path);
        }
        usort($insert, static fn (string $a, string $b): int => self::MODIFIER_RANK[$a] <=> self::MODIFIER_RANK[$b]);
        foreach ($insert as $flag) {
            $position = $at;
            foreach ($modifiers as $name => $index) {
                if (self::MODIFIER_RANK[$name] > self::MODIFIER_RANK[$flag] && $tokens->pos($index) < $tokens->pos($position)) {
                    $position = $index;
                }
            }
            $edits[] = [$tokens->pos($position), $tokens->pos($position), $flag . ' '];
        }

        return $edits;
    }

    private function addModifier(TreeNode $node, string $flag, EditBatch $batch): void
    {
        $tokens = $this->tokens($node);
        [$modifiers, $at] = $this->modifierZone($node);
        if (isset($modifiers[$flag])) {
            return;
        }
        $this->requireVersion($node, $this->schema->flagSince($flag, $node->kind), sprintf('modyfikator "%s"', $flag));
        if (isset(self::VISIBILITY[$flag])) {
            foreach ([...array_keys(self::VISIBILITY), 'var'] as $other) {
                if (isset($modifiers[$other])) {
                    $batch->replace($node, $tokens->pos($modifiers[$other]), $tokens->end($modifiers[$other]), $flag);

                    return;
                }
            }
            // Stan docelowy równy stanowi faktycznemu: brak modyfikatora oznacza już tę widoczność.
            if (isset($node->flags[$flag])) {
                return;
            }
        }
        $position = $at;
        foreach ($modifiers as $name => $index) {
            if (self::MODIFIER_RANK[$name] > self::MODIFIER_RANK[$flag] && $tokens->pos($index) < $tokens->pos($position)) {
                $position = $index;
            }
        }
        $batch->insert($node, $tokens->pos($position), $flag . ' ');
    }

    private function removeModifier(TreeNode $node, Directive $directive, string $flag, EditBatch $batch): void
    {
        $tokens = $this->tokens($node);
        [$modifiers] = $this->modifierZone($node);
        if (!isset($modifiers[$flag])) {
            return;
        }
        if ($node->kind === 'property' && count($modifiers) === 1) {
            // Deklaracja właściwości bez żadnego modyfikatora nie jest poprawną składnią.
            throw self::notApplicable($directive, $node);
        }
        $index = $modifiers[$flag];
        $batch->replace($node, $tokens->pos($index), $tokens->pos($tokens->next($index)), '');
    }

    /**
     * Modyfikatory zapisane w źródle i token, przed którym kończy się ich strefa
     * (`function`, `class`, `const`, typ albo zmienna).
     *
     * @return array{array<string, int>, int} nazwa modyfikatora → indeks tokenu; indeks pierwszego tokenu za strefą
     */
    private function modifierZone(TreeNode $node): array
    {
        $n = $node->native;
        if ($n instanceof Node\PropertyItem || $n instanceof Node\Const_) {
            $n = $node->parent?->native;
        }
        $tokens = $this->tokens($node);
        $start = $n->getStartFilePos();
        foreach ($n->attrGroups ?? [] as $group) {
            $start = max($start, $group->getEndFilePos() + 1);
        }
        $index = $tokens->firstFrom($start);
        $modifiers = [];
        while ($index !== -1 && isset(self::MODIFIER_RANK[$name = strtolower($tokens->text($index))])) {
            $modifiers[$name] = $index;
            $index = $tokens->next($index);
        }

        return [$modifiers, $index];
    }

    /**
     * Typ i modyfikatory deklaracji grupowej należą do wszystkich jej pozycji naraz.
     */
    private function soleGroup(TreeNode $node, Directive $directive): Stmt\Property|Stmt\ClassConst
    {
        $group = $node->parent;
        if ($group === null || count($group->roleList('items')) !== 1) {
            throw self::notApplicable($directive, $node);
        }

        return $group->native;
    }

    private function requireClassMember(TreeNode $node, Directive $directive): void
    {
        if ($node->kind === 'property') {
            $this->soleGroup($node, $directive);
        } elseif ($node->kind === 'const') {
            if (!$node->parent?->native instanceof Stmt\ClassConst) {
                throw self::notApplicable($directive, $node);
            }
            $this->soleGroup($node, $directive);
        } elseif ($node->kind === 'class' && $node->name === null && $directive->value !== 'readonly') {
            throw self::notApplicable($directive, $node);
        }
    }

    // --- remove -----------------------------------------------------------------------------

    private function remove(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $n = $node->native;
        $source = $this->source($node);
        $range = $node->range();
        if ($node->kind === 'comment' || $node->kind === 'doc' || $n instanceof Stmt\Else_ || $n instanceof Stmt\ElseIf_
            || $n instanceof Stmt\Case_ || $n instanceof Stmt\Catch_ || $n instanceof Stmt\Finally_) {
            if (SourceText::startsLine($source, $range->startByte) && SourceText::endsLine($source, $range->endByte)) {
                $batch->replace($node, SourceText::lineStart($source, $range->startByte), SourceText::nextLineStart($source, $range->endByte), '');
            } else {
                $batch->replace($node, self::blanksBefore($source, $range->startByte), $range->endByte, '');
            }

            return;
        }
        if (isset(self::LIST_ROLES[(string) $node->role]) && $this->grouped($node)) {
            $batch->removeFromList($node);

            return;
        }
        if ($node->role === 'items' && $node->parent !== null && $node->parent->native instanceof Stmt) {
            // Jedyna pozycja deklaracji grupowej: usunięcie całej deklaracji, jak instrukcji.
            $node = $node->parent;
        }
        if (!$this->listed($node) || $this->bracelessBody($node)) {
            throw self::notApplicable($directive, $node);
        }
        [$start, $end] = $this->statementRemoval($node);
        $batch->replace($node, $start, $end, '');
    }

    /**
     * Czy węzeł jest elementem listy z separatorami, z której usuwa się go razem z separatorem.
     */
    private function grouped(TreeNode $node): bool
    {
        $parent = $node->parent;
        if ($parent === null) {
            return false;
        }
        if ($node->role === 'items' && $parent->native instanceof Stmt) {
            return count($parent->roleList('items')) > 1;
        }
        if ($node->role === 'arms') {
            return $node->native instanceof Node\MatchArm;
        }

        return true;
    }

    /**
     * Zakres usunięcia instrukcji albo składowej klasy (dokument 03, rozdział 5.1).
     *
     * @return array{int, int}
     */
    private function statementRemoval(TreeNode $node): array
    {
        $source = $this->source($node);
        $start = $this->declarationStart($node);
        $end = $node->range()->endByte;
        if (SourceText::startsLine($source, $start) && SourceText::endsLine($source, $end)) {
            return self::withoutDoubleBlank($source, SourceText::lineStart($source, $start), SourceText::nextLineStart($source, $end));
        }
        if (SourceText::endsLine($source, $end)) {
            return [self::blanksBefore($source, $start), $end];
        }

        return [$start, $end + strspn($source, " \t", $end)];
    }

    /**
     * Zakres usuwanych linii poszerzony o jedną pustą linię, gdy bez tego zostałyby dwie puste
     * linie pod rząd albo pusta linia przed klamrą zamykającą blok. Pusta linia po pierwszej
     * deklaracji bloku zostaje (zestaw `edit`, przypadek z komentarzem dokumentującym).
     *
     * @return array{int, int}
     */
    private static function withoutDoubleBlank(string $source, int $start, int $end): array
    {
        $previousStart = $start > 0 ? SourceText::lineStart($source, $start - 1) : $start;
        $previous = $start > 0 ? rtrim(substr($source, $previousStart, $start - $previousStart)) : null;
        $nextEnd = SourceText::nextLineStart($source, $end);
        $next = $end < strlen($source) ? rtrim(substr($source, $end, $nextEnd - $end)) : null;
        if ($previous === '' && ($next === '' || ($next !== null && str_starts_with(ltrim($next), '}')))) {
            return $next === '' ? [$start, $nextEnd] : [$previousStart, $end];
        }

        return [$start, $end];
    }

    public function listRemovals(array $nodes): array
    {
        /** @var array<int, array{list<TreeNode>, array<int, true>, TreeNode}> $lists lista, usuwane indeksy, właściciel */
        $lists = [];
        foreach ($nodes as $node) {
            $parent = $node->parent;
            if ($parent === null) {
                continue;
            }
            $siblings = $node->role === 'annotations' ? $this->attributeGroup($node) : $parent->roleList((string) $node->role);
            $position = array_search($node, $siblings, true);
            if ($position === false) {
                continue;
            }
            $key = spl_object_id($siblings[0]);
            $lists[$key] ??= [$siblings, [], $parent];
            $lists[$key][1][$position] = true;
        }

        $ranges = [];
        foreach ($lists as [$siblings, $removed, $owner]) {
            $count = count($siblings);
            $role = $siblings[0]->role;
            if (count($removed) === $count) {
                $whole = $this->wholeList($owner, (string) $role, $siblings);
                if ($whole !== null) {
                    $ranges[] = $whole;
                    continue;
                }
            }
            for ($i = 0; $i < $count; $i++) {
                if (!isset($removed[$i])) {
                    continue;
                }
                $j = $i;
                while (isset($removed[$j + 1])) {
                    $j++;
                }
                if ($j < $count - 1) {
                    $ranges[] = [$siblings[$i]->range()->startByte, $siblings[$j + 1]->range()->startByte];
                } elseif ($i > 0) {
                    $ranges[] = [$siblings[$i - 1]->range()->endByte, $siblings[$j]->range()->endByte];
                } else {
                    $ranges[] = [$siblings[$i]->range()->startByte, $siblings[$j]->range()->endByte];
                }
                $i = $j;
            }
        }

        return $ranges;
    }

    /**
     * Zakres usunięcia wszystkich elementów listy: cały tekst między ogranicznikami listy,
     * cała deklaracja grupowa albo cała grupa atrybutów.
     *
     * @param list<TreeNode> $siblings
     *
     * @return ?array{int, int}
     */
    private function wholeList(TreeNode $owner, string $role, array $siblings): ?array
    {
        $source = $this->source($owner);
        if ($role === 'items' && $owner->native instanceof Stmt) {
            return $this->statementRemoval($owner);
        }
        if ($role === 'annotations') {
            $group = $this->nativeAttributeGroup($siblings[0]);
            if ($group === null) {
                return null;
            }
            $start = $group->getStartFilePos();
            $end = $group->getEndFilePos() + 1;
            if (SourceText::startsLine($source, $start) && SourceText::endsLine($source, $end)) {
                return [SourceText::lineStart($source, $start), SourceText::nextLineStart($source, $end)];
            }

            return [$start, SourceText::skipWhitespace($source, $end)];
        }
        $delimiters = $this->delimiters($owner, $role);
        if ($delimiters === null) {
            return null;
        }
        $tokens = $this->tokens($owner);

        return [$tokens->end($delimiters[0]), $tokens->pos($delimiters[1])];
    }

    /**
     * Atrybuty jednej grupy `#[A, B]`; rola `annotations` łączy atrybuty wszystkich grup deklaracji.
     *
     * @return list<TreeNode>
     */
    private function attributeGroup(TreeNode $node): array
    {
        $group = $this->nativeAttributeGroup($node);
        $out = [];
        foreach ($node->parent?->roleList('annotations') ?? [] as $sibling) {
            if ($group !== null && in_array($sibling->native, $group->attrs, true)) {
                $out[] = $sibling;
            }
        }

        return $out === [] ? [$node] : $out;
    }

    private function nativeAttributeGroup(TreeNode $node): ?Node\AttributeGroup
    {
        $owner = $node->parent?->native;
        foreach ($owner instanceof Node && property_exists($owner, 'attrGroups') ? $owner->attrGroups : [] as $group) {
            if (in_array($node->native, $group->attrs, true)) {
                return $group;
            }
        }

        return null;
    }

    // --- before, after ----------------------------------------------------------------------

    private function beside(Hit $hit, TreeNode $node, Directive $directive, bool $before, EditBatch $batch): void
    {
        if (isset(self::LIST_ROLES[(string) $node->role]) && $this->grouped($node)) {
            $before ? $this->beforeElement($hit, $node, $directive, $batch) : $this->afterElement($hit, $node, $directive, $batch);

            return;
        }
        if ($node->role === 'items' && $node->parent !== null && $node->parent->native instanceof Stmt) {
            $node = $node->parent;
        }
        if (!$this->listed($node) || $this->bracelessBody($node)) {
            throw self::notApplicable($directive, $node);
        }
        $before ? $this->beforeStatement($hit, $node, $directive, $batch) : $this->afterStatement($hit, $node, $directive, $batch);
    }

    private function beforeStatement(Hit $hit, TreeNode $anchor, Directive $directive, EditBatch $batch): void
    {
        $source = $this->source($anchor);
        $start = $this->declarationStart($anchor);
        $indent = SourceText::indentAt($source, $start);
        if (SourceText::startsLine($source, $start)) {
            $batch->insert($anchor, SourceText::lineStart($source, $start), $this->content($directive, $hit, $indent, false) . "\n");
        } else {
            $batch->insert($anchor, $start, $this->content($directive, $hit, $indent, true) . ' ');
        }
    }

    private function afterStatement(Hit $hit, TreeNode $anchor, Directive $directive, EditBatch $batch): void
    {
        $source = $this->source($anchor);
        $end = $anchor->range()->endByte;
        $indent = SourceText::indentAt($source, $anchor->range()->startByte);
        $lineEnd = SourceText::lineEnd($source, $end);
        if (preg_match(self::TRAILING_COMMENT, substr($source, $end, $lineEnd - $end)) !== 1) {
            $batch->insert($anchor, $end, ' ' . $this->content($directive, $hit, $indent, true));
        } elseif ($lineEnd === strlen($source)) {
            // Ostatnia linia pliku bez znaku końca linii: plik nadal kończy się bez niego.
            $batch->insert($anchor, $lineEnd, "\n" . $this->content($directive, $hit, $indent, false));
        } else {
            $batch->insert($anchor, SourceText::nextLineStart($source, $end), $this->content($directive, $hit, $indent, false) . "\n");
        }
    }

    private function beforeElement(Hit $hit, TreeNode $anchor, Directive $directive, EditBatch $batch): void
    {
        $source = $this->source($anchor);
        $start = $anchor->range()->startByte;
        $indent = SourceText::indentAt($source, $start);
        if (SourceText::startsLine($source, $start)) {
            $batch->insert($anchor, SourceText::lineStart($source, $start), $this->content($directive, $hit, $indent, false) . ",\n");
        } else {
            $batch->insert($anchor, $start, $this->content($directive, $hit, $indent, true) . ', ');
        }
    }

    private function afterElement(Hit $hit, TreeNode $anchor, Directive $directive, EditBatch $batch): void
    {
        $source = $this->source($anchor);
        $range = $anchor->range();
        $indent = SourceText::indentAt($source, $range->startByte);
        if (SourceText::startsLine($source, $range->startByte)) {
            $batch->insert($anchor, $range->endByte, ",\n" . $this->content($directive, $hit, $indent, false));
        } else {
            $batch->insert($anchor, $range->endByte, ', ' . $this->content($directive, $hit, $indent, true));
        }
    }

    // --- prepend, append --------------------------------------------------------------------

    private function into(Hit $hit, Directive $directive, bool $prepend, EditBatch $batch): void
    {
        $node = $hit->node;
        $role = $directive->role ?? self::BODY_ROLE[$node->kind] ?? throw self::notApplicable($directive, $node);
        $source = $this->source($node);
        if ($role === 'params' || $role === 'args' || $role === 'items') {
            $delimiters = $this->delimiters($node, $role);
            if ($delimiters === null) {
                throw self::notApplicable($directive, $node);
            }
            $children = $node->roleList($role);
            if ($children !== []) {
                $prepend
                    ? $this->beforeElement($hit, $children[0], $directive, $batch)
                    : $this->afterElement($hit, $children[count($children) - 1], $directive, $batch);

                return;
            }
            $at = $this->tokens($node)->end($delimiters[0]);
            $batch->insert($node, $at, $this->content($directive, $hit, SourceText::indentAt($source, $at), true));

            return;
        }
        if (($role !== 'body' && $role !== 'then') || $role !== (self::BODY_ROLE[$node->kind] ?? null)) {
            throw self::notApplicable($directive, $node);
        }
        $body = $this->body($node);
        if ($body === null || $body === false) {
            throw self::notApplicable($directive, $node);
        }
        $children = array_values(array_filter($node->roleList($role), $this->listed(...)));
        if ($children !== []) {
            $prepend
                ? $this->beforeStatement($hit, $children[0], $directive, $batch)
                : $this->afterStatement($hit, $children[count($children) - 1], $directive, $batch);

            return;
        }
        if ($body === true) {
            if ($node->kind !== 'namespace') {
                throw self::notApplicable($directive, $node);
            }
            // Pusta przestrzeń nazw bez klamr: ciało zaczyna się po deklaracji `namespace X;`.
            $this->insertAfterLine($batch, $node, $source, $node->range()->endByte, $this->content($directive, $hit, '', false));

            return;
        }
        [$open, $close] = $body;
        $unit = $this->indentUnit($node);
        if (str_contains(substr($source, $open, $close - $open), "\n")) {
            $indent = SourceText::indentAt($source, $close) . $unit;
            if (SourceText::startsLine($source, $close)) {
                $batch->insert($node, SourceText::lineStart($source, $close), $this->content($directive, $hit, $indent, false) . "\n");
            } else {
                $batch->insert($node, $close, $this->content($directive, $hit, $indent, true) . ' ');
            }

            return;
        }
        // Puste ciało `{}` rozwija się do trzech linii.
        $outer = SourceText::indentAt($source, $node->range()->startByte);
        $batch->replace($node, $open + 1, $close, "\n" . $this->content($directive, $hit, $outer . $unit, false) . "\n" . $outer);
    }

    /**
     * Wstawienie bloku w nowej linii za linią, w której leży `$pos`, oddzielonego pustą linią od
     * kodu przed nim i za nim. Puste linie są osobnymi wstawieniami idempotentnymi, więc kilka
     * bloków wstawionych w tym samym miejscu (kilka importów) stoi pod rząd.
     */
    private function insertAfterLine(EditBatch $batch, TreeNode $node, string $source, int $pos, string $block, bool $blankBefore = true, bool $once = false): void
    {
        $at = SourceText::nextLineStart($source, $pos);
        if ($at === strlen($source) && !str_ends_with($source, "\n")) {
            $batch->insertOnce($node, $at, "\n", -2);
        }
        if ($blankBefore) {
            $batch->insertOnce($node, $at, "\n", -1);
        }
        $once ? $batch->insertOnce($node, $at, $block . "\n") : $batch->insert($node, $at, $block . "\n");
        $nextLine = trim(substr($source, $at, SourceText::lineEnd($source, $at) - $at));
        if ($at < strlen($source) && $nextLine !== '' && $nextLine !== '}') {
            $batch->insertOnce($node, $at, "\n", 1);
        }
    }

    // --- addImport --------------------------------------------------------------------------

    private function addImport(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $fqn = is_string($directive->value) ? ltrim($directive->value, '\\') : '';
        if ($fqn === '' || preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/', $fqn) !== 1) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Dyrektywa "addImport" wymaga nazwy pełnej; podano "%s".', (string) $directive->value));
        }
        $short = substr($fqn, (int) strrpos('\\' . $fqn, '\\'));
        $alias = $directive->key !== null && $directive->key !== '' && strcasecmp($directive->key, $short) !== 0 ? $directive->key : null;
        $scope = $this->importScope($node) ?? throw self::notApplicable($directive, $node);
        $source = $this->source($node);
        $lastUse = null;
        foreach ($scope->roleList('body') as $child) {
            $n = $child->native;
            if ($n instanceof Stmt\ClassLike && $n->name !== null && strcasecmp($n->name->toString(), $alias ?? $short) === 0) {
                throw new EditError(EditErrorCode::SymbolExists, sprintf('Nazwa "%s" jest w tym pliku nazwą deklaracji; importu "%s" nie da się dopisać.', $alias ?? $short, $fqn));
            }
            if (!$n instanceof Stmt\Use_ && !$n instanceof Stmt\GroupUse) {
                continue;
            }
            $lastUse = $child;
            $prefix = $n instanceof Stmt\GroupUse ? $n->prefix->toString() . '\\' : '';
            foreach ($n->uses as $use) {
                $type = $n->type !== Stmt\Use_::TYPE_UNKNOWN ? $n->type : $use->type;
                if ($type !== Stmt\Use_::TYPE_NORMAL) {
                    continue;
                }
                $existing = $prefix . $use->name->toString();
                $sameName = strcasecmp($use->getAlias()->toString(), $alias ?? $short) === 0;
                if ($sameName && strcasecmp($existing, $fqn) === 0) {
                    return;
                }
                if ($sameName) {
                    throw new EditError(EditErrorCode::SymbolExists, sprintf('Nazwa "%s" jest już importem "%s"; importu "%s" nie da się dopisać.', $alias ?? $short, $existing, $fqn));
                }
            }
        }
        $statement = 'use ' . $fqn . ($alias !== null ? ' as ' . $alias : '') . ';';
        if ($lastUse !== null) {
            $batch->insertOnce($node, $lastUse->range()->endByte, "\n" . SourceText::indentAt($source, $lastUse->range()->startByte) . $statement);

            return;
        }
        if ($scope->kind === 'namespace') {
            $body = $this->body($scope);
            if (is_array($body)) {
                $indent = SourceText::indentAt($source, $scope->range()->startByte) . $this->indentUnit($scope);
                $this->insertAfterLine($batch, $node, $source, $body[0], $indent . $statement, false, true);

                return;
            }
            $this->insertAfterLine($batch, $node, $source, $this->tokens($scope)->end($this->namespaceSemicolon($scope)), $statement, true, true);

            return;
        }
        $anchor = 0;
        foreach ($scope->roleList('body') as $child) {
            if ($child->native instanceof Stmt\Declare_) {
                $anchor = $child->range()->endByte;
            }
        }
        if ($anchor === 0) {
            $open = $this->tokens($scope)->firstFrom(0);
            $anchor = $open === -1 ? 0 : $this->tokens($scope)->pos($open);
        }
        $this->insertAfterLine($batch, $node, $source, $anchor, $statement, true, true);
    }

    /**
     * Przestrzeń nazw albo plik, do którego trafia import; null, gdy węzeł nie wskazuje jednej.
     */
    private function importScope(TreeNode $node): ?TreeNode
    {
        if ($node->kind === 'file') {
            $namespaces = array_values(array_filter($node->roleList('body'), static fn (TreeNode $child): bool => $child->kind === 'namespace'));

            return match (count($namespaces)) {
                0 => $node,
                1 => $namespaces[0],
                default => null,
            };
        }
        if ($node->kind !== 'namespace' && !isset(CommonSchema::kindSet($node->kind)['declaration'])) {
            return null;
        }
        for ($scope = $node; $scope !== null; $scope = $scope->parent) {
            if ($scope->kind === 'namespace' || $scope->kind === 'file') {
                return $scope;
            }
        }

        return null;
    }

    /**
     * Indeks tokenu `;` kończącego deklarację `namespace X;`.
     */
    private function namespaceSemicolon(TreeNode $namespace): int
    {
        $tokens = $this->tokens($namespace);
        $index = $tokens->firstFrom($namespace->range()->startByte);
        while ($index !== -1 && $tokens->text($index) !== ';') {
            $index = $tokens->next($index);
        }

        return $index;
    }

    // --- unwrap -----------------------------------------------------------------------------

    private function unwrap(TreeNode $node, Directive $directive, EditBatch $batch): void
    {
        $n = $node->native;
        $source = $this->source($node);
        $range = $node->range();
        if ($n instanceof Expr\CallLike) {
            $arguments = $node->roleList('args');
            $delimiters = $this->delimiters($node, 'args');
            if (count($arguments) !== 1 || $delimiters === null || $n->isFirstClassCallable()) {
                throw self::notApplicable($directive, $node);
            }
            $tokens = $this->tokens($node);
            $content = $arguments[0]->text();
            $between = rtrim(trim(substr($source, $tokens->end($delimiters[0]), $tokens->pos($delimiters[1]) - $tokens->end($delimiters[0]))), ", \t\r\n");
            $value = $arguments[0]->roleList('value')[0] ?? null;
            // php-parser nie zapisuje nawiasów wokół wyrażenia w zakresie węzła.
            $parenthesized = $between !== $content && str_starts_with($between, '(') && str_ends_with($between, ')');
            if ($parenthesized) {
                $content = $between;
            }
            $primary = $parenthesized || ($value !== null && (isset(self::PRIMARY[$value->kind]) || isset($value->kinds['literal'])));
            $parent = $node->parent;
            $operand = $parent !== null && isset($parent->kinds['expression']) && !($parent->kind === 'assign' && $node->role === 'right');
            $batch->replace($node, $range->startByte, $range->endByte, !$primary && $operand ? '(' . $content . ')' : $content);

            return;
        }
        $loop = $n instanceof Stmt\While_ || $n instanceof Stmt\For_ || $n instanceof Stmt\Foreach_ || $n instanceof Stmt\Do_;
        $plainIf = $n instanceof Stmt\If_ && $n->else === null && $n->elseifs === [];
        if (!$loop && !$plainIf) {
            throw self::notApplicable($directive, $node);
        }
        $body = $this->body($node);
        if (!is_array($body) || !$this->listed($node) || $this->bracelessBody($node)) {
            throw self::notApplicable($directive, $node);
        }
        $lines = explode("\n", str_replace("\r\n", "\n", substr($source, $body[0] + 1, $body[1] - $body[0] - 1)));
        $inline = trim($lines[0]) !== '';
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        while ($lines !== [] && trim($lines[count($lines) - 1]) === '') {
            array_pop($lines);
        }
        if ($lines === []) {
            [$start, $end] = $this->statementRemoval($node);
            $batch->replace($node, $start, $end, '');

            return;
        }
        $outer = SourceText::indentAt($source, $range->startByte);
        $inner = $inline ? $outer : substr($lines[0], 0, strspn($lines[0], " \t"));
        $lines[0] = ltrim($lines[0], " \t");
        $lines[count($lines) - 1] = rtrim($lines[count($lines) - 1], " \t");
        $batch->replace($node, $range->startByte, $range->endByte, SourceText::reindent(implode("\n", $lines), $inner, $outer));
    }

    // --- położenie w drzewie i w tekście ----------------------------------------------------

    /**
     * Czy węzeł stoi na liście instrukcji albo składowych klasy.
     */
    private function listed(TreeNode $node): bool
    {
        return ($node->role === 'body' || $node->role === 'then') && $node->native instanceof Stmt && $node->parent !== null;
    }

    /**
     * Czy instrukcja jest ciałem konstrukcji bez klamr (`if ($d) log();`, `else if (…) {…}`).
     */
    private function bracelessBody(TreeNode $node): bool
    {
        return $node->parent !== null && $this->body($node->parent) === false;
    }

    /**
     * Ciało konstrukcji: pozycje klamer `{` i `}`, `true` dla listy instrukcji bez klamr
     * (plik, `case`, składnia z dwukropkiem), `false` dla pojedynczej instrukcji bez klamr,
     * `null`, gdy konstrukcja nie ma ciała.
     *
     * @return array{int, int}|bool|null
     */
    private function body(TreeNode $node): array|bool|null
    {
        $n = $node->native;
        $tokens = $this->tokens($node);
        if ($node->kind === 'file' || $n instanceof Stmt\Case_) {
            return true;
        }
        if (!$n instanceof Node) {
            return null;
        }
        if ($n instanceof Stmt\Namespace_ && $n->getAttribute('kind') !== Stmt\Namespace_::KIND_BRACED) {
            return true;
        }
        if ($n instanceof Node\FunctionLike || $n instanceof Stmt\ClassLike || $n instanceof Stmt\Namespace_) {
            if ($n instanceof Expr\ArrowFunction || ($n instanceof Node\FunctionLike && $n->getStmts() === null)) {
                return null;
            }
            $close = $tokens->indexAt($n->getEndFilePos());
            $open = $tokens->opening($close);

            return $open === -1 || $tokens->text($close) !== '}' ? null : [$tokens->pos($open), $tokens->pos($close)];
        }
        $index = $tokens->firstFrom($n->getStartFilePos());
        if ($n instanceof Stmt\Block) {
            $after = $index;
        } elseif ($n instanceof Stmt\Else_ || $n instanceof Stmt\Do_ || $n instanceof Stmt\TryCatch || $n instanceof Stmt\Finally_) {
            $after = $tokens->next($index);
        } elseif ($n instanceof Stmt\If_ || $n instanceof Stmt\ElseIf_ || $n instanceof Stmt\While_ || $n instanceof Stmt\For_
            || $n instanceof Stmt\Foreach_ || $n instanceof Stmt\Catch_ || $n instanceof Stmt\Declare_) {
            $close = $tokens->closing($tokens->next($index));
            if ($close === -1) {
                return null;
            }
            $after = $tokens->next($close);
        } else {
            return null;
        }
        if ($tokens->text($after) === '{') {
            $close = $tokens->closing($after);

            return $close === -1 ? null : [$tokens->pos($after), $tokens->pos($close)];
        }

        return $tokens->text($after) === ':' ? true : ($tokens->text($after) === ';' && $n instanceof Stmt\Declare_ ? null : false);
    }

    /**
     * Ograniczniki listy parametrów, argumentów albo elementów tablicy jako indeksy tokenów.
     *
     * @return ?array{int, int}
     */
    private function delimiters(TreeNode $node, string $role): ?array
    {
        $n = $node->native;
        $tokens = $this->tokens($node);
        $open = -1;
        if ($role === 'params' && $n instanceof Node\FunctionLike) {
            $open = $this->signatureOpen($node);
        } elseif ($role === 'args' && ($n instanceof Expr\CallLike || $n instanceof Node\Attribute)) {
            $callee = match (true) {
                $n instanceof Expr\New_ => $n->class,
                default => $n->name,
            };
            if ($callee instanceof Stmt\Class_) {
                return null;
            }
            $open = $tokens->firstFrom($callee->getEndFilePos() + 1);
            if ($open !== -1 && $tokens->pos($open) > $n->getEndFilePos()) {
                $open = -1;
            }
        } elseif ($role === 'items' && $n instanceof Expr\Array_) {
            $open = $tokens->firstFrom($n->getStartFilePos());
            if (strtolower($tokens->text($open)) === 'array') {
                $open = $tokens->next($open);
            }
        }
        if ($open === -1 || ($tokens->text($open) !== '(' && $tokens->text($open) !== '[')) {
            return null;
        }
        $close = $tokens->closing($open);

        return $close === -1 ? null : [$open, $close];
    }

    /**
     * Indeks nawiasu otwierającego listę parametrów.
     */
    private function signatureOpen(TreeNode $node): int
    {
        $n = $node->native;
        $tokens = $this->tokens($node);
        if ($n instanceof Stmt\Function_ || $n instanceof Stmt\ClassMethod) {
            $index = $tokens->firstFrom($n->name->getEndFilePos() + 1);
        } else {
            $index = $this->modifierZone($node)[1];
        }
        while ($index !== -1 && $tokens->text($index) !== '(') {
            $index = $tokens->next($index);
        }

        return $index;
    }

    /**
     * Pozycja bezpośrednio za nawiasem zamykającym listę parametrów, a dla domknięcia z `use` za nawiasem `use`.
     */
    private function afterSignature(TreeNode $node): int
    {
        $tokens = $this->tokens($node);
        $close = $tokens->closing($this->signatureOpen($node));
        if ($close === -1) {
            throw new \LogicException('Nie znaleziono listy parametrów.');
        }
        $next = $tokens->next($close);
        if (strtolower($tokens->text($next)) === 'use') {
            $useClose = $tokens->closing($tokens->next($next));
            $close = $useClose === -1 ? $close : $useClose;
        }

        return $tokens->end($close);
    }

    /**
     * Początek zakresu deklaracji: komentarz dokumentujący i atrybuty `#[…]` stoją przed nią.
     */
    private function declarationStart(TreeNode $node): int
    {
        $start = $node->range()->startByte;
        foreach ($node->roleList('doc') as $doc) {
            $start = min($start, $doc->range()->startByte);
        }

        return $start;
    }

    private static function blanksBefore(string $source, int $pos): int
    {
        while ($pos > 0 && ($source[$pos - 1] === ' ' || $source[$pos - 1] === "\t")) {
            $pos--;
        }

        return $pos;
    }

    /**
     * Jednostka wcięcia pliku: wcięcie pierwszej wciętej linii poza komentarzem i napisem.
     */
    private function indentUnit(TreeNode $node): string
    {
        $file = $node->file;
        if (isset($this->units[$file])) {
            return $this->units[$file];
        }
        $source = $file->content();
        $tokens = $this->tokens($node);
        $unit = '    ';
        $offset = 0;
        while (($eol = strpos($source, "\n", $offset)) !== false) {
            $offset = $eol + 1;
            $width = strspn($source, " \t", $offset);
            if ($width === 0 || $offset + $width >= strlen($source) || $source[$offset + $width] === "\n" || $source[$offset + $width] === "\r") {
                continue;
            }
            $index = $tokens->indexAt($offset);
            if ($index !== -1 && $tokens->pos($index) < $offset && $tokens->all[$index]->id !== T_WHITESPACE) {
                continue;
            }
            $unit = substr($source, $offset, $width);
            break;
        }

        return $this->units[$file] = $unit;
    }

    // --- fragmenty --------------------------------------------------------------------------

    public function render(Fragment $fragment, string $version, string $indent = '    ', string $base = ''): string
    {
        return (new PhpFragmentPrinter($this->schema, $version, $indent, $base))->print([$fragment->root()]);
    }

    public function renderFile(array $items, string $version): string
    {
        $items = array_map(static fn (Fragment|string $item): Fragment|string => $item instanceof Fragment ? $item->root() : $item, $items);

        return "<?php\n\n" . (new PhpFragmentPrinter($this->schema, $version))->print($items, true) . "\n";
    }

    // --- tekst wstawiany --------------------------------------------------------------------

    /**
     * Tekst dyrektywy ułożony według reguł tekstu wieloliniowego (dokument 03, rozdział 5.1).
     */
    private function content(Directive $directive, Hit $hit, string $indent, bool $inline): string
    {
        $value = $directive->value;
        if ($value instanceof \Closure) {
            return Template::plain((string) $value($hit), $indent, $inline);
        }
        if ($value instanceof Fragment) {
            $file = $hit->node->file;

            return Template::plain($this->render($value, (string) $file?->langVersion, $this->indentUnit($hit->node), $indent), $indent, $inline);
        }
        if ($value instanceof Node) {
            $printer = new Standard();

            return Template::plain($value instanceof Expr ? $printer->prettyPrintExpr($value) : $printer->prettyPrint([$value]), $indent, $inline);
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('Dyrektywa "%s" wymaga tekstu, węzła albo funkcji.', $directive->op->value));
        }

        return Template::expand($value, $hit, $indent, $inline);
    }

    /**
     * Zastąpienie zakresu; stan docelowy równy faktycznemu nie tworzy edycji.
     */
    private static function change(EditBatch $batch, TreeNode $node, string $source, int $start, int $end, string $text): void
    {
        if (substr($source, $start, $end - $start) !== $text) {
            $batch->replace($node, $start, $end, $text);
        }
    }

    private function source(TreeNode $node): string
    {
        return (string) $node->file?->content();
    }

    private function tokens(TreeNode $node): PhpTokens
    {
        $file = $node->file ?? throw new \LogicException('Węzeł bez pliku.');

        return $this->tokens[$file] ??= new PhpTokens($file->content());
    }

    // --- wersje -----------------------------------------------------------------------------

    private function requireVersion(TreeNode $node, ?string $since, string $what): void
    {
        $version = $node->file?->langVersion;
        if ($since !== null && $version !== null && Version::compare($since, $version) > 0) {
            throw new EditError(
                EditErrorCode::Version,
                sprintf('%s istnieje od wersji %s języka php; plik ma wersję %s.', ucfirst($what), $since, $version),
                $node->file?->path,
            );
        }
    }

    private static function newest(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return Version::compare($a, $b) >= 0 ? $a : $b;
    }

    public function check(FileNode $file, array $inserted): void
    {
        $version = (string) $file->langVersion;
        $failure = null;
        try {
            $roles = $this->language->tree($file, $version);
        } catch (Error $error) {
            $failure = $error->getMessage();
            try {
                $roles = $this->language->tree($file, $this->language->versions()->max);
            } catch (Error) {
                throw new EditError(EditErrorCode::SyntaxAfterEdit, sprintf('Wynik nie jest poprawnym kodem PHP: %s', $failure), $file->path);
            }
        }
        $found = null;
        foreach ($roles as $list) {
            foreach ($list as $node) {
                $found ??= $this->outOfVersion($node, $inserted, $version);
            }
        }
        if ($found !== null) {
            throw new EditError(EditErrorCode::Version, sprintf('Wstawiony tekst zawiera %s; plik ma wersję %s języka php.', $found, $version), $file->path);
        }
        if ($failure !== null) {
            throw new EditError(EditErrorCode::SyntaxAfterEdit, sprintf('Wynik nie jest poprawnym kodem PHP %s: %s', $version, $failure), $file->path);
        }
    }

    /**
     * Opis pierwszego wstawionego węzła o rodzaju, fladze albo typie spoza wersji pliku.
     *
     * @param list<array{int, int}> $inserted
     */
    private function outOfVersion(TreeNode $node, array $inserted, string $version): ?string
    {
        $range = $node->range();
        $overlaps = false;
        $within = false;
        foreach ($inserted as [$start, $end]) {
            if ($range->startByte < $end && $start < $range->endByte) {
                $overlaps = true;
                $within = $within || ($start <= $range->startByte && $range->endByte <= $end);
            }
        }
        if (!$overlaps) {
            return null;
        }
        if ($within) {
            $since = $this->schema->kindSince($node->kind);
            if ($since !== null && Version::compare($since, $version) > 0) {
                return sprintf('rodzaj "%s" (od wersji %s)', $node->kind, $since);
            }
            foreach (array_keys($node->flags) as $flag) {
                $since = $this->schema->flagSince((string) $flag, $node->kind);
                if ($since !== null && Version::compare($since, $version) > 0) {
                    return sprintf('flagę "%s" rodzaju "%s" (od wersji %s)', $flag, $node->kind, $since);
                }
            }
            if ($node->kind === 'type') {
                $position = match (true) {
                    $node->role === 'returns' => 'returns',
                    $node->parent?->kind === 'property-group' => 'property',
                    $node->parent?->kind === 'const-group' => 'const',
                    default => 'param',
                };
                $since = self::newest(
                    $this->schema->typeSince((string) $node->fullName, $position),
                    match ($position) {
                        'property' => '7.4',
                        'const' => '8.3',
                        default => null,
                    },
                );
                if ($since !== null && Version::compare($since, $version) > 0) {
                    return sprintf('typ "%s" (od wersji %s)', $node->fullName, $since);
                }
            }
        }
        foreach ($node->roles as $list) {
            foreach ($list as $child) {
                $found = $this->outOfVersion($child, $inserted, $version);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private static function notApplicable(Directive $directive, TreeNode $node): EditError
    {
        return new EditError(
            EditErrorCode::NotApplicable,
            sprintf(
                'Dyrektywa "%s"%s nie ma zastosowania do węzła "%s" w linii %d.',
                $directive->op->value,
                $directive->key !== null ? sprintf(' (%s)', $directive->key) : (is_string($directive->value) && $directive->op !== Op::Rename && strlen($directive->value) < 24 ? sprintf(' (%s)', $directive->value) : ''),
                $node->kind,
                $node->range()->startLine,
            ),
            $node->file?->path,
        );
    }
}
