<?php

declare(strict_types=1);

namespace Octant\Match;

use Octant\Hit;
use Octant\Index\StubNode;
use Octant\Language\Version;
use Octant\Schema\CommonSchema;
use Octant\Selector\Ast\AttrTest;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;
use Octant\Selector\SelectorError;
use Octant\Tree\CompositeValue;
use Octant\Tree\TreeNode;
use Octant\Workspace\DirNode;
use Octant\Workspace\FileNode;
use Octant\Workspace\WorkspaceTree;
use Octant\Selector\SelectorErrorCode;

/**
 * Dopasowanie referencyjne (dokument 03, rozdział 8.3): jedno przejście drzewa w głąb,
 * bez indeksu i bez odsiewu plików.
 */
final class Matcher
{
    /** Atrybuty z nazwami rozwiązanymi; wartość testu porównuje się z nimi jak wzorzec nazwy. */
    private const NAME_REF_ATTRS = ['class' => true, 'extends' => true, 'implements' => true, 'uses' => true];

    /** @var array<string, string> */
    private array $regexes = [];
    /** @var array<string, bool> */
    private array $hasCache = [];
    /** @var array<string, bool> */
    private array $available = [];
    /** @var array<string, float> */
    private array $dates = [];

    /**
     * @param float                                  $now      chwila uruchomienia zapytania, sekundy epoki Unix
     * @param array<string, \Closure>                $pseudos  pseudoklasy użytkownika: fn (Node, string ...$args): bool
     * @param array<string, SelectorList>            $aliases  aliasy selektorów
     */
    public function __construct(
        private readonly float $now,
        private readonly \DateTimeZone $timezone,
        private readonly array $pseudos = [],
        private readonly array $aliases = [],
    ) {
    }

    /**
     * @param list<TreeNode>  $contexts    węzły kontekstu; każdy jest stanem 0 selektora
     * @param ?list<TreeNode> $strictScope węzły, których pliki sprawdza tryb ścisły; domyślnie węzły kontekstu
     *
     * @return list<Hit> w kolejności dokumentu, bez duplikatów
     *
     * @throws SelectorError w trybie ścisłym: `flag-not-in-language`, `kind-not-in-version`
     */
    public function run(TreeNode $root, SelectorList $list, array $contexts, bool $strict = false, ?array $strictScope = null): array
    {
        if ($strict) {
            $this->strictCheck($list, $strictScope ?? $contexts);
        }
        $run = new Run($list->selectors);
        $run->setContexts($contexts);
        $zeros = array_fill(0, count($run->plans), 0);
        $this->visit($run, $root, $zeros, $zeros, $zeros, $zeros, $zeros);

        $hits = [];
        foreach ($run->hits as [$node, $via, $captures]) {
            $hits[] = new Hit($node, $via, self::complexText($list->selectors[$via]), $captures);
        }

        return $hits;
    }

    /**
     * Czy węzeł pasuje do selektora jako jego ostatni krok, bez związku z kontekstem (jak argument `:is()`).
     */
    public function matches(SelectorList $list, TreeNode $node): bool
    {
        foreach ($list->selectors as $complex) {
            if ($this->matchesUp($complex->steps, count($complex->steps) - 1, $node)) {
                return true;
            }
        }

        return false;
    }

    private static function complexText(ComplexSelector $complex): string
    {
        return (string) new SelectorList([$complex]);
    }

