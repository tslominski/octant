<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Schema\SchemaSet;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Value;
use Octant\Selector;

/**
 * Kompilacja tekstu selektora (dokument 03, rozdział 8.1): lekser i parser, rozwinięcie skrótów,
 * walidacja względem schematów, kompilacja wyrażeń regularnych.
 */
final class SelectorCompiler
{
    private PseudoRegistry $pseudos;

    public function __construct(
        private readonly SchemaSet $schemas,
        ?PseudoRegistry $pseudos = null,
    ) {
        $this->pseudos = $pseudos ?? new PseudoRegistry();
    }

    /**
     * Rejestruje pseudoklasę użytkownika (dokument 03, rozdział 6.4).
     *
     * @param list<string> $types    typy argumentów z PseudoDecl::USER_TYPES
     * @param int          $optional liczba argumentów opcjonalnych, liczona od końca
     */
    public function withPseudo(string $name, array $types = [], int $optional = 0): self
    {
        $copy = clone $this;
        $copy->pseudos = $this->pseudos->with($name, $types, $optional);

        return $copy;
    }

    /**
     * Rejestruje alias selektora: pseudoklasę bez argumentów. Treść aliasu jest argumentem
     * pseudoklasy, więc podlega regułom :is() (bez kombinatora początkowego, bez :as()).
     *
     * @throws SelectorError gdy treść aliasu nie jest poprawnym selektorem
     */
    public function withAlias(string $name, string $selector): self
    {
        $body = SugarExpander::expand((new Parser($this->pseudos))->parse($selector, Value::MODE_NESTED));
        (new Validator($this->schemas, $this->pseudos))->validate($body, Value::MODE_NESTED, true);

        return $this->withPseudo($name);
    }

    /**
     * Etapy 1–3: drzewo selektora po rozwinięciu skrótów, bez walidacji względem schematu.
     *
     * @throws SelectorError kody `syntax` i `missing-combinator`
     */
    public function parse(string $text): SelectorList
    {
        return SugarExpander::expand((new Parser($this->pseudos))->parse($text));
    }

    /**
     * Etapy 1–3 dla argumentu metody wariantu funkcyjnego (dokument 03, rozdział 3.3).
     *
     * @param string $mode Parser::MODE_TOP, Value::MODE_RELATIVE albo Value::MODE_NESTED
     *
     * @throws SelectorError kody `syntax` i `missing-combinator`
     */
    public function parseAs(string $text, string $mode): SelectorList
    {
        return SugarExpander::expand((new Parser($this->pseudos))->parse($text, $mode));
    }

    /**
     * Etapy 4–5 dla drzewa zbudowanego wywołaniami metod.
     *
     * @throws SelectorError
     */
    public function check(SelectorList $tree): Selector
    {
        (new Validator($this->schemas, $this->pseudos))->validate($tree);

        return new Selector($tree);
    }

    /**
     * Etapy 1–5.
     *
     * @throws SelectorError
     */
    public function compile(string $text): Selector
    {
        $tree = $this->parse($text);
        (new Validator($this->schemas, $this->pseudos))->validate($tree);

        return new Selector($tree);
    }
}
