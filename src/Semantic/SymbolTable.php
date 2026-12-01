<?php

declare(strict_types=1);

namespace Octant\Semantic;

/**
 * Tablica symboli jednej migawki (dokument 03, rozdział 7.1): typy, symbole, odwołania rozstrzygnięte
 * i możliwe. Powstaje z wierszy `SymbolSource::symbols()` wszystkich plików obszaru roboczego;
 * rozstrzyganie między plikami (wyszukiwanie składowych, nazwy niejednoznaczne) robi ta klasa.
 */
final class SymbolTable
{
    /** @var array<string, array<string, mixed>> typy według klucza; pierwsza deklaracja wygrywa */
    private array $types = [];
    /** @var array<string, array<string, mixed>> symbole według klucza, z polem `file` */
    private array $symbols = [];
    /** @var array<string, array<string, array<string, string>>> typ → rodzaj składowej → nazwa → klucz symbolu */
    private array $members = [];
    /** @var array<string, array<string, string>> plik → "początek:rodzaj" → klucz symbolu albo typu */
    private array $byNode = [];
    /** @var array<string, list<string>> plik → klucze symboli w kolejności deklaracji (z powtórzeniami) */
    private array $declared = [];
    /** @var array<string, list<?string>> plik → cel każdego odwołania w kolejności wierszy `refs` (null = brak celu) */
    private array $targets = [];
    /** @var array<string, int> liczba odwołań rozstrzygniętych i możliwych według klucza symbolu */
    private array $counts = [];
    /** @var array<string, list<array<string, mixed>>> odwołania rozstrzygnięte według klucza celu */
    private array $resolved = [];
    /** @var list<array<string, mixed>> odwołania możliwe z polem `file` i opcjonalnie `ptarget` */
    private array $possible = [];
    /** @var array<string, array<string, list<string>>> rodzaj składowej → nazwa → klucze symboli */
    private array $byName = [];
    /** @var array<string, string> funkcje według nazwy pełnej w postaci porównywanej */
    private array $functions = [];
    /** @var array<string, list<string>> */
    private array $upCache = [];
    /** @var ?array<string, list<string>> typ → typy, dla których jest osiągalny w górę */
    private ?array $down = null;
    /** @var array<string, list<string>> */
    private array $families = [];

    /**
     * @param array<string, array<string, mixed>> $facts   wiersze plików według ścieżki, w kolejności dokumentu
     * @param array<string, SymbolSource>         $sources wtyczka każdego pliku
     * @param ?\Closure(string): string           $content treść pliku; służy numerom linii w komunikatach
     */
    public function __construct(
        private readonly array $facts,
        private readonly array $sources,
        private readonly ?\Closure $content = null,
    ) {
        foreach ($facts as $file => $rows) {
            foreach ($rows['types'] as $type) {
                $this->types[$type['key']] ??= $type + ['file' => $file];
                $this->byNode[$file][$type['start'] . ':' . $type['kind']] = $type['key'];
            }
            $this->declared[$file] = [];
            foreach ($rows['symbols'] as $symbol) {
                $key = $symbol['key'];
                $this->declared[$file][] = $key;
                if (isset($this->symbols[$key])) {
                    continue;
                }
                $this->symbols[$key] = $symbol + ['file' => $file];
                if ($symbol['member'] !== null) {
                    $this->members[$symbol['type']][$symbol['member']][$symbol['lookup']] = $key;
                }
                $this->byName[$symbol['member'] ?? $symbol['kind']][$symbol['lookup']][] = $key;
                if ($symbol['kind'] === 'function') {
                    $this->functions[$symbol['full']] = $key;
                }
                if ($symbol['start'] !== null) {
                    $this->byNode[$file][$symbol['start'] . ':' . $symbol['kind']] = $key;
                }
            }
        }
        foreach ($facts as $file => $rows) {
            $this->targets[$file] = [];
            foreach ($rows['refs'] as $ref) {
                $this->targets[$file][] = $this->resolve($ref + ['file' => $file]);
            }
        }
        foreach ($this->possible as $ref) {
            foreach ($this->possibleTargets($ref) as $key) {
                $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
            }
        }
    }

