<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Selector\Ast\Value;

/**
 * Lekser sterowany przez parser: tryb (selektor, wartość, argument) zależy od miejsca w gramatyce
 * (dokument 02, rozdział 4, reguła 1), więc parser wywołuje metodę czytającą token właściwy dla trybu.
 * Pozycje są numerami punktów kodowych od 0.
 */
final class Lexer
{
    private const COMBINATORS = ['//', '/', '>', '+', '~'];
    private const OPERATORS = ['!=', '^=', '$=', '*=', '~=', '<=', '>=', '=', '<', '>'];

    /** @var list<string> */
    private array $chars;
    private int $length;
    private int $i = 0;

    public function __construct(string $text)
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            throw new SelectorError(SelectorErrorCode::Syntax, 1, 'Tekst selektora nie jest poprawnym UTF-8.');
        }
        $this->chars = $chars;
        $this->length = count($chars);
    }

    public function position(): int
    {
        return $this->i;
    }

    public function eof(): bool
    {
        return $this->i >= $this->length;
    }

    public function peek(int $offset = 0): string
    {
        return $this->chars[$this->i + $offset] ?? '';
    }

    public function lookingAt(string $ascii): bool
    {
        for ($k = 0, $n = strlen($ascii); $k < $n; $k++) {
            if ($this->peek($k) !== $ascii[$k]) {
                return false;
            }
        }

        return true;
    }

    public function advance(int $count = 1): void
    {
        $this->i += $count;
    }

    public function skipWhitespace(): bool
    {
        $start = $this->i;
        while (!$this->eof() && Chars::isWhitespace($this->chars[$this->i])) {
            $this->i++;
        }

        return $this->i > $start;
    }

    public function fail(SelectorErrorCode $code, string $message, ?int $at = null): never
    {
        throw new SelectorError($code, ($at ?? $this->i) + 1, $message);
    }

    public function expect(string $char): void
    {
        if ($this->peek() !== $char) {
            $this->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano "%s"%s.', $char, $this->found()));
        }
        $this->i++;
    }

    public function found(): string
    {
        return $this->eof() ? ', a tekst się skończył' : sprintf(', znaleziono "%s"', $this->peek());
    }

    public function atString(): bool
    {
        return $this->peek() === '"' || $this->peek() === "'";
    }

    public function atRegex(): bool
    {
        return $this->peek() === 'r' && ($this->peek(1) === '"' || $this->peek(1) === "'");
    }

    public function readCombinator(): ?string
    {
        foreach (self::COMBINATORS as $combinator) {
            if ($this->lookingAt($combinator)) {
                $this->i += strlen($combinator);

                return $combinator;
            }
        }

        return null;
    }

    public function readOperator(): ?string
    {
        foreach (self::OPERATORS as $operator) {
            if ($this->lookingAt($operator)) {
                $this->i += strlen($operator);

                return $operator;
            }
        }

        return null;
    }

    /**
     * Napis w cudzysłowie albo apostrofach. Jedyna sekwencja ucieczki to `\\` (jeden znak `\`);
     * pojedynczy `\` jest zwykłym znakiem i nie chroni znaku zamykającego (dokument 02, rozdział 3.3).
     *
     * @param bool $verbatim treść wyrażenia regularnego: bez zamiany `\\`
     */
    public function readString(bool $verbatim = false): string
    {
        $quote = $this->peek();
        $start = $this->i;
        $this->i++;
        $from = $this->i;
        while (!$this->eof() && $this->chars[$this->i] !== $quote) {
            $this->i++;
        }
        if ($this->eof()) {
            $this->fail(SelectorErrorCode::Syntax, 'Niezamknięty napis.', $start);
        }
        $value = implode('', array_slice($this->chars, $from, $this->i - $from));
        $this->i++;

        return $verbatim ? $value : Chars::unescape($value);
    }

    public function readRegex(): Value
    {
        $start = $this->i;
        $this->i++;
        $body = $this->readString(true);
        $flags = $this->readWhile(static fn (string $c): bool => in_array($c, ['i', 's', 'u', 'x'], true));
        $next = $this->peek();
        if (Chars::isLetter($next) || Chars::isDigit($next)) {
            $this->fail(
                SelectorErrorCode::Syntax,
                sprintf('Znak "%s" bezpośrednio po flagach wyrażenia regularnego; dozwolone flagi: i, s, u, x.', $next),
            );
        }

        return Value::regex($body, $flags, $start);
    }

    public function readIdent(): string
    {
        if (!Chars::isLetter($this->peek())) {
            $this->fail(SelectorErrorCode::Syntax, sprintf('Oczekiwano identyfikatora%s.', $this->found()));
        }

        return $this->readWhile(Chars::isIdentChar(...));
    }

    public function readBare(): string
    {
        return Chars::unescape($this->readWhile(Chars::isBareChar(...)));
    }

    public function readVarName(): string
    {
        return $this->readWhile(Chars::isVarChar(...));
    }

    public function readRawValue(): string
    {
        return Chars::unescape($this->readWhile(
            static fn (string $c): bool => $c !== ']' && $c !== '"' && $c !== "'" && !Chars::isWhitespace($c),
        ));
    }

    public function readRawArg(): string
    {
        return Chars::unescape($this->readWhile(
            static fn (string $c): bool => $c !== ')' && $c !== ',' && $c !== '"' && $c !== "'"
                && !Chars::isWhitespace($c),
        ));
    }

    /**
     * @param callable(string): bool $accept
     */
    private function readWhile(callable $accept): string
    {
        $start = $this->i;
        while (!$this->eof() && $accept($this->chars[$this->i])) {
            $this->i++;
        }

        return implode('', array_slice($this->chars, $start, $this->i - $start));
    }
}
