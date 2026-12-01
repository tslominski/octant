<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Selector\Ast\AttrTest;
use Octant\Selector\Ast\ComplexSelector;
use Octant\Selector\Ast\Name;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;

/**
 * Parser zstępujący gramatyki z dokumentu 02, rozdział 4. Zgłasza wyłącznie błędy `syntax`
 * i `missing-combinator`; zgodność ze schematem i deklaracjami pseudoklas sprawdza Validator.
 */
final class Parser
{
    /** Selektor główny: domyślny kombinator początkowy `//`. */
    public const MODE_TOP = 'top';

    private Lexer $lexer;

    public function __construct(
        private readonly PseudoRegistry $pseudos,
    ) {
    }

    /**
     * @param string $mode MODE_TOP, Value::MODE_RELATIVE albo Value::MODE_NESTED
     */
    public function parse(string $text, string $mode = self::MODE_TOP): SelectorList
    {
        $this->lexer = new Lexer($text);
        $list = $this->selectorList($mode, null);
        $this->lexer->skipWhitespace();
        if (!$this->lexer->eof()) {
            $this->lexer->fail(SelectorErrorCode::Syntax, sprintf('Nieoczekiwany znak "%s".', $this->lexer->peek()));
        }

        return $list;
    }

    private function selectorList(string $mode, ?string $closing): SelectorList
    {
        $selectors = [];
        do {
            $selectors[] = $this->complex($mode, $closing);
            $this->lexer->skipWhitespace();
            $more = $this->lexer->peek() === ',';
            if ($more) {
                $this->lexer->advance();
            }
        } while ($more);

        return new SelectorList($selectors);
    }

    private function complex(string $mode, ?string $closing): ComplexSelector
    {
        $lexer = $this->lexer;
        $lexer->skipWhitespace();
        $at = $lexer->position();
        $combinator = $lexer->readCombinator();
        $explicit = $combinator !== null;
        if ($explicit && $mode === Value::MODE_NESTED) {
            $lexer->fail(
                SelectorErrorCode::Syntax,
                'Kombinator na początku argumentu :is(), :not(), :in() i :arg() jest niedozwolony.',
                $at,
            );
        }
        if (!$explicit && $mode !== Value::MODE_NESTED) {
            $combinator = '//';
        }

        $steps = [];
        while (true) {
            $lexer->skipWhitespace();
            $steps[] = $this->step($combinator, $explicit);
            $hadWhitespace = $lexer->skipWhitespace();
            if ($lexer->eof() || $lexer->peek() === ',' || ($closing !== null && $lexer->peek() === $closing)) {
                break;
            }
            $combinator = $lexer->readCombinator();
            $explicit = true;
            if ($combinator === null) {
                $char = $lexer->peek();
                $startsStep = Chars::isBareChar($char)
                    || in_array($char, ['$', '"', "'", '#', '.', '@', '[', ':'], true);
                if ($hadWhitespace && $startsStep) {
                    $lexer->fail(
                        SelectorErrorCode::MissingCombinator,
                        'Brak kombinatora między krokami. Użyj "//" (wewnątrz) albo "/" (bezpośrednio w).',
                    );
                }
                $lexer->fail(SelectorErrorCode::Syntax, sprintf('Nieoczekiwany znak "%s".', $char));
            }
        }

        return new ComplexSelector($steps);
    }

    private function step(?string $combinator, bool $explicit): Step
    {
        $lexer = $this->lexer;
        $start = $lexer->position();
        $kind = Step::ANY_KIND;
        $names = [];
        $flags = [];
        $roles = [];
        $attrs = [];
        $pseudos = [];
        $hasHead = false;
        $pathSugar = false;

        if ($lexer->atRegex()) {
            $lexer->fail(SelectorErrorCode::Syntax, 'Wyrażenie regularne nie może zaczynać kroku; użyj #r"…".');
        }
        if ($lexer->atString()) {
            $value = $lexer->readString();
            if ($lexer->lookingAt('()')) {
                $lexer->advance(2);
                $kind = 'call';
                $flags[] = new Name('function', $start);
                $names[] = Value::glob($value, $start);
            } else {
                $kind = 'file';
                $pathSugar = true;
                $pseudos[] = new Pseudo('path', [Value::glob($value, $start)], true, $start);
            }
            $hasHead = true;
        } elseif ($lexer->peek() === '$') {
            $lexer->advance();
            $name = $lexer->readVarName();
            if ($name === '') {
                $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano nazwy zmiennej po "$"%s.', $lexer->found()));
            }
            $kind = 'variable';
            $names[] = Value::glob($name, $start);
            $hasHead = true;
        } elseif (Chars::isBareChar($lexer->peek())) {
            $word = $lexer->readBare();
            if ($lexer->lookingAt('()')) {
                $lexer->advance(2);
                $kind = 'call';
                $flags[] = new Name('function', $start);
                $names[] = Value::glob($word, $start);
            } elseif ($word !== '*') {
                if (!Chars::isIdent($word)) {
                    $lexer->fail(SelectorErrorCode::Syntax, sprintf('"%s" nie jest nazwą rodzaju.', $word), $start);
                }
                $kind = $word;
                if ($lexer->peek() === '|') {
                    $lexer->advance();
                    $kind = $word . '|' . $lexer->readIdent();
                }
            }
            $hasHead = true;
        }

        $qualifiers = 0;
        while (true) {
            $char = $lexer->peek();
            if ($char === '#') {
                $lexer->advance();
                $names[] = $this->namePattern();
            } elseif ($char === '.') {
                $lexer->advance();
                $at = $lexer->position();
                $flags[] = new Name($lexer->readIdent(), $at);
            } elseif ($char === '@') {
                $lexer->advance();
                $at = $lexer->position();
                $roles[] = new Name($lexer->readIdent(), $at);
            } elseif ($char === '[') {
                $lexer->advance();
                $attrs[] = $this->attr();
            } elseif ($char === ':') {
                $lexer->advance();
                $pseudos[] = $this->pseudo();
            } else {
                break;
            }
            $qualifiers++;
        }
        if (!$hasHead && $qualifiers === 0) {
            $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano kroku%s.', $lexer->found()), $start);
        }

        return new Step($combinator, $explicit, $kind, $names, $flags, $roles, $attrs, $pseudos, $start, $pathSugar);
    }

