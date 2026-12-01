<?php

declare(strict_types=1);

namespace Octant\Workspace;

/**
 * Kolejność dokumentu ścieżek: segment po segmencie, segmenty bajt po bajcie (dokument 02, rozdział 3.8).
 * Zwykłe sortowanie napisów daje inny wynik, bo `.` (0x2E) poprzedza `/` (0x2F): `a.php` przed `a/z.php`.
 */
final class PathOrder
{
    public static function compare(string $a, string $b): int
    {
        $left = explode('/', $a);
        $right = explode('/', $b);
        // Operator <=> na tablicach porównuje najpierw liczbę elementów, dlatego pętla.
        foreach ($left as $i => $segment) {
            if (!isset($right[$i])) {
                return 1;
            }
            $order = strcmp($segment, $right[$i]);
            if ($order !== 0) {
                return $order <=> 0;
            }
        }

        return count($left) <=> count($right);
    }

    /**
     * @template T
     *
     * @param array<string, T> $byPath
     *
     * @return array<string, T>
     */
    public static function sortKeys(array $byPath): array
    {
        uksort($byPath, static fn (int|string $a, int|string $b): int => self::compare((string) $a, (string) $b));

        return $byPath;
    }
}