    /**
     * @param list<int> $D stany przodków
     * @param list<int> $B stany przodków bez węzła granicznego po drodze
     * @param list<int> $P stany rodzica
     * @param list<int> $N stany poprzednika na liście roli
     * @param list<int> $G stany wcześniejszego rodzeństwa na liście roli
     *
     * @return list<int> zbiory M węzła, po jednym na selektor złożony
     */
    private function visit(Run $run, TreeNode $v, array $D, array $B, array $P, array $N, array $G): array
    {
        $id = spl_object_id($v);
        $isContext = isset($run->contexts[$id]);
        $M = [];
        foreach ($run->plans as $k => $steps) {
            $m = 0;
            foreach ($steps as $i => $step) {
                $x = match ($step->combinator) {
                    '//' => $D[$k],
                    '/' => $B[$k],
                    '>' => $P[$k],
                    '+' => $N[$k],
                    '~' => $G[$k],
                    default => 0,
                };
                if ((($x >> $i) & 1) === 1 && $this->test($step, $v)) {
                    $m |= 1 << ($i + 1);
                }
            }
            if ($isContext) {
                $m |= 1;
            }
            $M[$k] = $m;
        }
        if ($run->capturing) {
            $run->state[$id] = $M;
        }
        foreach ($M as $k => $m) {
            if ((($m >> $run->finals[$k]) & 1) === 1) {
                if ($run->stopOnFirst) {
                    $run->found = true;

                    return $M;
                }
                if (!isset($run->hits[$id])) {
                    $run->hits[$id] = [$v, $k, $run->capturing ? $this->captures($run, $k, $v) : []];
                }
            }
        }

        $descend = isset($run->contextAncestors[$id]);
        $D2 = [];
        $B2 = [];
        foreach ($M as $k => $m) {
            $D2[$k] = $D[$k] | $m;
            $B2[$k] = ($v->boundary ? 0 : $B[$k]) | $m;
            if ($D2[$k] !== 0) {
                $descend = true;
            }
        }
        if ($descend) {
            $this->descend($run, $v, $D2, $B2, $M);
        }

        return $M;
    }

    /**
     * @param list<int> $D
     * @param list<int> $B
     * @param list<int> $P
     */
    private function descend(Run $run, TreeNode $v, array $D, array $B, array $P): void
    {
        if ($v instanceof FileNode) {
            $lists = $run->needCode ? $this->fileCode($run, $v, $D, $B, $P) : [];
            if ($run->needLines) {
                $lists[FileNode::LINES] = $v->lines();
            }
            $mark = count($run->hits);
        } else {
            // Węzeł z indeksu przed sparsowaniem pliku zna tylko deklaracje podrzędne.
            $lists = ($run->indexable && $v instanceof StubNode && !$v->materialized) ? [$v->stubChildren] : $v->roleLists();
            $mark = null;
        }
        $zeros = array_fill(0, count($run->plans), 0);
        foreach ($lists as $list) {
            $N = $zeros;
            $G = $zeros;
            foreach ($list as $child) {
                $N = $this->visit($run, $child, $D, $B, $P, $N, $G);
                if ($run->found) {
                    return;
                }
                foreach ($N as $k => $m) {
                    $G[$k] |= $m;
                }
            }
        }
        if ($mark !== null && count($run->hits) > $mark + 1) {
            // Kolejność dokumentu w pliku: bajt początku; sortowanie stabilne zostawia przodka
            // przed potomkiem o równym początku (dokument 03, rozdział 8.3).
            $tail = array_slice($run->hits, $mark, null, true);
            uasort($tail, static fn (array $a, array $b): int => $a[0]->range()->startByte <=> $b[0]->range()->startByte);
            $run->hits = array_slice($run->hits, 0, $mark, true) + $tail;
        }
    }

    /**
     * Węzły kodu pliku, przez które ma przejść dopasowanie: drzewo pliku, lista deklaracji z indeksu
     * albo nic, gdy plik nie może zawierać dopasowania (dokument 03, rozdziały 8.2 i 9).
     *
     * @param list<int> $D stany dostępne potomkom pliku przez `//`
     * @param list<int> $B stany dostępne przez `/`
     * @param list<int> $P stany węzła pliku
     *
     * @return array<string, list<TreeNode>>
     */
    private function fileCode(Run $run, FileNode $file, array $D, array $B, array $P): array
    {
        if ($file->isParsed()) {
            return $file->roleLists();
        }
        $file->resolveLanguage();
        if ($file->language === null) {
            return $file->roleLists();
        }
        $tree = $file->tree();
        $plans = array_keys($run->plans);
        if ($tree->prefilter) {
            $plans = $this->reachablePlans($run, $file, $D, $B, $P);
            if ($plans === []) {
                $tree->stats->skipped++;

                return [];
            }
        }
        $entry = $tree->indexEntry($file);
        if ($entry !== null) {
            if ($tree->prefilter) {
                $plans = array_values(array_filter($plans, static fn (int $k): bool => Prefilter::entryAllows($run->plans[$k], $entry)));
                if ($plans === []) {
                    $tree->stats->skipped++;

                    return [];
                }
            }
            if ($run->indexable) {
                $roots = $file->stubRoots();
                if ($roots !== null) {
                    $tree->stats->indexOnly++;

                    return ['declarations' => $roots];
                }
            }
        }
        if ($tree->prefilter && !$run->semantic) {
            $content = $file->content();
            $possible = false;
            foreach ($plans as $k) {
                if (Prefilter::satisfied($run->condition($k), $content)) {
                    $possible = true;
                    break;
                }
            }
            if (!$possible) {
                $tree->stats->skipped++;

                return [];
            }
        }

        return $file->roleLists();
    }

