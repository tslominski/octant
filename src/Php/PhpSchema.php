<?php

declare(strict_types=1);

namespace Octant\Php;

use Octant\Language\Version;
use Octant\Schema\CommonSchema;
use Octant\Schema\LanguageSchema;
use PhpParser\NodeAbstract;

/**
 * Nazwy schematu wtyczki PHP (dokument 03, rozdział 10.3): rodzaje swoiste bez przedrostka (`declare`)
 * i rodzaje natywne nikic/php-parser (`php|` + wynik getType()).
 */
final class PhpSchema implements LanguageSchema
{
    public const KINDS = [
        'declare', 'trait-use', 'global', 'static-var', 'echo', 'include', 'heredoc', 'exit', 'isset', 'empty',
        'inline-html', 'unset', 'use-group', 'property-group', 'const-group',
    ];

    /** Rodzaje swoiste podrzędne `statement` (dokument 03, rozdział 10.3); `const-group` tylko poza klasą. */
    public const STATEMENT_KINDS = ['declare', 'global', 'static-var', 'echo', 'inline-html', 'unset', 'use-group'];

    /** Rodzaje swoiste podrzędne `expression`. */
    public const EXPRESSION_KINDS = ['include', 'exit', 'isset', 'empty'];

    /** Flagi słownika wspólnego, których PHP nie ma przy żadnym rodzaju. */
    private const UNUSED_FLAGS = ['sealed', 'partial', 'async'];

    /** Rodzaj → wersja PHP, od której istnieje. */
    private const KIND_SINCE = ['enum' => '8.1', 'enum-case' => '8.1', 'match' => '8.0', 'annotation' => '8.0'];

    /**
     * Flaga → rodzaj → wersja PHP, od której flaga istnieje przy tym rodzaju;
     * null oznacza, że flaga przy tym rodzaju nie zależy od wersji.
     */
    private const FLAG_SINCE = [
        'readonly' => ['class' => '8.2', 'property' => '8.1', 'param' => '8.1'],
        'final' => ['class' => null, 'method' => null, 'const' => '8.1'],
        'promoted' => ['param' => '8.0'],
        'nullsafe' => ['call' => '8.0', 'member' => '8.0'],
        'callable-ref' => ['call' => '8.1'],
        'named' => ['arg' => '8.0'],
        'arrow' => ['closure' => '7.4'],
    ];

    /** Nazwa typu wbudowanego → wersja PHP, od której istnieje (dokument 03, rozdział 6.2, `types()`). */
    private const TYPE_SINCE = ['void' => '7.1', 'iterable' => '7.1', 'object' => '7.2', 'mixed' => '8.0', 'never' => '8.1', 'true' => '8.2'];

    /** @var ?array<string, true> */
    private static ?array $nativeKinds = null;

    public function prefix(): string
    {
        return 'php';
    }

    public function kinds(): array
    {
        return self::KINDS;
    }

    public function hasNativeKind(string $native): bool
    {
        return isset(self::nativeKinds()[$native]);
    }

    public function flags(): array
    {
        return [];
    }

    public function roles(): array
    {
        return [];
    }

    public function namespaceSeparator(): string
    {
        return '\\';
    }

    public function knowsFlag(string $flag): bool
    {
        return !in_array($flag, self::UNUSED_FLAGS, true);
    }

    public function kindSince(string $kind): ?string
    {
        return self::KIND_SINCE[$kind] ?? null;
    }

    public function flagSince(string $flag, string $kind): ?string
    {
        if (!isset(self::FLAG_SINCE[$flag])) {
            return null;
        }
        $oldest = null;
        foreach (self::FLAG_SINCE[$flag] as $flagKind => $since) {
            if ($kind !== '*' && !isset(CommonSchema::kindSet($flagKind)[$kind])) {
                continue;
            }
            if ($since === null) {
                return null;
            }
            if ($oldest === null || Version::compare($since, $oldest) < 0) {
                $oldest = $since;
            }
        }

        return $oldest;
    }

    /**
     * Wersja PHP, od której istnieje nazwa typu wbudowanego albo forma typu (unia, przecięcie, DNF,
     * typ dopuszczający null, samodzielne `null` i `false`); null, gdy typ nie zależy od wersji.
     *
     * @param string $position `param`, `property`, `const` albo `returns`
     */
    public function typeSince(string $type, string $position): ?string
    {
        $type = trim($type);
        $requirements = [];
        if (str_contains($type, '(')) {
            $requirements[] = '8.2';
        } elseif (str_contains($type, '&')) {
            $requirements[] = '8.1';
        }
        if (str_contains($type, '|')) {
            $requirements[] = '8.0';
        }
        if (str_starts_with($type, '?')) {
            $requirements[] = '7.1';
        }
        $parts = preg_split('/[|&()?\s]+/', strtolower($type), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            if (isset(self::TYPE_SINCE[$part])) {
                $requirements[] = self::TYPE_SINCE[$part];
            } elseif ($part === 'static' && $position === 'returns') {
                $requirements[] = '8.0';
            } elseif (($part === 'null' || $part === 'false') && count($parts) === 1) {
                $requirements[] = '8.2';
            }
        }
        $newest = null;
        foreach ($requirements as $requirement) {
            if ($newest === null || Version::compare($requirement, $newest) > 0) {
                $newest = $requirement;
            }
        }

        return $newest;
    }

    /**
     * Nazwy getType() wszystkich nieabstrakcyjnych klas węzłów zainstalowanej wersji php-parsera.
     * Lista zależy od wersji parsera, dlatego powstaje przez odczyt katalogu, a nie ze stałej.
     *
     * @return array<string, true>
     */
    private static function nativeKinds(): array
    {
        if (self::$nativeKinds !== null) {
            return self::$nativeKinds;
        }
        $kinds = [];
        $base = dirname((string) (new \ReflectionClass(NodeAbstract::class))->getFileName()) . '/Node';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $class = 'PhpParser\\Node\\' . str_replace('/', '\\', substr($path, strlen($base) + 1, -4));
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }
            $kinds[$reflection->newInstanceWithoutConstructor()->getType()] = true;
        }

        return self::$nativeKinds = $kinds;
    }
}
