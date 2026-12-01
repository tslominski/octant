<?php

declare(strict_types=1);

// Ładowany przez autoloader Composera (sekcja "files"): wtyczka PHP jest dostępna w każdym
// obszarze roboczym bez odwołania z rdzenia do klas wtyczki.
\Octant\Language\LanguageRegistry::register('php', static fn (): \Octant\Language\Language => new \Octant\Php\PhpLanguage());
