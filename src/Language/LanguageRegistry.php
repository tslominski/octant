<?php

declare(strict_types=1);

namespace Octant\Language;

/**
 * Wtyczki dostępne domyślnie w każdym nowym obszarze roboczym. Pakiet wtyczki rejestruje się
 * sam przy ładowaniu, dzięki czemu rdzeń nie odwołuje się do klas żadnego języka.
 */
final class LanguageRegistry
{
    /** @var array<string, \Closure(): Language> */
    private static array $factories = [];

    /**
     * @param \Closure(): Language $factory
     */
    public static function register(string $id, \Closure $factory): void
    {
        self::$factories[$id] = $factory;
    }

    /**
     * @return array<string, Language>
     */
    public static function create(): array
    {
        $languages = [];
        foreach (self::$factories as $id => $factory) {
            $languages[$id] = $factory();
        }

        return $languages;
    }
}
