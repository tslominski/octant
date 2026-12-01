<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Build\Fragment;
use Octant\Edit\EditError;
use Octant\Language\Version;
use PhpParser\Comment\Doc;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;
use Octant\Edit\EditErrorCode;

/**
 * Wydruk fragmentu w PHP (dokument 03, rozdział 13.5): fragment → węzły nikic/php-parser →
 * `PrettyPrinter\Standard`. Teksty źródłowe podane przez użytkownika (typy, wartości, ciała)
 * trafiają do wydruku bez interpretacji.
 */
final class PhpFragmentPrinter
{
    private const MAX_LINE = 120;
    private const FILE_LEVEL = ['namespace', 'import', 'class', 'interface', 'trait', 'enum', 'function', 'const', 'declare'];
    private const CLASS_LIKE = ['class', 'interface', 'trait', 'enum'];

    /** Modyfikatory, które PHP ma dla rodzaju; flagi słownika spoza listy są błędem `not-applicable`. */
    private const MODIFIERS = [
        'class' => ['abstract', 'final', 'readonly'],
        'method' => ['public', 'protected', 'private', 'static', 'abstract', 'final'],
        'property' => ['public', 'protected', 'private', 'static', 'readonly'],
        'const' => ['public', 'protected', 'private', 'final'],
        'param' => ['variadic', 'by-ref', 'public', 'protected', 'private', 'readonly'],
    ];

    private const BITS = [
        'public' => Modifiers::PUBLIC, 'protected' => Modifiers::PROTECTED, 'private' => Modifiers::PRIVATE,
        'static' => Modifiers::STATIC, 'abstract' => Modifiers::ABSTRACT, 'final' => Modifiers::FINAL,
        'readonly' => Modifiers::READONLY,
    ];

    /** @var array<string, string> znacznik → tekst użytkownika w miejscu instrukcji albo składowej */
    private array $blocks = [];
    /** @var array<string, string> znacznik → tekst użytkownika w miejscu parametru */
    private array $inline = [];

    public function __construct(
        private readonly PhpSchema $schema,
        private readonly string $version,
        private readonly string $indent = '    ',
        private readonly string $base = '',
    ) {
    }