    /**
     * @param array<string, mixed> $ref
     */
    private function resolve(array $ref): ?string
    {
        switch ($ref['k']) {
            case 't':
                return $this->hit($ref['target'], $ref);
            case 'f':
                if ($ref['first'] !== null && isset($this->symbols[$ref['first']])) {
                    // PHP woła funkcję globalną, gdy plik z funkcją przestrzeni nazw nie jest załadowany.
                    $this->possible[] = ['ptarget' => $ref['second']] + $ref;

                    return $this->hit($ref['first'], $ref);
                }

                return $this->hit($ref['second'], $ref);
            case 'm':
                $found = $this->lookup($ref['type'], $ref['member'], $ref['lookup']);
                if ($found !== null) {
                    return $this->hit($found, $ref);
                }
                if ($ref['late']) {
                    $this->possible[] = $ref;
                }

                return null;
            case 'p':
                $this->possible[] = $ref;

                return null;
            case 'e':
                if (($this->types[$ref['type']]['kind'] ?? null) === 'enum') {
                    foreach ($this->members[$ref['type']]['const'] ?? [] as $key) {
                        if ($this->symbols[$key]['kind'] === 'enum-case') {
                            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
                        }
                    }
                }

                return null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ref
     */
    private function hit(string $target, array $ref): string
    {
        if (isset($this->symbols[$target])) {
            $this->counts[$target] = ($this->counts[$target] ?? 0) + 1;
            $this->resolved[$target][] = $ref;
        }

        return $target;
    }

    /**
     * Symbole, do których odwołanie możliwe może prowadzić.
     *
     * @param array<string, mixed> $ref
     *
     * @return list<string>
     */
    private function possibleTargets(array $ref): array
    {
        if (isset($ref['ptarget'])) {
            return isset($this->symbols[$ref['ptarget']]) ? [$ref['ptarget']] : [];
        }
        if ($ref['member'] !== 'function') {
            return $this->byName[$ref['member']][$ref['lookup']] ?? [];
        }
        // Napis pasuje do nazwy krótkiej albo pełnej funkcji.
        $out = $this->byName['function'][$ref['lookup']] ?? [];
        $full = $this->functions[$ref['lookup']] ?? null;
        if ($full !== null && !in_array($full, $out, true)) {
            $out[] = $full;
        }

        return $out;
    }

    /**
     * Składowa w typie, jego traitach i przodkach z tablicy (z ich traitami).
     *
     * @param array<string, true> $seen
     */
    public function lookup(string $type, string $member, string $lookup, array &$seen = []): ?string
    {
        if (isset($seen[$type]) || !isset($this->types[$type])) {
            return null;
        }
        $seen[$type] = true;
        if (isset($this->members[$type][$member][$lookup])) {
            return $this->members[$type][$member][$lookup];
        }
        $row = $this->types[$type];
        foreach ([...$row['traits'], ...$row['extends'], ...$row['implements']] as [$up]) {
            $found = $this->lookup($up, $member, $lookup, $seen);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Klucz symbolu albo typu zadeklarowanego przez węzeł. */
    public function keyOf(string $file, int $start, string $kind): ?string
    {
        return $this->byNode[$file][$start . ':' . $kind] ?? null;
    }

    public function isSymbol(?string $key): bool
    {
        return $key !== null && isset($this->symbols[$key]) && !$this->symbols[$key]['hidden'];
    }

    public function isType(?string $key): bool
    {
        return $key !== null && isset($this->types[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public function symbol(string $key): array
    {
        return $this->symbols[$key];
    }

    public function refs(string $key): int
    {
        return $this->counts[$key] ?? 0;
    }

    /**
     * Nazwy pełne typów łańcucha `extends`/`implements`, przechodnio przez typy z tablicy, bez samego typu.
     * Typ spoza tablicy kończy łańcuch, ale jego nazwa należy do wyniku.
     *
     * @return list<string>
     */
    public function supertypes(string $type): array
    {
        $out = [];
        $seen = [$type => true];
        $queue = [$type];
        while ($queue !== []) {
            $row = $this->types[array_shift($queue)] ?? null;
            if ($row === null) {
                continue;
            }
            foreach ([...$row['extends'], ...$row['implements']] as [$key, $name]) {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = (string) ($this->types[$key]['name'] ?? $name);
                $queue[] = $key;
            }
        }

        return $out;
    }

    /** Czy łańcuch typu zawiera przodka albo trait spoza tablicy, bezpośrednio albo pośrednio. */
    public function incomplete(string $type): bool
    {
        $seen = [$type => true];
        $queue = [$type];
        while ($queue !== []) {
            $row = $this->types[array_shift($queue)] ?? null;
            if ($row === null) {
                return true;
            }
            foreach ([...$row['extends'], ...$row['implements'], ...$row['traits']] as [$key]) {
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $queue[] = $key;
                }
            }
        }

        return false;
    }

    /**
     * Typy z tablicy osiągalne w górę przez `extends`, `implements` i użycie traitu, bez samego typu.
     *
     * @return list<string>
     */
    public function up(string $type): array
    {
        if (isset($this->upCache[$type])) {
            return $this->upCache[$type];
        }
        $out = [];
        $queue = [$type];
        while ($queue !== []) {
            $row = $this->types[array_shift($queue)] ?? null;
            if ($row === null) {
                continue;
            }
            foreach ([...$row['extends'], ...$row['implements'], ...$row['traits']] as [$key]) {
                if ($key !== $type && !isset($out[$key]) && isset($this->types[$key])) {
                    $out[$key] = true;
                    $queue[] = $key;
                }
            }
        }

        return $this->upCache[$type] = array_keys($out);
    }

    /**
     * Typy z tablicy, dla których podany typ jest osiągalny w górę.
     *
     * @return list<string>
     */
    public function down(string $type): array
    {
        if ($this->down === null) {
            $this->down = [];
            foreach (array_keys($this->types) as $key) {
                foreach ($this->up((string) $key) as $up) {
                    $this->down[$up][] = (string) $key;
                }
            }
        }

        return $this->down[$type] ?? [];
    }

    /**
     * Rodzina metody: metody o tej samej nazwie, inne niż `private`, w typach połączonych relacjami
     * `extends`, `implements` i użyciem traitu, przechodnio w obu kierunkach.
     *
     * @return list<string> klucze symboli, z podanym
     */
    public function family(string $key): array
    {
        if (isset($this->families[$key])) {
            return $this->families[$key];
        }
        $symbol = $this->symbols[$key];
        if ($symbol['member'] !== 'method' || $symbol['private']) {
            return [$key];
        }
        $family = [$key => true];
        $queue = [$key];
        while ($queue !== []) {
            $type = $this->symbols[array_shift($queue)]['type'];
            $down = $this->down($type);
            $related = [...$this->up($type), ...$down];
            foreach ($down as $below) {
                array_push($related, ...$this->up($below));
            }
            foreach ($related as $other) {
                $candidate = $this->members[$other]['method'][$symbol['lookup']] ?? null;
                if ($candidate !== null && !isset($family[$candidate]) && !$this->symbols[$candidate]['private']) {
                    $family[$candidate] = true;
                    $queue[] = $candidate;
                }
            }
        }
        $keys = array_map(strval(...), array_keys($family));
        foreach ($keys as $member) {
            $this->families[$member] = $keys;
        }

        return $keys;
    }

    public function referenced(string $key): bool
    {
        if ($this->refs($key) > 0) {
            return true;
        }
        $symbol = $this->symbols[$key];
        if ($symbol['member'] !== 'method') {
            return false;
        }

        return $symbol['magic'] || count($this->family($key)) > 1 || (!$symbol['private'] && $this->incomplete($symbol['type']));
    }

    /**
     * Edycje zmiany nazwy symboli i opis zmiany do kontroli przekierowania odwołań.
     *
     * @param list<?string> $keys   symbole selekcji; null oznacza węzeł bez symbolu
     * @param string        $mode   `fail`, `skip` albo `rename`
     *
     * @return list<array{string, int, int, string}> plik, początek, koniec, nowy tekst
     *
     * @throws RenameFailure
     */
    public function rename(array $keys, string $name, string $mode): array
    {
        foreach ($keys as $key) {
            if (!$this->isSymbol($key)) {
                throw new RenameFailure('not-applicable', 'Węzeł nie jest deklaracją symbolu.');
            }
        }
        $edits = [];
        foreach ($keys as $key) {
            $symbol = $this->symbols[(string) $key];
            $source = $this->sources[$symbol['file']];
            $targets = [(string) $key];
            if ($symbol['member'] === null) {
                $candidate = $source->renamedKey($symbol, $name);
                if ($candidate !== $key && (isset($this->symbols[$candidate]) || isset($this->types[$candidate]))) {
                    throw new RenameFailure('symbol-exists', sprintf('Symbol o nazwie "%s" już istnieje w tej przestrzeni nazw.', $name));
                }
            } else {
                if ($symbol['member'] === 'method') {
                    if ($symbol['magic']) {
                        throw new RenameFailure('not-applicable', sprintf('Metody magicznej "%s" nie można zmienić dyrektywą renameSymbol().', $symbol['name']));
                    }
                    $targets = $this->family((string) $key);
                    if (!$symbol['private']) {
                        foreach ($targets as $target) {
                            if ($this->incomplete($this->symbols[$target]['type'])) {
                                throw new RenameFailure('not-applicable', sprintf(
                                    'Metoda "%s" należy do klasy z przodkiem spoza obszaru roboczego; tablica symboli nie zna metod tego przodka.',
                                    $symbol['name'],
                                ));
                            }
                        }
                    }
                }
                $lookup = $source->lookupName($symbol['member'], $symbol['kind'], $name);
                foreach ($targets as $target) {
                    $type = $this->symbols[$target]['type'];
                    $existing = $this->lookup($type, $symbol['member'], $lookup);
                    if ($existing !== null && !in_array($existing, $targets, true)) {
                        throw new RenameFailure('symbol-exists', sprintf('Składowa o nazwie "%s" już istnieje w klasie albo u jej przodka.', $name));
                    }
                    foreach ($this->down($type) as $below) {
                        $own = $this->members[$below][$symbol['member']][$lookup] ?? null;
                        if ($own !== null && !in_array($own, $targets, true)) {
                            throw new RenameFailure('symbol-exists', sprintf('Składowa o nazwie "%s" już istnieje u potomka klasy.', $name));
                        }
                    }
                }
            }
            $possible = [];
            foreach ($this->possible as $ref) {
                if ($ref['s'] >= 0 && array_intersect($this->possibleTargets($ref), $targets) !== []) {
                    $possible[] = $ref;
                }
            }
            if ($possible !== [] && $mode === 'fail') {
                $places = array_map(fn (array $ref): string => $ref['file'] . ':' . $this->line($ref['file'], $ref['s']), $possible);
                throw new RenameFailure('ambiguous-reference', sprintf(
                    'Symbol "%s" ma odwołania możliwe: %s. Podaj unresolved: Unresolved::Skip albo Unresolved::Rename.',
                    $symbol['name'],
                    implode(', ', array_values(array_unique($places))),
                ));
            }
            foreach ($targets as $target) {
                $row = $this->symbols[$target];
                $edits[] = [$row['file'], $row['s'], $row['e'], ($row['dollar'] ? '$' : '') . $name];
            }
            $replace = static function (array $ref) use (&$edits, $name, $symbol): void {
                // Odwołanie zapisane aliasem importu zostaje.
                if ($ref['s'] < 0 || (isset($ref['w']) && $ref['w'] !== $symbol['lookup'])) {
                    return;
                }
                $edits[] = [$ref['file'], $ref['s'], $ref['e'], (($ref['dollar'] ?? false) ? '$' : '') . $name];
            };
            foreach ($targets as $target) {
                foreach ($this->resolved[$target] ?? [] as $ref) {
                    $replace($ref);
                }
            }
            foreach ($this->facts as $file => $rows) {
                foreach ($rows['imports'] as $import) {
                    if (in_array($import['target'], $targets, true)) {
                        $replace($import + ['file' => $file]);
                    }
                }
            }
            if ($mode === 'rename') {
                foreach ($possible as $ref) {
                    $replace($ref);
                }
            }
        }

        return $edits;
    }

    /**
     * Kontrola przekierowania odwołań (dokument 03, rozdział 7.1, wiersz `symbol-exists`): po zmianie
     * każde odwołanie rozstrzygnięte ma wskazywać obraz tego samego symbolu. Zmiana nazw nie zmienia
     * kształtu drzewa, więc wiersze symboli i odwołań obu tablic odpowiadają sobie pozycjami.
     */
    public function sameReferences(self $after): bool
    {
        $image = [];
        $taken = [];
        foreach ($this->declared as $file => $keys) {
            $other = $after->declared[$file] ?? null;
            if ($other === null || count($other) !== count($keys)) {
                return false;
            }
            foreach ($keys as $index => $key) {
                $new = $other[$index];
                if (isset($image[$key]) && $image[$key] !== $new) {
                    return false;
                }
                $image[$key] = $new;
            }
        }
        foreach ($image as $key => $new) {
            // Dwa różne symbole nie mogą dostać jednego klucza.
            if (isset($taken[$new]) && $taken[$new] !== $key) {
                return false;
            }
            $taken[$new] = $key;
        }
        foreach ($this->targets as $file => $targets) {
            $other = $after->targets[$file] ?? null;
            if ($other === null || count($other) !== count($targets)) {
                return false;
            }
            foreach ($targets as $index => $target) {
                if ($target === null) {
                    continue;
                }
                if (($image[$target] ?? $target) !== $other[$index]) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function facts(): array
    {
        return $this->facts;
    }

    /**
     * @return array<string, SymbolSource>
     */
    public function sources(): array
    {
        return $this->sources;
    }

    private function line(string $file, int $offset): int
    {
        if ($this->content === null) {
            return 0;
        }
        $text = ($this->content)($file);

        return substr_count($text, "\n", 0, min($offset, strlen($text))) + 1;
    }
}
