<?php

declare(strict_types=1);

namespace Octant\Selector\Ast;

/**
 * Wzorzec nazwy, wartość atrybutu albo argument pseudoklasy.
 */
final readonly class Value
{
    public const RAW = 'raw';
    public const STRING = 'string';
    public const GLOB = 'glob';
    public const REGEX = 'regex';
    public const SELECTORS = 'selectors';

    public const MODE_RELATIVE = 'rel';
    public const MODE_NESTED = 'sel';

    /**
     * @param string $flags flagi wyrażenia regularnego, posortowane, bez powtórzeń
     * @param string $mode  tryb listy selektorów: względny (:has) albo zagnieżdżony (:is, :not, :in, :arg)
     * @param int    $pos   pozycja pierwszego znaku w tekście selektora (punkty kodowe od 0)
     */
    private function __construct(
        public string $type,
        public string $text,
        public string $flags,
        public ?SelectorList $selectors,
        public string $mode,
        public int $pos,
    ) {
    }

    public static function raw(string $text, int $pos = 0): self
    {
        return new self(self::RAW, $text, '', null, '', $pos);
    }

    public static function string(string $text, int $pos = 0): self
    {
        return new self(self::STRING, $text, '', null, '', $pos);
    }

    public static function glob(string $text, int $pos = 0): self
    {
        return new self(self::GLOB, $text, '', null, '', $pos);
    }

    public static function regex(string $body, string $flags, int $pos = 0): self
    {
        $letters = $flags === '' ? [] : array_unique(str_split($flags));
        sort($letters);

        return new self(self::REGEX, $body, implode('', $letters), null, '', $pos);
    }

    public static function selectors(SelectorList $list, string $mode, int $pos = 0): self
    {
        return new self(self::SELECTORS, '', '', $list, $mode, $pos);
    }

    public function isRegex(): bool
    {
        return $this->type === self::REGEX;
    }

    public function isSelectors(): bool
    {
        return $this->type === self::SELECTORS;
    }
}
