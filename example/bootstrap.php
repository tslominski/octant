<?php

declare(strict_types=1);

// Wspólny początek przykładów: autoloader, obszar roboczy projektu przykładowego, nagłówki sekcji.

use Octant\Octant;
use Octant\Workspace;

require __DIR__ . '/../vendor/autoload.php';

const SAMPLE_DIR = __DIR__ . '/sample';
const OUT_DIR = __DIR__ . '/out';

/** Obszar roboczy nad example/sample. Odczyt z dysku; żaden przykład nie wywołuje na nim write() bez root. */
function sample(): Workspace
{
    return Octant::open(SAMPLE_DIR);
}

function section(string $title): void
{
    echo "\n== ", $title, " ==\n";
}

/** @param iterable<string> $lines */
function lines(iterable $lines): void
{
    $empty = true;
    foreach ($lines as $line) {
        echo '  ', $line, "\n";
        $empty = false;
    }
    if ($empty) {
        echo "  (brak)\n";
    }
}
