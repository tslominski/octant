<?php

declare(strict_types=1);

namespace Octant\Edit;

/**
 * Normalizacja, wykrywanie konfliktów i nakładanie edycji jednego pliku
 * (dokument 03, rozdział 5.3, kroki 1–3).
 */
final class EditMerger
{
    /**
     * @param list<TextEdit> $edits edycje jednego pliku
     *
     * @return array{string, list<array{int, int}>, list<TextEdit>} nowa treść, zakresy wstawionego tekstu
     *                                                                w nowej treści, edycje pominięte
     *
     * @throws EditError kod `edit-conflict`
     */
    public static function apply(string $file, string $content, array $edits): array
    {
        $length = strlen($content);
        $insertions = [];
        $ranged = [];
        foreach ($edits as $edit) {
            if ($edit->end > $length) {
                throw new EditError(EditErrorCode::EditConflict, sprintf('Edycja [%d, %d) wychodzi poza plik.', $edit->start, $edit->end), $file, $edits);
            }
            if ($edit->isInsertion() && $edit->once) {
                $insertions[sprintf('once:%d:%d:%s', $edit->start, $edit->rank, $edit->text)] ??= $edit;
            } elseif ($edit->isInsertion()) {
                $insertions[] = $edit;
            } else {
                // Dwie identyczne edycje o niepustym zakresie liczą się jako jedna.
                $ranged[sprintf('%d:%d:%s', $edit->start, $edit->end, $edit->text)] ??= $edit;
            }
        }
        $ranged = array_values($ranged);
        usort($ranged, static fn (TextEdit $a, TextEdit $b): int => [$a->start, $b->end, $a->order] <=> [$b->start, $a->end, $b->order]);

        $skipped = [];
        /** @var list<array{start: int, end: int, text: string, members: list<TextEdit>}> $groups */
        $groups = [];
        foreach ($ranged as $edit) {
            $last = count($groups) - 1;
            if ($last < 0 || $edit->start >= $groups[$last]['end']) {
                $groups[] = ['start' => $edit->start, 'end' => $edit->end, 'text' => $edit->text, 'members' => [$edit]];
                continue;
            }
            $group = $groups[$last];
            $container = null;
            foreach ($group['members'] as $member) {
                if ($member->start === $edit->start && $member->end === $edit->end) {
                    throw new EditError(EditErrorCode::EditConflict, sprintf('Dwie edycje zakresu [%d, %d) mają różny tekst.', $edit->start, $edit->end), $file, [$member, $edit]);
                }
                if ($member->start <= $edit->start && $edit->end <= $member->end) {
                    $container = $member;
                    break;
                }
            }
            if ($container !== null) {
                $skipped[] = $edit;
                continue;
            }
            if ($group['text'] === '' && $edit->isRemoval()) {
                // Usunięcia częściowo zachodzące: jedno usunięcie o zakresie będącym sumą.
                $groups[$last]['end'] = max($group['end'], $edit->end);
                $groups[$last]['members'][] = $edit;
                continue;
            }
            throw new EditError(
                EditErrorCode::EditConflict,
                sprintf('Edycje [%d, %d) i [%d, %d) zachodzą na siebie częściowo.', $group['start'], $group['end'], $edit->start, $edit->end),
                $file,
                [...$group['members'], $edit],
            );
        }

        usort($insertions, static fn (TextEdit $a, TextEdit $b): int => [$a->start, $a->rank, $a->order] <=> [$b->start, $b->rank, $b->order]);
        /** @var list<array{int, int, string}> $pieces */
        $pieces = [];
        $kept = [];
        foreach ($insertions as $insertion) {
            if (self::inside($groups, $insertion->start)) {
                $skipped[] = $insertion;
            } else {
                $kept[] = $insertion;
            }
        }

        // Kolejność w punkcie: najpierw wstawienia w kolejności dodania, potem edycja niepusta.
        // Wstawienie w punkcie styku scalonych usunięć dzieli usunięcie na dwie części.
        $next = 0;
        foreach ($groups as $group) {
            $start = $group['start'];
            while ($next < count($kept) && $kept[$next]->start <= $group['start']) {
                $pieces[] = [$kept[$next]->start, $kept[$next]->start, $kept[$next]->text];
                $next++;
            }
            while ($next < count($kept) && $kept[$next]->start < $group['end']) {
                $at = $kept[$next]->start;
                if ($at > $start) {
                    $pieces[] = [$start, $at, ''];
                    $start = $at;
                }
                $pieces[] = [$at, $at, $kept[$next]->text];
                $next++;
            }
            $pieces[] = [$start, $group['end'], $group['text']];
        }
        for (; $next < count($kept); $next++) {
            $pieces[] = [$kept[$next]->start, $kept[$next]->start, $kept[$next]->text];
        }

        $out = '';
        $cursor = 0;
        $inserted = [];
        foreach ($pieces as [$start, $end, $text]) {
            $out .= substr($content, $cursor, $start - $cursor);
            if ($text !== '') {
                $inserted[] = [strlen($out), strlen($out) + strlen($text)];
                $out .= $text;
            }
            $cursor = $end;
        }
        $out .= substr($content, $cursor);

        usort($skipped, static fn (TextEdit $a, TextEdit $b): int => $a->order <=> $b->order);

        return [$out, $inserted, $skipped];
    }

    /**
     * Wstawienie w punkcie `p` leży wewnątrz edycji `[a, b)` tylko wtedy, gdy `a < p < b`.
     *
     * @param list<array{start: int, end: int, text: string, members: list<TextEdit>}> $groups
     */
    private static function inside(array $groups, int $point): bool
    {
        foreach ($groups as $group) {
            if ($point <= $group['start']) {
                return false;
            }
            if ($point >= $group['end']) {
                continue;
            }
            foreach ($group['members'] as $member) {
                if ($member->start < $point && $point < $member->end) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
}
