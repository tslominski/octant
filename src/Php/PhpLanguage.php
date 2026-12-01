<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Edit\Editor;
use Octant\Language\Language;
use Octant\Language\ParseResult;
use Octant\Language\ProjectContext;
use Octant\Language\Version;
use Octant\Language\VersionSpan;
use Octant\Schema\LanguageSchema;
use Octant\Semantic\SymbolSource;
use Octant\Workspace\FileInfo;
use Octant\Workspace\FileNode;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;

/**
 * Wtyczka PHP na nikic/php-parser 5 (dokument 03, rozdziały 6.2, 6.3 i 10.3).
 */
final class PhpLanguage implements Language, SymbolSource
{
    private const EXTENSIONS = ['php', 'phtml', 'php5', 'php7', 'php8', 'inc'];
    private const OLDEST = '7.0';
    /** Numer postaci drzewa budowanego przez wtyczkę; zmiana odwzorowania węzłów wymaga zwiększenia. */
    private const TREE_VERSION = 1;
    private static ?string $fingerprint = null;
    /** Wydania PHP, spośród których wybiera się wersję maksymalną zakresu z manifestu. */
    private const RELEASES = [
        '7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6', '8.7', '8.8', '8.9',
    ];

    private PhpSchema $schema;
    private ?PhpEditor $editor = null;

    public function __construct()
    {
        $this->schema = new PhpSchema();
    }

    public function editor(): Editor
    {
        return $this->editor ??= new PhpEditor($this, $this->schema);
    }

    public function id(): string
    {
        return 'php';
    }

    public function aliases(): array
    {
        return ['phtml'];
    }

    public function detect(FileInfo $file): bool
    {
        return in_array(strtolower($file->extension()), self::EXTENSIONS, true);
    }

    public function versions(): VersionSpan
    {
        $newest = PhpVersion::getNewestSupported()->id;

        return new VersionSpan(self::OLDEST, sprintf('%d.%d', intdiv($newest, 10000), intdiv($newest % 10000, 100)));
    }

    public function resolveVersion(FileInfo $file, ProjectContext $context): ?VersionSpan
    {
        $from = $file->path();
        while (true) {
            $found = $context->nearest($from, 'composer.json');
            if ($found === null) {
                return null;
            }
            [$manifestPath, $json] = $found;
            $manifest = json_decode($json, true);
            if (is_array($manifest)) {
                $platform = $manifest['config']['platform']['php'] ?? null;
                if (is_string($platform) && preg_match('/\A[0-9]+(\.[0-9]+)*\z/', $platform) === 1) {
                    return VersionSpan::exact($platform);
                }
                $constraint = $manifest['require']['php'] ?? null;
                if (is_string($constraint)) {
                    $span = $this->spanOf($constraint);
                    if ($span !== null) {
                        return $span;
                    }
                }
            }
            $dir = dirname($manifestPath);
            if ($dir === '.' || $dir === '') {
                return null;
            }
            // Manifest bez wersji PHP: szukanie trwa od katalogu nadrzędnego.
            $from = $dir;
        }
    }

    public function fingerprint(): string
    {
        return self::$fingerprint ??= sprintf(
            'php-plugin=%d;php-parser=%s;builder=%s;symbols=%s',
            self::TREE_VERSION,
            (string) (\Composer\InstalledVersions::isInstalled('nikic/php-parser') ? \Composer\InstalledVersions::getVersion('nikic/php-parser') : 'unknown'),
            // Skrót kodu budującego drzewo: zmiana odwzorowania węzłów unieważnia wpisy także bez zmiany numeru.
            substr((string) sha1_file(__DIR__ . '/PhpTreeBuilder.php'), 0, 12),
            substr((string) sha1_file(__DIR__ . '/PhpSymbols.php'), 0, 12),
        );
    }

    public function schema(): LanguageSchema
    {
        return $this->schema;
    }

    public function parse(FileNode $file, VersionSpan $version): ParseResult
    {
        $errors = [];
        $attempts = array_unique([$version->min, $version->max]);
        foreach ($attempts as $index => $attempt) {
            try {
                return new ParseResult($this->tree($file, $attempt), [], $index > 0);
            } catch (Error $error) {
                $errors[] = sprintf('PHP %s: %s', $attempt, $error->getMessage());
            }
        }

        return new ParseResult([], $errors);
    }