    /**
     * @param list<Fragment|string> $items
     * @param bool                  $fileLevel fragmenty są instrukcjami najwyższego poziomu pliku
     *
     * @throws EditError kody `not-applicable` i `version`
     */
    public function print(array $items, bool $fileLevel = false): string
    {
        $this->blocks = [];
        $this->inline = [];
        $nodes = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $nodes[] = [null, $this->block($item, false)];
                continue;
            }
            if ($fileLevel && !in_array($item->kind, self::FILE_LEVEL, true)) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Fragment rodzaju "%s" nie może stać na poziomie pliku PHP.', $item->kind));
            }
            $nodes[] = [$item->kind, $this->node($item, null, $fileLevel)];
        }
        $out = (new Standard(['indent' => $this->indent]))->prettyPrint(self::spaced($nodes, false));
        // Pusta linia z `Stmt\Nop` dostaje od drukarki wcięcie; pusta linia wydruku nie ma znaków.
        $out = (string) preg_replace('/^[ \t]+$/m', '', $out);
        foreach ($this->inline as $key => $text) {
            $out = str_replace('$' . $key, $text, $out);
        }
        // Łamanie sygnatur przed wstawieniem tekstów ciał: linie tekstu użytkownika zostają bez zmian.
        $lines = explode("\n", $out);
        foreach ($lines as $i => $line) {
            $wrapped = $this->wrapSignature($line);
            if ($wrapped === $line) {
                continue;
            }
            $lines[$i] = $wrapped;
            // Po złamaniu listy parametrów klamra otwierająca stoi w linii nawiasu zamykającego (PSR-12).
            if (isset($lines[$i + 1]) && trim($lines[$i + 1]) === '{') {
                $lines[$i] .= ' {';
                unset($lines[$i + 1]);
            }
        }
        $out = implode("\n", $lines);
        foreach ($this->blocks as $key => $text) {
            $out = (string) preg_replace_callback(
                '/^([ \t]*)(?:use )?' . preg_quote($key, '/') . ';$/m',
                static function (array $m) use ($text): string {
                    $lines = explode("\n", rtrim(str_replace("\r\n", "\n", $text), "\n"));

                    // Pusta linia tekstu nie dostaje wcięcia.
                    return implode("\n", array_map(static fn (string $line): string => $line === '' ? '' : $m[1] . $line, $lines));
                },
                $out,
            );
        }

        // Drukarka kończy deklarację `namespace X;` znakiem końca linii; wydruk fragmentu go nie ma.
        return rtrim($out, "\n");
    }

    /**
     * Sygnatura, której linia razem z wcięciem miejsca wstawienia przekracza 120 znaków, dostaje
     * każdy parametr w osobnej linii (dokument 03, rozdział 13.5, reguła 3).
     */
    private function wrapSignature(string $line): string
    {
        if (mb_strlen($this->base . $line) <= self::MAX_LINE
            || preg_match('/^([ \t]*)(.*\bfunction\b[^(]*)\(/', $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $line;
        }
        $open = $m[0][1] + strlen($m[0][0]) - 1;
        $parts = [];
        $depth = 0;
        $quote = null;
        $from = $open + 1;
        $close = null;
        for ($i = $from, $n = strlen($line); $i < $n; $i++) {
            $c = $line[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' && $depth === 0) {
                $close = $i;
                break;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = trim(substr($line, $from, $i - $from));
                $from = $i + 1;
            }
        }
        if ($close === null || trim(substr($line, $open + 1, $close - $open - 1)) === '') {
            return $line;
        }
        $parts[] = trim(substr($line, $from, $close - $from));
        $indent = $m[1][0];
        $inner = $indent . $this->indent;
        $trailing = Version::compare($this->version, '8.0') >= 0 ? ',' : '';

        return substr($line, 0, $open + 1) . "\n" . $inner . implode(",\n" . $inner, $parts) . $trailing . "\n" . $indent . substr($line, $close);
    }

    private function need(string $min, string $what): void
    {
        if (Version::compare($this->version, $min) < 0) {
            throw new EditError(EditErrorCode::Version, sprintf('%s istnieje od wersji %s języka php; wydruk ma wersję %s.', $what, $min, $this->version));
        }
    }

    private function needType(?string $type, string $position): void
    {
        if ($type === null) {
            return;
        }
        $since = $this->schema->typeSince($type, $position);
        if ($since !== null) {
            $this->need($since, sprintf('Typ "%s"', $type));
        }
    }

    /**
     * Tekst użytkownika jako węzeł: nazwa drukowana dosłownie.
     */
    private static function raw(string $text): Expr
    {
        return new Expr\ConstFetch(new Node\Name($text));
    }

    private function block(string $text, bool $member): Stmt
    {
        $key = '__OCTANT_TEXT_' . (count($this->blocks) + count($this->inline)) . '__';
        $this->blocks[$key] = $text;

        return $member ? new Stmt\TraitUse([new Node\Name($key)]) : new Stmt\Expression(self::raw($key));
    }

    /**
     * @return list<Stmt>
     */
    private function body(Fragment $fragment, bool $member): array
    {
        $out = [];
        foreach ($fragment->children(Fragment::ROLE_BODY) as $child) {
            $node = $child instanceof Fragment ? $this->node($child, $fragment, false) : $this->block($child, $member);
            assert($node instanceof Stmt);
            $out[] = [$child instanceof Fragment ? $child->kind : null, $node];
        }

        return self::spaced($out, $member);
    }

    /**
     * Puste linie między deklaracjami fragmentów: w klasie między składowymi różnego rodzaju
     * i między metodami; poza klasą między blokiem `use` a następną deklaracją. Tekst użytkownika
     * nie dostaje pustych linii.
     *
     * @param list<array{?string, Stmt}> $items rodzaj fragmentu (null dla tekstu) i węzeł
     *
     * @return list<Stmt>
     */
    private static function spaced(array $items, bool $member): array
    {
        $out = [];
        $previous = null;
        foreach ($items as [$kind, $node]) {
            if ($previous !== null && $kind !== null) {
                $gap = $member
                    ? ($kind !== $previous || $kind === 'method')
                    : ($previous === 'import' && $kind !== 'import');
                if ($gap) {
                    $out[] = new Stmt\Nop();
                }
            }
            $out[] = $node;
            $previous = $kind;
        }

        return $out;
    }

    /**
     * @return list<Node\Param>
     */
    private function params(Fragment $fragment): array
    {
        $out = [];
        foreach ($fragment->children(Fragment::ROLE_PARAMS) as $child) {
            if ($child instanceof Fragment) {
                $node = $this->node($child, $fragment, false);
                assert($node instanceof Node\Param);
                $out[] = $node;
                continue;
            }
            $key = '__OCTANT_TEXT_' . (count($this->blocks) + count($this->inline)) . '__';
            $this->inline[$key] = $child;
            $out[] = new Node\Param(new Expr\Variable($key));
        }

        return $out;
    }

    private function flags(Fragment $fragment): int
    {
        $allowed = self::MODIFIERS[$fragment->kind] ?? [];
        $bits = 0;
        foreach ($fragment->flags() as $flag) {
            if (!in_array($flag, $allowed, true)) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('PHP nie ma modyfikatora "%s" dla rodzaju "%s".', $flag, $fragment->kind));
            }
            $bits |= self::BITS[$flag] ?? 0;
        }

        return $bits;
    }

    /**
     * @return list<Node\Name>
     */
    private static function names(string|array|null $value): array
    {
        return array_map(static fn (string $name): Node\Name => new Node\Name($name), (array) $value);
    }

    private static function text(Fragment $fragment, string $key): ?string
    {
        $value = $fragment->attribute($key);
        if (is_array($value)) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Atrybut "%s" rodzaju "%s" nie jest listą.', $key, $fragment->kind));
        }

        return $value;
    }

    private static function named(Fragment $fragment): string
    {
        return $fragment->name ?? throw new EditError(EditErrorCode::NotApplicable, sprintf('Fragment rodzaju "%s" wymaga nazwy.', $fragment->kind));
    }

    private function node(Fragment $f, ?Fragment $parent, bool $fileLevel): Node
    {
        $flags = $this->flags($f);
        $typeText = self::text($f, 'type');
        $type = $typeText === null ? null : new Node\Identifier($typeText);
        switch ($f->kind) {
            case 'namespace':
                $node = new Stmt\Namespace_($f->name === null ? null : new Node\Name($f->name), $this->body($f, false));
                break;
            case 'import':
                $node = new Stmt\Use_([new Node\UseItem(new Node\Name(self::named($f)), self::text($f, 'alias'))]);
                break;
            case 'class':
                if ($f->hasFlag('readonly')) {
                    $this->need('8.2', 'Klasa readonly');
                }
                $extends = (array) $f->attribute('extends');
                if (count($extends) > 1) {
                    throw new EditError(EditErrorCode::NotApplicable, 'Klasa PHP ma najwyżej jedną klasę bazową.');
                }
                $node = new Stmt\Class_(self::named($f), [
                    'flags' => $flags,
                    'extends' => $extends === [] ? null : new Node\Name($extends[0]),
                    'implements' => self::names($f->attribute('implements')),
                    'stmts' => $this->body($f, true),
                ]);
                break;
            case 'interface':
                $node = new Stmt\Interface_(self::named($f), ['extends' => self::names($f->attribute('extends')), 'stmts' => $this->body($f, true)]);
                break;
            case 'trait':
                $node = new Stmt\Trait_(self::named($f), ['stmts' => $this->body($f, true)]);
                break;
            case 'enum':
                $this->need('8.1', 'Wyliczenie');
                $node = new Stmt\Enum_(self::named($f), [
                    'scalarType' => $type,
                    'implements' => self::names($f->attribute('implements')),
                    'stmts' => $this->body($f, true),
                ]);
                break;
            case 'enum-case':
                $value = self::text($f, 'value');
                $node = new Stmt\EnumCase(self::named($f), $value === null ? null : self::raw($value));
                break;
            case 'function':
            case 'method':
                $returnsText = self::text($f, 'returns');
                $this->needType($returnsText, 'returns');
                $returns = $returnsText === null ? null : new Node\Identifier($returnsText);
                if ($f->kind === 'function') {
                    $node = new Stmt\Function_(self::named($f), ['params' => $this->params($f), 'returnType' => $returns, 'stmts' => $this->body($f, false)]);
                    break;
                }
                $bodiless = $f->hasFlag('abstract') || $parent?->kind === 'interface';
                if ($bodiless && $f->children(Fragment::ROLE_BODY) !== []) {
                    throw new EditError(EditErrorCode::NotApplicable, 'Metoda abstrakcyjna i metoda interfejsu nie mają ciała.');
                }
                $node = new Stmt\ClassMethod(self::named($f), [
                    'flags' => $flags,
                    'params' => $this->params($f),
                    'returnType' => $returns,
                    'stmts' => $bodiless ? null : $this->body($f, false),
                ]);
                break;
            case 'param':
                $this->needType($typeText, 'param');
                $default = self::text($f, 'default');
                if ($flags !== 0) {
                    // Modyfikator widoczności albo readonly czyni parametr promowanym (PHP 8.0).
                    if ($parent !== null && ($parent->kind !== 'method' || strtolower((string) $parent->name) !== '__construct')) {
                        throw new EditError(EditErrorCode::NotApplicable, 'Parametr promowany jest dozwolony tylko w metodzie __construct.');
                    }
                    if ($f->hasFlag('variadic')) {
                        throw new EditError(EditErrorCode::NotApplicable, 'Parametr promowany nie może być variadic.');
                    }
                    $this->need('8.0', 'Parametr promowany');
                    if ($f->hasFlag('readonly')) {
                        $this->need('8.1', 'Parametr promowany readonly');
                        if ($type === null) {
                            throw new EditError(EditErrorCode::NotApplicable, 'Parametr promowany readonly wymaga typu.');
                        }
                    }
                }
                $node = new Node\Param(new Expr\Variable(self::named($f)), $default === null ? null : self::raw($default), $type, $f->hasFlag('by-ref'), $f->hasFlag('variadic'), [], $flags);
                break;
            case 'property':
                if ($parent !== null && ($parent->kind === 'interface' || $parent->kind === 'enum')) {
                    throw new EditError(EditErrorCode::NotApplicable, sprintf('Rodzaj "%s" nie ma w PHP właściwości.', $parent->kind));
                }
                if ($f->hasFlag('readonly')) {
                    $this->need('8.1', 'Właściwość readonly');
                }
                if ($typeText !== null) {
                    $this->need('7.4', 'Typ właściwości');
                    $this->needType($typeText, 'property');
                }
                $default = self::text($f, 'default');
                // Właściwość PHP wymaga modyfikatora; bez żadnego drukuje się `public` (rozdział 13.5, reguła 1).
                $node = new Stmt\Property($flags === 0 ? Modifiers::PUBLIC : $flags, [new Node\PropertyItem(self::named($f), $default === null ? null : self::raw($default))], [], $type);
                break;
            case 'const':
                $value = self::text($f, 'value');
                if ($value === null) {
                    throw new EditError(EditErrorCode::NotApplicable, 'Stała wymaga wartości (atrybut "value").');
                }
                $const = new Node\Const_(self::named($f), self::raw($value));
                if ($fileLevel || $parent?->kind === 'namespace') {
                    if ($type !== null || $flags !== 0) {
                        throw new EditError(EditErrorCode::NotApplicable, 'Stała poza klasą nie ma typu ani modyfikatorów.');
                    }
                    $node = new Stmt\Const_([$const]);
                    break;
                }
                if ($type !== null) {
                    $this->need('8.3', 'Typ stałej klasy');
                    $this->needType($typeText, 'const');
                }
                if ($f->hasFlag('final')) {
                    $this->need('8.1', 'Stała final');
                }
                $node = new Stmt\ClassConst([$const], $flags, [], [], $type);
                break;
            case 'trait-use':
                if ($parent?->kind === 'interface') {
                    throw new EditError(EditErrorCode::NotApplicable, 'Interfejs PHP nie używa traitów.');
                }
                $node = new Stmt\TraitUse([new Node\Name(self::named($f))]);
                break;
            case 'declare':
                $node = new Stmt\Declare_([new Node\DeclareItem(self::named($f), self::raw(self::text($f, 'value') ?? '1'))]);
                break;
            default:
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Wtyczka PHP nie drukuje fragmentu rodzaju "%s".', $f->kind));
        }
        foreach ($f->children(Fragment::ROLE_DOC) as $doc) {
            if (is_string($doc)) {
                $node->setDocComment(new Doc($doc));
            }
        }

        return $node;
    }
}
