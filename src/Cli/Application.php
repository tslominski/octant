<?php

declare(strict_types=1);

namespace Octant\Cli;

use Octant\Edit\EditError;
use Octant\Hit;
use Octant\Language\Language;
use Octant\Language\LanguageRegistry;
use Octant\Language\Version;
use Octant\Octant;
use Octant\Rules\ReportEntry;
use Octant\Rules\RuleError;
use Octant\Rules\RuleSet;
use Octant\Schema\CommonSchema;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Printer;
use Octant\Selector\SelectorError;
use Octant\Tree\TreeNode;
use Octant\Workspace;

/**
 * Polecenie `octant` (dokument 03, rozdział 6.5) bez procesu: argumenty i katalog bieżący na wejściu,
 * tekst obu wyjść i kod wyjścia na wyjściu. Wynik jest buforowany, bo błąd oznacza puste standardowe wyjście.
 */
final class Application
{
    private const COMMANDS = ['find', 'count', 'apply', 'run', 'schema', 'explain'];
    private const FORMATS = ['text', 'json', 'ast'];
    /** Opcje z wartością i polecenia, które je przyjmują. */
    private const VALUE_OPTIONS = [
        'format' => ['find'],
        'attr' => ['apply'],
        'root' => ['apply', 'run'],
        'lang-version' => ['schema'],
    ];
    private const FLAG_OPTIONS = [
        'diff' => ['apply', 'run'],
        'write' => ['apply', 'run'],
    ];
    private const USAGE = <<<'TEXT'
        octant find <selektor> [ścieżka…] [--format=text|json|ast]
        octant count <selektor> [ścieżka…]
        octant apply <selektor> [ścieżka…] --attr klucz=wartość… [--diff] [--write] [--root=katalog]
        octant run <plik-reguł> [--diff] [--write] [--root=katalog]
        octant schema <język> [--lang-version=wersja]
        octant explain <selektor>
        TEXT;