    private function namePattern(): Value
    {
        $lexer = $this->lexer;
        $at = $lexer->position();
        if ($lexer->atRegex()) {
            return $lexer->readRegex();
        }
        if ($lexer->atString()) {
            return Value::glob($lexer->readString(), $at);
        }
        $name = $lexer->readBare();
        if ($name === '') {
            $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano wzorca nazwy po "#"%s.', $lexer->found()));
        }

        return Value::glob($name, $at);
    }

    private function attr(): AttrTest
    {
        $lexer = $this->lexer;
        $lexer->skipWhitespace();
        $at = $lexer->position();
        $key = $lexer->readIdent();
        $lexer->skipWhitespace();
        if ($lexer->peek() === ']') {
            $lexer->advance();

            return new AttrTest($key, null, null, $at);
        }
        $operator = $lexer->readOperator();
        if ($operator === null) {
            $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano operatora albo "]"%s.', $lexer->found()));
        }
        $lexer->skipWhitespace();
        $valueAt = $lexer->position();
        if ($lexer->atRegex()) {
            $value = $lexer->readRegex();
        } elseif ($lexer->atString()) {
            $value = Value::string($lexer->readString(), $valueAt);
        } else {
            $raw = $lexer->readRawValue();
            if ($raw === '') {
                $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano wartości atrybutu%s.', $lexer->found()));
            }
            $value = Value::raw($raw, $valueAt);
        }
        $lexer->skipWhitespace();
        $lexer->expect(']');

        return new AttrTest($key, $operator, $value, $at);
    }

    private function pseudo(): Pseudo
    {
        $lexer = $this->lexer;
        $at = $lexer->position() - 1;
        $name = $lexer->readIdent();
        if ($lexer->peek() !== '(') {
            return new Pseudo($name, [], false, $at);
        }
        $lexer->advance();
        // Nieznana pseudoklasa: każdy argument czytany w trybie argumentu (dokument 02, rozdział 4, reguła 1).
        $decl = $this->pseudos->get($name) ?? new PseudoDecl();
        $args = [];
        while (true) {
            $lexer->skipWhitespace();
            $type = $decl->typeAt(count($args));
            if ($type === PseudoDecl::SELECTORS || $type === PseudoDecl::RELATIVE) {
                $argAt = $lexer->position();
                $args[] = Value::selectors($this->selectorList($type, ')'), $type, $argAt);
                $lexer->skipWhitespace();
                break;
            }
            $args[] = $this->simpleArgument($type);
            $lexer->skipWhitespace();
            if ($lexer->peek() !== ',') {
                break;
            }
            $lexer->advance();
        }
        $lexer->expect(')');

        return new Pseudo($name, $args, true, $at);
    }

    /**
     * Argument według gramatyki: string | regex | raw-arg. Postać w drzewie zależy od typu z deklaracji.
     */
    private function simpleArgument(string $type): Value
    {
        $lexer = $this->lexer;
        $at = $lexer->position();
        if ($lexer->atRegex()) {
            return $lexer->readRegex();
        }
        if ($lexer->atString()) {
            $value = $lexer->readString();

            return $type === PseudoDecl::PATTERN ? Value::glob($value, $at) : Value::string($value, $at);
        }
        $raw = $lexer->readRawArg();
        if ($raw === '') {
            $lexer->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano argumentu pseudoklasy%s.', $lexer->found()));
        }

        return match ($type) {
            PseudoDecl::PATTERN => Value::glob($raw, $at),
            PseudoDecl::STRING => Value::string($raw, $at),
            default => Value::raw($raw, $at),
        };
    }
}
