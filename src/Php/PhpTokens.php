<?php

declare(strict_types=1);

namespace Octant\Php;

/**
 * Tokeny pliku z pozycjami bajtowymi. Edytor szuka w nich modyfikatorów, nawiasów i klamr,
 * których drzewo php-parsera nie zapisuje jako węzłów.
 */
final class PhpTokens
{
    private const SKIPPED = [T_WHITESPACE => true, T_COMMENT => true, T_DOC_COMMENT => true];
    private const OPENING = ['(' => ')', '[' => ']', '{' => '}', '#[' => ']', '{$' => '}', '${' => '}'];

    /** @var list<\PhpToken> */
    public readonly array $all;

    public function __construct(string $code)
    {
        $this->all = \PhpToken::tokenize($code);
    }

    /**
     * Indeks tokenu, w którym leży bajt, albo -1.
     */
    public function indexAt(int $pos): int
    {
        $low = 0;
        $high = count($this->all) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $token = $this->all[$middle];
            if ($pos < $token->pos) {
                $high = $middle - 1;
            } elseif ($pos >= $token->pos + strlen($token->text)) {
                $low = $middle + 1;
            } else {
                return $middle;
            }
        }

        return -1;
    }

    /**
     * Pierwszy token znaczący zaczynający się na pozycji albo za nią; -1, gdy takiego nie ma.
     */
    public function firstFrom(int $pos): int
    {
        $index = $this->indexAt($pos);
        if ($index === -1) {
            return -1;
        }
        if ($this->all[$index]->pos < $pos || isset(self::SKIPPED[$this->all[$index]->id])) {
            return $this->next($index);
        }

        return $index;
    }

    public function next(int $index): int
    {
        for ($i = $index + 1; $i < count($this->all); $i++) {
            if (!isset(self::SKIPPED[$this->all[$i]->id])) {
                return $i;
            }
        }

        return -1;
    }

    public function prev(int $index): int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (!isset(self::SKIPPED[$this->all[$i]->id])) {
                return $i;
            }
        }

        return -1;
    }

    public function text(int $index): string
    {
        return $index < 0 ? '' : $this->all[$index]->text;
    }

    public function pos(int $index): int
    {
        return $this->all[$index]->pos;
    }

    public function end(int $index): int
    {
        return $this->all[$index]->pos + strlen($this->all[$index]->text);
    }

    /**
     * Indeks tokenu zamykającego dla nawiasu albo klamry otwierającej; -1, gdy brak pary.
     */
    public function closing(int $open): int
    {
        if ($open < 0 || !isset(self::OPENING[$this->all[$open]->text])) {
            return -1;
        }
        $depth = 0;
        for ($i = $open; $i < count($this->all); $i++) {
            $text = $this->all[$i]->text;
            if (isset(self::OPENING[$text]) && !$this->literal($i)) {
                $depth++;
            } elseif (($text === ')' || $text === ']' || $text === '}') && !$this->literal($i)) {
                if (--$depth === 0) {
                    return $i;
                }
            }
        }

        return -1;
    }

    /**
     * Indeks tokenu otwierającego dla nawiasu albo klamry zamykającej; -1, gdy brak pary.
     */
    public function opening(int $close): int
    {
        if ($close < 0) {
            return -1;
        }
        $depth = 0;
        for ($i = $close; $i >= 0; $i--) {
            $text = $this->all[$i]->text;
            if (($text === ')' || $text === ']' || $text === '}') && !$this->literal($i)) {
                $depth++;
            } elseif (isset(self::OPENING[$text]) && !$this->literal($i)) {
                if (--$depth === 0) {
                    return $i;
                }
            }
        }

        return -1;
    }

    /**
     * Znak nawiasu wewnątrz napisu z interpolacją albo HTML jest tekstem, nie nawiasem.
     */
    private function literal(int $index): bool
    {
        $id = $this->all[$index]->id;

        return $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML || $id === T_CONSTANT_ENCAPSED_STRING;
    }
}