    /**
     * Selektory złożone, których ostatni krok może dopasować węzeł kodu pliku przy stanach, z jakimi
     * przejście wchodzi do pliku. Krok `file` i `dir` nie dopasowuje węzłów kodu, a krok kodu
     * z `:path()` albo `:lang()` niespełnionym dla pliku nie dopasuje żadnego jego węzła.
     *
     * @param list<int> $D
     * @param list<int> $B
     * @param list<int> $P
     *
     * @return list<int>
     */
    private function reachablePlans(Run $run, FileNode $file, array $D, array $B, array $P): array
    {
        $plans = [];
        foreach ($run->plans as $k => $steps) {
            $count = count($steps);
            // Bit ostatniego kroku musi powstać w pliku, więc stan odziedziczony go nie zawiera.
            $state = ($D[$k] | $B[$k] | $P[$k]) & ((1 << $count) - 1);
            foreach ($steps as $i => $step) {
                if ((($state >> $i) & 1) === 1 && $this->mayMatchIn($step, $file)) {
                    $state |= 1 << ($i + 1);
                }
            }
            if ((($state >> $count) & 1) === 1) {
                $plans[] = $k;
            }
        }

        return $plans;
    }

    private function mayMatchIn(Step $step, FileNode $file): bool
    {
        if (!Prefilter::mayMatchCode($step) || !$this->availableIn($step, $file)) {
            return false;
        }
        foreach ($step->pseudos as $pseudo) {
            // Obie pseudoklasy testują plik węzła, więc wynik jest wspólny dla wszystkich węzłów pliku.
            if (($pseudo->name === 'path' || $pseudo->name === 'lang') && !$this->pseudo($pseudo, $file)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Odtwarza łańcuch dopasowania od końca (dokument 02, rozdział 5, „Przechwycenia”).
     *
     * @return array<string, TreeNode>
     */
    private function captures(Run $run, int $k, TreeNode $v): array
    {
        $steps = $run->plans[$k];
        $captures = [];
        $current = $v;
        for ($i = count($steps); $i >= 1; $i--) {
            $step = $steps[$i - 1];
            foreach ($step->pseudos as $pseudo) {
                if ($pseudo->name === 'as' && isset($pseudo->args[0])) {
                    $captures[$pseudo->args[0]->text] = $current;
                }
            }
            if ($i === 1) {
                break;
            }
            $bit = $i - 1;
            $has = static fn (TreeNode $u): bool => ((($run->state[spl_object_id($u)][$k] ?? 0) >> $bit) & 1) === 1;
            $found = null;
            switch ($step->combinator) {
                case '>':
                    $found = $current->parent;
                    break;
                case '//':
                case '/':
                    for ($a = $current->parent; $a !== null; $a = $a->parent) {
                        if ($has($a)) {
                            $found = $a;
                            break;
                        }
                        if ($step->combinator === '/' && $a->boundary) {
                            break;
                        }
                    }
                    break;
                case '+':
                    $found = $current->siblings()[$current->index - 1] ?? null;
                    break;
                case '~':
                    $list = $current->siblings();
                    for ($j = $current->index - 1; $j >= 0; $j--) {
                        if ($has($list[$j])) {
                            $found = $list[$j];
                            break;
                        }
                    }
                    break;
            }
            if ($found === null) {
                break;
            }
            $current = $found;
        }
        // Kolejność kluczy jak w selektorze, od pierwszego kroku.
        return array_reverse($captures, true);
    }

    /**
     * Argument `:is()`, `:not()`, `:in()`: dopasowanie w górę drzewa z nawrotami; pierwszy krok
     * nie jest związany z kontekstem zapytania.
     *
     * @param list<Step> $steps
     */
    private function matchesUp(array $steps, int $i, TreeNode $v): bool
    {
        $step = $steps[$i];
        if (!$this->test($step, $v)) {
            return false;
        }
        if ($i === 0) {
            return true;
        }
        switch ($step->combinator) {
            case '>':
                return $v->parent !== null && $this->matchesUp($steps, $i - 1, $v->parent);
            case '//':
            case '/':
                for ($a = $v->parent; $a !== null; $a = $a->parent) {
                    if ($this->matchesUp($steps, $i - 1, $a)) {
                        return true;
                    }
                    if ($step->combinator === '/' && $a->boundary) {
                        return false;
                    }
                }

                return false;
            case '+':
                $previous = $v->index > 0 ? ($v->siblings()[$v->index - 1] ?? null) : null;

                return $previous !== null && $this->matchesUp($steps, $i - 1, $previous);
            case '~':
                $list = $v->siblings();
                for ($j = $v->index - 1; $j >= 0; $j--) {
                    if ($this->matchesUp($steps, $i - 1, $list[$j])) {
                        return true;
                    }
                }

                return false;
        }

        return false;
    }

    private function test(Step $step, TreeNode $v): bool
    {
        $kind = $step->kind;
        if ($v->kind === 'line') {
            if ($kind !== 'line') {
                return false;
            }
        } elseif ($kind !== Step::ANY_KIND) {
            if (!isset($v->kinds[$kind])) {
                return false;
            }
        } elseif ($v->kind === WorkspaceTree::ROOT_KIND) {
            return false;
        }
        $file = $v->file;
        if ($file !== null && $file !== $v && $file->language !== null && !$this->availableIn($step, $file)) {
            return false;
        }
        foreach ($step->flags as $flag) {
            if (!isset($v->flags[$flag->text])
                && !($v instanceof FileNode && isset($v->flagSet()[$flag->text]))) {
                return false;
            }
        }
        foreach ($step->roles as $role) {
            if ($v->role !== $role->text) {
                return false;
            }
        }
        foreach ($step->names as $name) {
            if ($v->name === null
                || !$this->patternMatches($name, (string) $v->shortName, (string) $v->fullName, $v->separator, $v->caseInsensitive)) {
                return false;
            }
        }
        foreach ($step->attrs as $attr) {
            if (!$this->attr($attr, $v)) {
                return false;
            }
        }
        // `:has()` przechodzi poddrzewo, więc sprawdza się go po tańszych pseudoklasach.
        foreach ($step->pseudos as $pseudo) {
            if ($pseudo->name !== 'has' && !$this->pseudo($pseudo, $v)) {
                return false;
            }
        }
        foreach ($step->pseudos as $pseudo) {
            if ($pseudo->name === 'has' && !$this->pseudo($pseudo, $v)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rodzaj albo flaga spoza wersji języka pliku nie dopasowuje w nim niczego (dokument 02, rozdział 2.7).
     */
    private function availableIn(Step $step, FileNode $file): bool
    {
        $key = spl_object_id($step) . ':' . $file->lang . ':' . $file->langVersion;
        if (isset($this->available[$key])) {
            return $this->available[$key];
        }
        $schema = $file->language?->schema();
        $version = (string) $file->langVersion;
        $ok = true;
        if ($schema !== null) {
            $since = $schema->kindSince($step->kind);
            if ($since !== null && Version::compare($version, $since) < 0) {
                $ok = false;
            }
            foreach ($step->flags as $flag) {
                $since = $schema->flagSince($flag->text, $step->kind);
                if ($since !== null && Version::compare($version, $since) < 0) {
                    $ok = false;
                }
            }
        }

        return $this->available[$key] = $ok;
    }

    private function patternMatches(Value $pattern, string $short, string $full, string $separator, bool $foldCase): bool
    {
        if ($pattern->isRegex()) {
            // Wyrażenie z dosłownym separatorem porównuje się z nazwą pełną (dokument 02, rozdział 3.3).
            $subject = str_contains($pattern->text, preg_quote($separator)) ? $full : $short;

            return preg_match($this->regex($pattern, $foldCase), $subject) === 1;
        }
        $glob = $pattern->text;
        if (str_contains($glob, $separator)) {
            if (str_starts_with($glob, $separator)) {
                $glob = substr($glob, strlen($separator));
            }
            $subject = $full;
        } else {
            $subject = $short;
        }

        return preg_match(Glob::name($glob, $separator, $foldCase), $foldCase ? Glob::foldAscii($subject) : $subject) === 1;
    }

    private function regex(Value $regex, bool $foldCase): string
    {
        $flags = $regex->flags . (($foldCase && !str_contains($regex->flags, 'i')) ? 'i' : '');

        return $this->regexes[$flags . "\0" . $regex->text] ??= '~' . str_replace('~', '\~', $regex->text) . '~' . $flags;
    }

    private function attr(AttrTest $test, TreeNode $v): bool
    {
        $actual = $v->attr($test->key);
        if ($test->operator === null || $test->value === null) {
            return $actual !== null && $actual !== '' && $actual !== []
                && !($actual instanceof CompositeValue && $actual->text === '');
        }
        if ($actual === null) {
            return $test->operator === '!=';
        }
        if ($test->operator === '!=') {
            return !$this->compare($test, '=', $actual, $test->value, $v);
        }

        return $this->compare($test, $test->operator, $actual, $test->value, $v);
    }

    private function compare(AttrTest $test, string $op, mixed $actual, Value $expected, TreeNode $v): bool
    {
        $key = $test->key;
        $text = $expected->text;
        if ($expected->isRegex()) {
            if ($op !== '=' && $op !== '~=') {
                return false;
            }
            if (isset(self::NAME_REF_ATTRS[$key])) {
                return $this->nameRef($actual, $op, $expected, $v);
            }
            $regex = $this->regex($expected, $v->caseInsensitive && ($key === 'name' || $key === 'fqn'));
            foreach (self::strings($actual) as $string) {
                if (preg_match($regex, $string) === 1) {
                    return true;
                }
            }

            return false;
        }
        $ordering = in_array($op, ['=', '<', '<=', '>', '>='], true);
        switch (CommonSchema::ATTR_TYPES[$key] ?? null) {
            case CommonSchema::TYPE_NUMBER:
                if ($ordering && is_numeric($actual)) {
                    return self::order((float) $actual <=> (float) $text, $op);
                }
                break;
            case CommonSchema::TYPE_SIZE:
                if ($ordering) {
                    return self::order((float) $actual <=> self::size($text), $op);
                }
                break;
            case CommonSchema::TYPE_DATE:
                if ($ordering) {
                    return self::order((float) $actual <=> $this->date($text, $test), $op);
                }
                break;
            case CommonSchema::TYPE_VERSION:
                if ($ordering) {
                    return Version::test((string) $actual, $op, $text);
                }
                break;
        }
        if (isset(self::NAME_REF_ATTRS[$key])) {
            return $this->nameRef($actual, $op, $expected, $v);
        }
        if ($actual instanceof CompositeValue) {
            if ($op === '~=') {
                foreach ($actual->parts as $part) {
                    if (self::stringOp('=', $part, $text, true)) {
                        return true;
                    }
                }

                return false;
            }

            return self::stringOp($op, $actual->text, $text, true);
        }
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if (self::stringOp($op === '~=' ? '=' : $op, self::scalar($item), $text, false)) {
                    return true;
                }
            }

            return false;
        }
        $foldCase = $v->caseInsensitive && ($key === 'name' || $key === 'fqn');

        return self::stringOp($op === '~=' ? '=' : $op, self::scalar($actual), $text, $foldCase);
    }

    /**
     * Atrybuty `class`, `extends`, `implements`, `uses`: wartość bez separatora porównuje się z nazwą
     * krótką, wartość z separatorem z nazwą pełną (dokument 02, rozdział 3.4).
     */
    private function nameRef(mixed $actual, string $op, Value $expected, TreeNode $v): bool
    {
        foreach (self::strings($actual) as $full) {
            if ($op === '=' || $op === '~=') {
                $position = strrpos($full, $v->separator);
                $short = $position === false ? $full : substr($full, $position + strlen($v->separator));
                if ($this->patternMatches($expected, $short, $full, $v->separator, $v->caseInsensitive)) {
                    return true;
                }
            } elseif (self::stringOp($op, $full, $expected->text, $v->caseInsensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if ($value instanceof CompositeValue) {
            return [$value->text];
        }
        if (is_array($value)) {
            return array_map(self::scalar(...), array_values($value));
        }

        return [self::scalar($value)];
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    private static function order(int $comparison, string $op): bool
    {
        return match ($op) {
            '=' => $comparison === 0,
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            default => false,
        };
    }

    private static function stringOp(string $op, string $actual, string $expected, bool $foldCase): bool
    {
        if ($foldCase) {
            $actual = Glob::foldAscii($actual);
            $expected = Glob::foldAscii($expected);
        }

        return match ($op) {
            '=' => $actual === $expected,
            '^=' => str_starts_with($actual, $expected),
            '$=' => str_ends_with($actual, $expected),
            '*=' => str_contains($actual, $expected),
            '<', '<=', '>', '>=' => self::order(
                is_numeric($actual) && is_numeric($expected) ? (float) $actual <=> (float) $expected : strcmp($actual, $expected),
                $op,
            ),
            default => false,
        };
    }

    private static function size(string $text): float
    {
        $multiplier = match (strtolower(substr($text, -1))) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        return (float) $text * $multiplier;
    }

    /**
     * Chwila oznaczona datą z selektora (dokument 02, rozdział 3.4). Data lokalna pominięta przy
     * zmianie czasu zależy od strefy obszaru roboczego, więc zgłasza ją dopiero wykonanie zapytania.
     */
    private function date(string $text, AttrTest $test): float
    {
        if (isset($this->dates[$text])) {
            return $this->dates[$text];
        }
        if (preg_match('/\A-([0-9]+)([dhm])\z/', $text, $m) === 1) {
            $unit = ['d' => 86400, 'h' => 3600, 'm' => 60][$m[2]];

            return $this->dates[$text] = $this->now - (int) $m[1] * $unit;
        }
        $hasZone = preg_match('/(Z|[+-][0-9]{2}:[0-9]{2})\z/', $text) === 1;
        $local = str_contains($text, 'T') ? $text : $text . 'T00:00:00';
        try {
            $date = new \DateTimeImmutable($local, $this->timezone);
        } catch (\Exception) {
            $date = null;
        }
        if ($date === null || (!$hasZone && $date->format('Y-m-d\TH:i:s') !== $local)) {
            throw new SelectorError(SelectorErrorCode::BadValue, $test->pos + 1, sprintf(
                'Data "%s" nie istnieje w strefie %s.',
                $text,
                $this->timezone->getName(),
            ));
        }

        return $this->dates[$text] = (float) $date->format('U.u');
    }

    private function pseudo(Pseudo $pseudo, TreeNode $v): bool
    {
        $args = $pseudo->args;
        switch ($pseudo->name) {
            case 'as':
                return true;
            case 'is':
                return isset($args[0]->selectors) && $this->matches($args[0]->selectors, $v);
            case 'not':
                return isset($args[0]->selectors) && !$this->matches($args[0]->selectors, $v);
            case 'in':
                if (!isset($args[0]->selectors)) {
                    return false;
                }
                for ($a = $v->parent; $a !== null; $a = $a->parent) {
                    if ($this->matches($args[0]->selectors, $a)) {
                        return true;
                    }
                }

                return false;
            case 'has':
                return isset($args[0]->selectors) && $this->has($args[0], $v);
            case 'nth':
                $n = (int) $args[0]->text;
                if ($n > 0) {
                    return $v->index === $n - 1;
                }

                return $v->index === count($v->siblings()) + $n;
            case 'empty':
                foreach ($v->roleLists() as $role => $list) {
                    if ($list !== [] && $role !== 'comments' && $role !== FileNode::LINES) {
                        return false;
                    }
                }

                return true;
            case 'contains':
                return str_contains($v->text(), $args[0]->text);
            case 'matches':
                return preg_match($this->regex($args[0], false), $v->text()) === 1;
            case 'line':
                if ($v->file === null) {
                    return false;
                }
                $range = $v->range();
                $n = (int) $args[0]->text;

                return $range->startLine <= $n && $n <= $range->endLine;
            case 'lines':
                if ($v->file === null) {
                    return false;
                }
                $range = $v->range();
                $parts = explode('..', $args[0]->text, 2);
                $from = $parts[0] === '' ? 1 : (int) $parts[0];
                $to = count($parts) === 1 ? $from : ($parts[1] === '' ? PHP_INT_MAX : (int) $parts[1]);

                return $range->startLine >= $from && $range->endLine <= $to;
            case 'lang':
                return $this->lang($args[0]->text, $v);
            case 'path':
                $path = $v instanceof DirNode ? $v->path : $v->file?->path;
                if ($path === null) {
                    return false;
                }

                return $args[0]->isRegex()
                    ? preg_match($this->regex($args[0], false), $path) === 1
                    : Glob::matchesPath($args[0]->text, $path);
            case 'extends':
            case 'implements':
            case 'uses':
                $actual = $v->attr($pseudo->name);

                return $actual !== null && $this->nameRef($actual, '=', $args[0], $v);
            case 'arg':
                return $this->arg((int) $args[0]->text, $args[1]->selectors ?? null, $v);
            case 'subtype-of':
                $table = $v->file?->tree()->symbols();
                $key = $table?->keyOf((string) $v->file?->path, $v->range()->startByte, $v->kind);
                if ($table === null || !$table->isType($key)) {
                    return false;
                }
                foreach ($table->supertypes((string) $key) as $full) {
                    $position = strrpos($full, $v->separator);
                    $short = $position === false ? $full : substr($full, $position + strlen($v->separator));
                    if ($this->patternMatches($args[0], $short, $full, $v->separator, $v->caseInsensitive)) {
                        return true;
                    }
                }

                return false;
            case 'referenced':
            case 'unused':
                $table = $v->file?->tree()->symbols();
                $key = $table?->keyOf((string) $v->file?->path, $v->range()->startByte, $v->kind);
                if ($table === null || !$table->isSymbol($key)) {
                    return false;
                }

                return $table->referenced((string) $key) === ($pseudo->name === 'referenced');
        }
        if (isset($this->aliases[$pseudo->name])) {
            return $this->matches($this->aliases[$pseudo->name], $v);
        }
        if (isset($this->pseudos[$pseudo->name])) {
            return (bool) ($this->pseudos[$pseudo->name])($v, ...array_map(static fn (Value $a): string => $a->text, $args));
        }

        return false;
    }

    private function lang(string $argument, TreeNode $v): bool
    {
        $file = $v->file;
        if ($file === null || preg_match('/\A([a-z][a-z0-9-]*)(?:(!=|<=|>=|=|<|>)([0-9.]+))?\z/', $argument, $m) !== 1) {
            return false;
        }
        $file->resolveLanguage();
        if ($file->lang !== $m[1] && !in_array($m[1], $file->language?->aliases() ?? [], true)) {
            return false;
        }

        return !isset($m[2]) || Version::test((string) $file->langVersion, $m[2], $m[3]);
    }

    private function arg(int $n, ?SelectorList $selectors, TreeNode $v): bool
    {
        $list = $v->roleList('args');
        $arg = $list[$n > 0 ? $n - 1 : count($list) + $n] ?? null;
        $value = $arg?->roleList('value')[0] ?? null;

        return $value !== null && $selectors !== null && $this->matches($selectors, $value);
    }

    /**
     * `:has(r)`: przejście poddrzewa węzła albo jego późniejszego rodzeństwa z węzłem jako kontekstem.
     */
    private function has(Value $argument, TreeNode $v): bool
    {
        $key = spl_object_id($argument) . ':' . spl_object_id($v);
        if (isset($this->hasCache[$key])) {
            return $this->hasCache[$key];
        }
        $found = false;
        foreach ($argument->selectors->selectors ?? [] as $complex) {
            $run = new Run([$complex]);
            $run->capturing = false;
            $run->stopOnFirst = true;
            $first = $complex->steps[0]->combinator;
            if ($first === '+' || $first === '~') {
                $list = $v->siblings();
                $N = [1];
                $G = [1];
                for ($j = $v->index + 1, $count = count($list); $j < $count && !$run->found; $j++) {
                    $N = $this->visit($run, $list[$j], [0], [0], [0], $N, $G);
                    $G[0] |= $N[0];
                }
            } else {
                $this->descend($run, $v, [1], [1], [1]);
            }
            if ($run->found) {
                $found = true;
                break;
            }
        }

        return $this->hasCache[$key] = $found;
    }

    /**
     * @param list<TreeNode> $contexts
     */
    private function strictCheck(SelectorList $list, array $contexts): void
    {
        $steps = [];
        self::collectSteps($list, $steps);
        $seen = [];
        foreach ($contexts as $context) {
            foreach (self::filesOf($context) as $file) {
                $file->resolveLanguage();
                $key = $file->lang . ':' . $file->langVersion;
                if ($file->language === null || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $schema = $file->language->schema();
                $version = (string) $file->langVersion;
                foreach ($steps as $step) {
                    $since = $schema->kindSince($step->kind);
                    if ($since !== null && Version::compare($version, $since) < 0) {
                        throw new SelectorError(SelectorErrorCode::KindNotInVersion, $step->pos + 1, sprintf(
                            'Rodzaj "%s" istnieje od wersji %s języka %s; plik "%s" ma wersję %s.',
                            $step->kind,
                            $since,
                            $file->lang,
                            $file->path,
                            $version,
                        ));
                    }
                    foreach ($step->flags as $flag) {
                        if (in_array($flag->text, CommonSchema::flags(), true) && !$schema->knowsFlag($flag->text)) {
                            throw new SelectorError(SelectorErrorCode::FlagNotInLanguage, $flag->pos + 1, sprintf(
                                'Flaga ".%s" nie występuje w języku %s.',
                                $flag->text,
                                $file->lang,
                            ));
                        }
                        $since = $schema->flagSince($flag->text, $step->kind);
                        if ($since !== null && Version::compare($version, $since) < 0) {
                            throw new SelectorError(SelectorErrorCode::KindNotInVersion, $flag->pos + 1, sprintf(
                                'Flaga ".%s" istnieje od wersji %s języka %s; plik "%s" ma wersję %s.',
                                $flag->text,
                                $since,
                                $file->lang,
                                $file->path,
                                $version,
                            ));
                        }
                    }
                }
            }
        }
    }

    /**
     * @param list<Step> $steps
     */
    private static function collectSteps(SelectorList $list, array &$steps): void
    {
        foreach ($list->selectors as $complex) {
            foreach ($complex->steps as $step) {
                $steps[] = $step;
                foreach ($step->pseudos as $pseudo) {
                    foreach ($pseudo->args as $arg) {
                        if ($arg->selectors !== null) {
                            self::collectSteps($arg->selectors, $steps);
                        }
                    }
                }
            }
        }
    }

    /**
     * @return iterable<FileNode>
     */
    private static function filesOf(TreeNode $node): iterable
    {
        if ($node instanceof FileNode) {
            yield $node;
        } elseif ($node->file !== null) {
            yield $node->file;
        } else {
            foreach ($node->roles as $list) {
                foreach ($list as $child) {
                    yield from self::filesOf($child);
                }
            }
        }
    }
}
