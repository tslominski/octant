<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Zunifikowany diff dwóch wersji pliku (dokument 03, rozdział 4.4).
 */
final class UnifiedDiff
{
    private const CONTEXT = 3;

    /**
     * @param ?string $old null dla pliku, którego przed zmianą nie było
     */
    public static function of(string $path, ?string $old, string $new): string
    {
        if ($old === $new) {
            return '';
        }
        $a = self::lines($old ?? '');
        $b = self::lines($new);
        $ops = self::operations($a, $b);

        $out = sprintf("--- %s\n+++ b/%s\n", $old === null ? '/dev/null' : 'a/' . $path, $path);
        $count = count($ops);
        $i = 0;
        while ($i < $count) {
            if ($ops[$i][0] === ' ') {
                $i++;
                continue;
            }
            // Blok zmian z kontekstem. Jak w GNU diff -u: zmiany rozdzielone najwyżej dwoma kontekstami
            // niezmienionych linii trafiają do jednego bloku.
            $start = max(0, $i - self::CONTEXT);
            $end = $i;
            $last = $i;
            while ($end < $count && $end - $last <= 2 * self::CONTEXT + 1) {
                if ($ops[$end][0] !== ' ') {
                    $last = $end;
                }
                $end++;
            }
            $end = min($count, $last + 1 + self::CONTEXT);
            $oldStart = 1;
            $newStart = 1;
            for ($k = 0; $k < $start; $k++) {
                $oldStart += $ops[$k][0] !== '+' ? 1 : 0;
                $newStart += $ops[$k][0] !== '-' ? 1 : 0;
            }
            $oldCount = 0;
            $newCount = 0;
            $body = '';
            for ($k = $start; $k < $end; $k++) {
                [$sign, $line] = $ops[$k];
                $oldCount += $sign !== '+' ? 1 : 0;
                $newCount += $sign !== '-' ? 1 : 0;
                $body .= $sign . $line;
                if (!str_ends_with($line, "\n")) {
                    $body .= "\n\\ No newline at end of file\n";
                }
            }
            $out .= sprintf(
                "@@ -%s +%s @@\n%s",
                $oldCount === 1 ? (string) $oldStart : sprintf('%d,%d', $oldCount === 0 ? $oldStart - 1 : $oldStart, $oldCount),
                $newCount === 1 ? (string) $newStart : sprintf('%d,%d', $newCount === 0 ? $newStart - 1 : $newStart, $newCount),
                $body,
            );
            $i = $end;
        }

        return $out;
    }

    /**
     * @return list<string> linie razem ze znakiem końca linii
     */
    private static function lines(string $text): array
    {
        return $text === '' ? [] : (preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * Najdłuższy wspólny podciąg linii między wspólnym początkiem i końcem obu wersji.
     *
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<array{string, string}> znak (` `, `-`, `+`) i linia
     */
    private static function operations(array $a, array $b): array
    {
        $prefix = 0;
        $max = min(count($a), count($b));
        while ($prefix < $max && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $max - $prefix && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            $suffix++;
        }
        $middleA = array_slice($a, $prefix, count($a) - $prefix - $suffix);
        $middleB = array_slice($b, $prefix, count($b) - $prefix - $suffix);
        $n = count($middleA);
        $m = count($middleB);
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $middleA[$i] === $middleB[$j] ? $table[$i + 1][$j + 1] + 1 : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }
        $ops = [];
        for ($k = 0; $k < $prefix; $k++) {
            $ops[] = [' ', $a[$k]];
        }
        $i = 0;
        $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $middleA[$i] === $middleB[$j]) {
                $ops[] = [' ', $middleA[$i]];
                $i++;
                $j++;
            } elseif ($i < $n && ($j === $m || $table[$i + 1][$j] >= $table[$i][$j + 1])) {
                $ops[] = ['-', $middleA[$i++]];
            } else {
                $ops[] = ['+', $middleB[$j++]];
            }
        }
        for ($k = count($a) - $suffix; $k < count($a); $k++) {
            $ops[] = [' ', $a[$k]];
        }

        return $ops;
    }
}