    /**
     * @param list<string> $arguments argumenty bez nazwy programu
     * @param string       $cwd       katalog bieżący; korzeń obszaru roboczego
     */
    public function run(array $arguments, string $cwd): CliResult
    {
        try {
            [$exit, $stdout] = $this->dispatch(array_values($arguments), rtrim($cwd, '/'));

            return new CliResult($exit, $stdout);
        } catch (UsageError $error) {
            return new CliResult(CliResult::ERROR, '', sprintf("octant: %s: %s\n%s\n", $error->errorCode->value, $error->getMessage(), self::USAGE));
        } catch (SelectorError|EditError|RuleError $error) {
            return new CliResult(CliResult::ERROR, '', sprintf("octant: %s: %s\n", $error->errorCode->value, $error->getMessage()));
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string} kod wyjścia i standardowe wyjście
     */
    private function dispatch(array $arguments, string $cwd): array
    {
        $command = array_shift($arguments);
        if ($command === null) {
            throw new UsageError('Brak polecenia.');
        }
        if (!in_array($command, self::COMMANDS, true)) {
            throw new UsageError(sprintf('Nieznane polecenie "%s".', $command));
        }
        [$positional, $options] = self::parse($command, $arguments);

        return match ($command) {
            'find', 'count' => $this->find($command, $positional, $options, $cwd),
            'apply' => $this->apply($positional, $options, $cwd),
            'run' => $this->rules($positional, $options, $cwd),
            'schema' => $this->schema($positional, $options),
            'explain' => $this->explain($positional, $cwd),
        };
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{list<string>, array{diff?: true, write?: true, format?: string, root?: string, lang-version?: string, attr?: list<string>}}
     */
    private static function parse(string $command, array $arguments): array
    {
        $positional = [];
        $options = [];
        for ($i = 0, $count = count($arguments); $i < $count; $i++) {
            $argument = $arguments[$i];
            if ($argument === '--') {
                $positional = [...$positional, ...array_slice($arguments, $i + 1)];
                break;
            }
            if (!str_starts_with($argument, '--')) {
                $positional[] = $argument;
                continue;
            }
            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
            if (in_array($command, self::FLAG_OPTIONS[$name] ?? [], true) && $value === null) {
                $options[$name] = true;
                continue;
            }
            if (!in_array($command, self::VALUE_OPTIONS[$name] ?? [], true)) {
                throw new UsageError(sprintf('Polecenie "%s" nie ma opcji "%s".', $command, $argument));
            }
            if ($value === null) {
                // Wartość w następnym argumencie: `--attr type=float`.
                $value = $arguments[++$i] ?? throw new UsageError(sprintf('Opcja "--%s" wymaga wartości.', $name));
            }
            if ($name === 'attr') {
                $options['attr'][] = $value;
            } else {
                $options[$name] = $value;
            }
        }

        return [$positional, $options];
    }

    /**
     * @param list<string>         $positional
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function find(string $command, array $positional, array $options, string $cwd): array
    {
        $selector = array_shift($positional) ?? throw new UsageError(sprintf('Polecenie "%s" wymaga selektora.', $command));
        $format = $options['format'] ?? 'text';
        if (!in_array($format, self::FORMATS, true)) {
            throw new UsageError(sprintf('Nieznany format "%s"; dozwolone: %s.', $format, implode(', ', self::FORMATS)));
        }
        $hits = self::workspace($cwd, $positional)->find($selector)->get();
        if ($command === 'count') {
            return [CliResult::OK, count($hits) . "\n"];
        }
        $exit = $hits === [] ? CliResult::NEGATIVE : CliResult::OK;
        if ($format === 'json') {
            $rows = array_map(static fn (Hit $hit): array => $hit->toArray(), $hits);

            return [$exit, json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"];
        }
        $out = '';
        foreach ($hits as $hit) {
            if ($format === 'ast') {
                $out .= self::location($hit) . "\n" . self::dump($hit->node, 1);
            } elseif (self::isPathNode($hit->node)) {
                $out .= $hit->file . "\n";
            } else {
                // Pierwsza linia tekstu węzła, bez znaku CR pliku z końcami linii CRLF.
                $out .= sprintf("%s:%d: %s\n", $hit->file, $hit->line, rtrim(explode("\n", $hit->text(), 2)[0], "\r"));
            }
        }

        return [$exit, $out];
    }

    /**
     * @param list<string>         $positional
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function apply(array $positional, array $options, string $cwd): array
    {
        $selector = array_shift($positional) ?? throw new UsageError('Polecenie "apply" wymaga selektora.');
        $directives = [];
        foreach ($options['attr'] ?? [] as $pair) {
            // Klucz kończy się na pierwszym znaku `=`; reszta jest wartością.
            $at = strpos($pair, '=');
            if ($at === false || $at === 0) {
                throw new UsageError(sprintf('Opcja "--attr" wymaga postaci klucz=wartość; podano "%s".', $pair));
            }
            $directives[] = ['attr' => [substr($pair, 0, $at) => substr($pair, $at + 1)]];
        }
        if ($directives === []) {
            throw new UsageError('Polecenie "apply" wymaga dyrektywy, np. --attr type=float.');
        }
        self::checkRoot($options);
        $workspace = self::workspace($cwd, $positional);
        $selection = $workspace->find($selector);
        if ($selection->get() === []) {
            return [CliResult::NEGATIVE, ''];
        }
        $selection->apply($directives);

        return [CliResult::OK, self::finish($workspace, $options, $cwd)];
    }

    /**
     * @param list<string>         $positional
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function rules(array $positional, array $options, string $cwd): array
    {
        $path = array_shift($positional) ?? throw new UsageError('Polecenie "run" wymaga pliku reguł.');
        if ($positional !== []) {
            throw new UsageError(sprintf('Polecenie "run" przyjmuje jeden plik reguł; nadmiarowy argument "%s".', $positional[0]));
        }
        self::checkRoot($options);
        $file = self::absolute($cwd, $path);
        if (!is_file($file)) {
            throw new UsageError(sprintf('Plik reguł "%s" nie istnieje.', $path));
        }
        $rules = RuleSet::fromFile($file);
        $workspace = Octant::open($cwd);
        $report = $workspace->applyRules($rules);
        $out = implode('', array_map(static fn (ReportEntry $entry): string => $entry . "\n", $report->entries));

        return [$report->hasErrors() ? CliResult::NEGATIVE : CliResult::OK, $out . self::finish($workspace, $options, $cwd)];
    }

    /**
     * @param list<string>         $positional
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function schema(array $positional, array $options): array
    {
        $id = array_shift($positional) ?? throw new UsageError('Polecenie "schema" wymaga identyfikatora języka.');
        $language = null;
        foreach (LanguageRegistry::create() as $candidate) {
            if ($candidate->id() === $id || in_array($id, $candidate->aliases(), true)) {
                $language = $candidate;
            }
        }
        if (!$language instanceof Language) {
            throw new UsageError(sprintf('Brak wtyczki języka "%s".', $id));
        }
        $version = $options['lang-version'] ?? null;
        if ($version !== null && preg_match('/\A[0-9]+(\.[0-9]+)*\z/', $version) !== 1) {
            throw new UsageError(sprintf('Niepoprawna wersja języka "%s".', $version));
        }
        $schema = $language->schema();
        $available = static fn (?string $since): bool => $version === null || $since === null || Version::compare($since, $version) <= 0;

        $kinds = [];
        foreach ([...CommonSchema::KINDS, ...$schema->kinds()] as $kind) {
            if ($available($schema->kindSince($kind))) {
                $kinds[] = $kind;
            }
        }
        $flags = [];
        foreach ([...CommonSchema::flags(), ...$schema->flags()] as $flag) {
            if ($schema->knowsFlag($flag) && $available($schema->flagSince($flag, '*'))) {
                $flags[] = $flag;
            }
        }
        $out = sprintf("język: %s\nwersja: %s\n", $language->id(), $version ?? sprintf('%s..%s', $language->versions()->min, $language->versions()->max));
        $out .= "rodzaje:\n";
        foreach ($kinds as $kind) {
            $attrs = in_array($kind, CommonSchema::KINDS, true) ? array_values(array_diff(CommonSchema::attrsOfKind($kind), CommonSchema::COMMON_ATTRS)) : [];
            $out .= sprintf("  %s%s\n", $kind, $attrs === [] ? '' : ' [' . implode(', ', $attrs) . ']');
        }
        $out .= sprintf("flagi:\n  %s\n", implode("\n  ", $flags));
        $out .= sprintf("role:\n  %s\n", implode("\n  ", array_values(array_unique([...CommonSchema::roles(), ...$schema->roles()]))));
        $out .= sprintf("atrybuty każdego węzła:\n  %s\n", implode("\n  ", CommonSchema::COMMON_ATTRS));
        $out .= sprintf("rodzaje natywne: %s|<Node::getType()>\n", $schema->prefix());

        return [CliResult::OK, $out];
    }

    /**
     * @param list<string> $positional
     *
     * @return array{int, string}
     */
    private function explain(array $positional, string $cwd): array
    {
        $selector = array_shift($positional) ?? throw new UsageError('Polecenie "explain" wymaga selektora.');
        // Sama kompilacja: polecenie nie czyta plików obszaru roboczego.
        $tree = Octant::open($cwd)->compiler()->compile($selector)->tree();
        $out = sprintf("selektor: %s\nplan:\n", Printer::selectorList($tree));
        foreach ($tree->selectors as $index => $complex) {
            $out .= sprintf("  %d. %s\n", $index + 1, Printer::selectorList(new SelectorList([$complex])));
            foreach ($complex->steps as $number => $step) {
                $out .= sprintf(
                    "     krok %d: %s %s%s\n",
                    $number + 1,
                    match ($step->combinator) {
                        '/' => 'bezpośrednio w (bez przekraczania deklaracji):',
                        '>' => 'dziecko w drzewie składniowym:',
                        '+' => 'następne rodzeństwo:',
                        '~' => 'późniejsze rodzeństwo:',
                        default => 'potomek na dowolnej głębokości:',
                    },
                    $number === 0 ? 'kontekst zapytania' : 'krok ' . $number,
                    sprintf('; rodzaj %s', $step->kind),
                );
            }
        }
        $out .= "  dopasowanie: przejście referencyjne po drzewie obszaru roboczego; polecenie nie czyta plików ani indeksu\n";

        return [CliResult::OK, $out];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function checkRoot(array $options): void
    {
        if (isset($options['root']) && !isset($options['write'])) {
            throw new UsageError('Opcja "--root" wymaga opcji "--write".');
        }
    }

    /**
     * Diff i zapis po `apply` i `run`. Diff zatwierdza zbiór zmian, więc błąd modyfikacji pojawia się
     * przed zapisem pierwszego pliku.
     *
     * @param array<string, mixed> $options
     */
    private static function finish(Workspace $workspace, array $options, string $cwd): string
    {
        $write = isset($options['write']);
        $diff = $workspace->diff();
        $out = isset($options['diff']) || !$write ? $diff : '';
        if ($write) {
            $root = isset($options['root']) ? self::absolute($cwd, (string) $options['root']) : null;
            foreach ($workspace->write($root) as $path) {
                $out .= $path . "\n";
            }
        }

        return $out;
    }

    /**
     * Obszar roboczy z korzeniem w katalogu bieżącym, zawężony do podanych ścieżek.
     *
     * @param list<string> $paths
     */
    private static function workspace(string $cwd, array $paths): Workspace
    {
        $workspace = Octant::open($cwd);
        $globs = [];
        foreach ($paths as $path) {
            $relative = self::relative($path);
            $target = $relative === '' ? $cwd : $cwd . '/' . $relative;
            if ($relative === null || !file_exists($target)) {
                throw new UsageError(sprintf('Ścieżka "%s" nie istnieje w katalogu bieżącym.', $path));
            }
            if ($relative === '') {
                return Octant::open($cwd);
            }
            $globs[] = is_dir($target) ? $relative . '/**' : $relative;
        }
        if ($globs !== []) {
            $workspace->include(...$globs);
        }

        return $workspace;
    }

    /**
     * Ścieżka względem katalogu bieżącego bez `./` i końcowego `/`; null dla ścieżki poza katalogiem bieżącym.
     */
    private static function relative(string $path): ?string
    {
        if (str_starts_with($path, '/')) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    private static function absolute(string $cwd, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $cwd . '/' . $path;
    }

    private static function isPathNode(TreeNode $node): bool
    {
        return $node->kind === 'file' || $node->kind === 'dir';
    }

    private static function location(Hit $hit): string
    {
        return self::isPathNode($hit->node) ? $hit->file : sprintf('%s:%d:', $hit->file, $hit->line);
    }

    /**
     * Zrzut węzła i jego potomków: rodzaj, nazwa, flagi, rola i zakres linii.
     */
    private static function dump(TreeNode $node, int $depth): string
    {
        $range = $node->range();
        $out = sprintf(
            "%s%s%s%s%s [%d-%d]\n",
            str_repeat('  ', $depth),
            $node->kind,
            $node->name === null ? '' : '#' . $node->name,
            implode('', array_map(static fn (string $flag): string => '.' . $flag, $node->flags())),
            $node->role === null ? '' : ' @' . $node->role,
            $range->startLine,
            $range->endLine,
        );
        if (self::isPathNode($node)) {
            return $out;
        }
        foreach ($node->children() as $child) {
            if ($child instanceof TreeNode) {
                $out .= self::dump($child, $depth + 1);
            }
        }

        return $out;
    }
}
