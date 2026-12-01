<?php

declare(strict_types=1);

namespace Octant\Schema;

/**
 * Suma słownika wspólnego i schematów załadowanych wtyczek; względem niej walidator sprawdza selektor.
 */
final class SchemaSet
{
    public const KIND_OK = 'ok';
    public const KIND_UNKNOWN = 'unknown';
    public const KIND_PLUGIN_NOT_LOADED = 'not-loaded';

    /** @var array<string, LanguageSchema> */
    private array $plugins = [];

    public function __construct(LanguageSchema ...$plugins)
    {
        foreach ($plugins as $plugin) {
            $this->plugins[$plugin->prefix()] = $plugin;
        }
    }

    /**
     * Klucz pamięci podręcznej skompilowanych selektorów zależy od zestawu wtyczek.
     *
     * @return list<string>
     */
    public function prefixes(): array
    {
        return array_keys($this->plugins);
    }

    /**
     * @return self::KIND_*
     */
    public function kindStatus(string $kind): string
    {
        if ($kind === '*') {
            return self::KIND_OK;
        }
        if (!str_contains($kind, '|')) {
            return in_array($kind, $this->kinds(), true) ? self::KIND_OK : self::KIND_UNKNOWN;
        }
        [$prefix, $local] = explode('|', $kind, 2);
        if (!isset($this->plugins[$prefix])) {
            return self::KIND_PLUGIN_NOT_LOADED;
        }

        return $this->plugins[$prefix]->hasNativeKind($local) ? self::KIND_OK : self::KIND_UNKNOWN;
    }

    /**
     * Rodzaje zapisywane bez przedrostka: słownik wspólny i rodzaje swoiste załadowanych wtyczek.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        $kinds = CommonSchema::KINDS;
        foreach ($this->plugins as $plugin) {
            $kinds = array_merge($kinds, $plugin->kinds());
        }

        return array_values(array_unique($kinds));
    }

    /**
     * @return list<string>
     */
    public function flags(): array
    {
        $flags = CommonSchema::flags();
        foreach ($this->plugins as $plugin) {
            $flags = array_merge($flags, $plugin->flags());
        }

        return array_values(array_unique($flags));
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        $roles = CommonSchema::roles();
        foreach ($this->plugins as $plugin) {
            $roles = array_merge($roles, $plugin->roles());
        }

        return array_values(array_unique($roles));
    }

    /**
     * Atrybuty rodzaju albo null, gdy rodzaju nie da się sprawdzić (`*`, rodzaj wtyczki).
     *
     * @return ?list<string>
     */
    public function attrsOfKind(string $kind): ?array
    {
        if ($kind === '*' || str_contains($kind, '|') || !in_array($kind, CommonSchema::KINDS, true)) {
            return null;
        }

        return CommonSchema::attrsOfKind($kind);
    }
}
