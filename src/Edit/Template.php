<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Hit;
use Octant\Tree\TreeNode;

/**
 * Szablon tekstowy ze wstawkami (dokument 03, rozdział 4.1) i reguły tekstu wieloliniowego
 * (rozdział 5.1).
 */
final class Template
{
    private const PLACEHOLDER = '/\\\\\{\{|\{\{\s*(@?[A-Za-z_][A-Za-z0-9_-]*(?:\.[A-Za-z_][A-Za-z0-9_-]*)?)(?:\[(-?[0-9]+)\])?\s*\}\}|\{\{/';

    /**
     * Rozwija szablon dla dopasowania. Wynik ma znaki końca linii `\n`.
     *
     * @param string $indent wcięcie kotwicy
     * @param bool   $inline pierwsza linia trafia w środek istniejącej linii, więc nie dostaje wcięcia
     *
     * @throws EditError kod `bad-template`
     */
    public static function expand(string $template, Hit $hit, string $indent, bool $inline): string
    {
        return self::layout($template, $indent, $inline, static fn (string $line, string $lineIndent): string => (string) preg_replace_callback(
            self::PLACEHOLDER,
            static function (array $m) use ($hit, $lineIndent): string {
                if ($m[0] === '\\{{') {
                    return '{{';
                }
                if (!isset($m[1]) || $m[1] === '') {
                    throw new EditError(EditErrorCode::BadTemplate, 'Niepoprawna wstawka szablonu; dosłowny ciąg "{{" zapisuje się "\\{{".');
                }

                return self::value($hit, $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null, $lineIndent);
            },
            $line,
        ));
    }

    /**
     * Tekst bez wstawek ułożony według tych samych reguł wcięć co szablon.
     */
    public static function plain(string $text, string $indent, bool $inline): string
    {
        return self::layout($text, $indent, $inline, static fn (string $line): string => $line);
    }

    /**
     * @param \Closure(string, string): string $expand linia szablonu i wcięcie linii pliku, w której stanie
     */
    private static function layout(string $template, string $indent, bool $inline, \Closure $expand): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $template));
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                // Pusta linia nie dostaje wcięcia (rozdział 5.1, reguła 3).
                $lines[$index] = $index === 0 && $inline ? $line : '';
                continue;
            }
            $lineIndent = $indent . substr($line, 0, strspn($line, " \t"));
            $lines[$index] = (($index === 0 && $inline) ? '' : $indent) . $expand($line, $index === 0 && $inline ? $indent : $lineIndent);
        }

        return implode("\n", $lines);
    }

    private static function value(Hit $hit, string $name, ?int $index, string $lineIndent): string
    {
        $node = $hit->node;
        if ($name[0] === '@') {
            $role = substr($name, 1);
            $children = $node->roleList($role);
            if ($children === []) {
                throw new EditError(EditErrorCode::BadTemplate, sprintf('Wstawka "{{%s}}": węzeł "%s" nie ma dzieci w roli "%s".', $name, $node->kind, $role));
            }
            if ($index === null) {
                $first = $children[0];
                $last = $children[count($children) - 1];
                $content = (string) $first->file?->content();
                $start = $first->range()->startByte;

                return self::moved(substr($content, $start, $last->range()->endByte - $start), $first, $lineIndent);
            }
            $child = $children[$index < 0 ? count($children) + $index : $index - 1] ?? null;
            if ($index === 0 || $child === null) {
                throw new EditError(EditErrorCode::BadTemplate, sprintf('Wstawka "{{%s[%d]}}": rola "%s" ma %d dzieci.', $name, $index, $role, count($children)));
            }

            return self::moved($child->text(), $child, $lineIndent);
        }
        if ($index !== null) {
            throw new EditError(EditErrorCode::BadTemplate, sprintf('Wstawka "{{%s[%d]}}": indeks jest dozwolony tylko przy roli.', $name, $index));
        }
        if ($name === 'self') {
            return self::moved($node->text(), $node, $lineIndent);
        }
        if ($name === 'name') {
            return $node->name ?? throw new EditError(EditErrorCode::BadTemplate, sprintf('Wstawka "{{name}}": węzeł "%s" nie ma nazwy.', $node->kind));
        }
        $capture = $hit->captures()[$name] ?? null;
        if ($capture instanceof TreeNode) {
            return self::moved($capture->text(), $capture, $lineIndent);
        }
        // Przechwycenie ma pierwszeństwo przed atrybutem o tej samej nazwie (rozdział 4.1).
        $known = str_contains($name, '.')
            ? isset($hit->captures()[strstr($name, '.', true)]) && Hit::isField($name)
            : Hit::isField($name);
        if (!$known) {
            throw new EditError(EditErrorCode::BadTemplate, sprintf('Nieznana wstawka "{{%s}}".', $name));
        }
        $value = $hit->field($name);
        if ($value === null) {
            throw new EditError(EditErrorCode::BadTemplate, sprintf('Wstawka "{{%s}}": węzeł nie ma tego atrybutu.', $name));
        }
        if (is_array($value)) {
            return implode(', ', array_map(strval(...), $value));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    /**
     * Tekst wstawki traci wcięcie bezwzględne swojego węzła i dostaje wcięcie linii szablonu
     * (rozdział 5.1, reguła 2).
     */
    private static function moved(string $text, TreeNode $node, string $lineIndent): string
    {
        if (!str_contains($text, "\n")) {
            return $text;
        }
        $own = SourceText::indentAt((string) $node->file?->content(), $node->range()->startByte);

        return SourceText::reindent($text, $own, $lineIndent);
    }
}