    /**
     * Węzły pliku sparsowanego dokładnie podaną wersją języka.
     *
     * @return array<string, list<\Octant\Tree\TreeNode>> dzieci węzła pliku według roli
     *
     * @throws Error gdy treść nie parsuje się w tej wersji
     */
    public function tree(FileNode $file, string $version): array
    {
        $source = $file->content();
        $statements = (new ParserFactory())->createForVersion($this->parserVersion($version))->parse($source);
        $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]));

        return (new PhpTreeBuilder($file, $source))->build($traverser->traverse($statements ?? []));
    }

    /**
     * Drzewo natywne i tokeny treści sparsowanej dokładnie podaną wersją języka; tokenów wymaga
     * wydruk zachowujący formatowanie.
     *
     * @return array{list<\PhpParser\Node>, list<\PhpParser\Token>}
     *
     * @throws Error gdy treść nie parsuje się w tej wersji
     */
    public function native(string $source, string $version): array
    {
        $parser = (new ParserFactory())->createForVersion($this->parserVersion($version));
        $statements = $parser->parse($source) ?? [];

        return [$statements, $parser->getTokens()];
    }

    public function symbols(string $path, string $source, string $version): ?array
    {
        try {
            $statements = (new ParserFactory())->createForVersion($this->parserVersion($version))->parse($source) ?? [];
            $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]));

            // NameResolver zgłasza błąd dla dwóch importów o tej samej nazwie.
            return PhpSymbols::of($path, $source, $traverser->traverse($statements));
        } catch (Error) {
            return null;
        }
    }

    public function renamedKey(array $symbol, string $name): string
    {
        $key = (string) $symbol['key'];
        if ($symbol['member'] !== null) {
            return substr($key, 0, (int) strrpos($key, '::') + 2) . PhpSymbols::lookup($symbol['member'], $symbol['kind'], $name);
        }
        $position = strrpos($key, '\\');
        $prefix = $position === false ? substr($key, 0, (int) strpos($key, ':') + 1) : substr($key, 0, $position + 1);

        return $prefix . PhpSymbols::lookup(null, $symbol['kind'], $name);
    }

    public function lookupName(?string $member, string $kind, string $name): string
    {
        return PhpSymbols::lookup($member, $kind, $name);
    }

    public function parserVersion(string $version): PhpVersion
    {
        $supported = $this->versions();
        if (Version::compare($version, $supported->min) < 0) {
            $version = $supported->min;
        } elseif (Version::compare($version, $supported->max) > 0) {
            $version = $supported->max;
        }
        $parts = explode('.', $version);

        return PhpVersion::fromComponents((int) $parts[0], (int) ($parts[1] ?? 0));
    }

    /**
     * Zakres z manifestu Composera: wersja minimalna to najniższa dolna granica alternatyw,
     * maksymalna to najnowsze obsługiwane wydanie dopuszczone przez zakres (dokument 03, rozdział 6.3).
     */
    private function spanOf(string $constraint): ?VersionSpan
    {
        $newest = $this->versions()->max;
        $min = null;
        $max = null;
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $alternative) {
            $lower = null;
            /** @var list<array{string, bool}> $uppers granica górna i to, czy jest włączna */
            $uppers = [];
            foreach (preg_split('/\s*,\s*|\s+/', trim($alternative), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (preg_match('/\A(\^|~|>=|<=|>|<|==?|)v?([0-9]+(?:\.[0-9]+)*)((?:\.[*xX])?)(?:[-@].*)?\z/', $part, $m) !== 1) {
                    continue;
                }
                [, $operator, $number, $wildcard] = $m;
                $components = array_map(intval(...), explode('.', $number));
                if ($wildcard !== '') {
                    $operator = '~';
                    $components[] = 0;
                }
                switch ($operator) {
                    case '^':
                        $lower = $number;
                        $uppers[] = [($components[0] + 1) . '.0', false];
                        break;
                    case '~':
                        $lower = $number;
                        $prefix = array_slice($components, 0, max(1, count($components) - 1));
                        $prefix[count($prefix) - 1]++;
                        $uppers[] = [implode('.', count($prefix) === 1 ? [...$prefix, 0] : $prefix), false];
                        break;
                    case '>=':
                    case '>':
                        $lower = $number;
                        break;
                    case '<':
                        $uppers[] = [$number, false];
                        break;
                    case '<=':
                        $uppers[] = [$number, true];
                        break;
                    default:
                        $lower = $number;
                        $uppers[] = [$number, true];
                }
            }
            if ($lower === null) {
                continue;
            }
            if ($min === null || Version::compare($lower, $min) < 0) {
                $min = $lower;
            }
            foreach (self::RELEASES as $release) {
                if (Version::compare($release, $newest) > 0 || Version::compare($release, self::minor($lower)) < 0) {
                    continue;
                }
                foreach ($uppers as [$upper, $inclusive]) {
                    $comparison = Version::compare($release, $inclusive ? self::minor($upper) : $upper);
                    if ($inclusive ? $comparison > 0 : $comparison >= 0) {
                        continue 2;
                    }
                }
                if ($max === null || Version::compare($release, $max) > 0) {
                    $max = $release;
                }
            }
        }
        if ($min === null) {
            return null;
        }

        return new VersionSpan($min, $max !== null && Version::compare($max, $min) > 0 ? $max : $min);
    }

    private static function minor(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }
}
