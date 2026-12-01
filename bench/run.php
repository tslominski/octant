<?php

declare(strict_types=1);

/**
 * Pomiar czasu zapytań w czterech trybach (dokument 03, rozdział 11, etap 7):
 * bez odsiewu i indeksu, z odsiewem, z odsiewem i zimnym indeksem, z odsiewem i ciepłym indeksem.
 *
 * Uruchomienie: php bench/run.php [korzeń korpusu] [liczba przebiegów]
 * Domyślnie korpusem jest katalog vendor/ projektu, a liczba przebiegów wynosi 3.
 */

require __DIR__ . '/../vendor/autoload.php';

use Octant\Octant;
use Octant\Workspace;

ini_set('memory_limit', '-1');

$root = realpath($argv[1] ?? __DIR__ . '/../vendor');
$runs = max(1, (int) ($argv[2] ?? 3));
if ($root === false) {
    fwrite(STDERR, "Katalog korpusu nie istnieje.\n");
    exit(2);
}

/** @var list<array{string, string}> $selectors opis klasy selektora i selektor */
$selectors = [
    ['deklaracja po nazwie', 'class#Parser'],
    ['glob nazwy', 'class#*Exception'],
    ['wywołanie po nazwie', 'sprintf()'],
    ['bez literału', 'call.new'],
    ['z :has', 'class:has(/method#__toString)'],
    ['pliki po atrybucie', 'file[lines>1000]'],
    ['w pełni indeksowalny', 'class.final#*Factory/method.static'],
    ['lista selektorów', 'class#*Test, interface#*Interface'],
    ['ścieżka i deklaracja', '"**/Node/**"//class.abstract'],
    ['deklaracja i parametr', 'method#__construct/param.promoted'],
];

$temporary = sys_get_temp_dir() . '/octant-bench-' . bin2hex(random_bytes(6));
mkdir($temporary, 0o777, true);
$warm = $temporary . '/warm';

$removeDir = static function (string $dir) use (&$removeDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        is_dir($path) ? $removeDir($path) : unlink($path);
    }
    rmdir($dir);
};

/** @var array<string, \Closure(int): Workspace> $modes */
$modes = [
    'bez odsiewu' => static fn (int $run): Workspace => Octant::open($root)->prefilter(false),
    'odsiew' => static fn (int $run): Workspace => Octant::open($root),
    'odsiew + indeks zimny' => static function (int $run) use ($root, $temporary, $removeDir): Workspace {
        $dir = $temporary . '/cold';
        $removeDir($dir);

        return Octant::open($root)->cache($dir);
    },
    'odsiew + indeks ciepły' => static fn (int $run): Workspace => Octant::open($root)->cache($warm),
];

$files = 0;
$bytes = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
        $files++;
        $bytes += $file->getSize();
    }
}

$start = hrtime(true);
$indexed = Octant::open($root)->cache($warm)->buildIndex();
$buildMs = (hrtime(true) - $start) / 1e6;
gc_collect_cycles();

$median = static function (array $values): float {
    sort($values);

    return $values[intdiv(count($values), 2)];
};

$rows = [];
$mismatches = [];
foreach ($selectors as [$label, $selector]) {
    $reference = null;
    foreach ($modes as $mode => $open) {
        $times = [];
        $parsed = 0;
        $count = 0;
        $signature = '';
        for ($run = 0; $run < $runs; $run++) {
            $workspace = $open($run);
            $t = hrtime(true);
            $hits = $workspace->find($selector)->get();
            $times[] = (hrtime(true) - $t) / 1e6;
            $parsed = $workspace->stats()->parsed;
            $count = count($hits);
            $lines = [];
            foreach ($hits as $hit) {
                $lines[] = $hit->file . ':' . $hit->range->startByte . '-' . $hit->range->endByte . ':' . $hit->node->kind() . ':' . $hit->node->name();
            }
            $signature = sha1(implode("\n", $lines));
            unset($hits, $workspace);
            gc_collect_cycles();
        }
        $reference ??= $signature;
        if ($signature !== $reference) {
            $mismatches[] = sprintf('%s [%s]', $selector, $mode);
        }
        $rows[] = [$label, $selector, $mode, $count, $parsed, $median($times)];
    }
}
$removeDir($temporary);

$parser = \Composer\InstalledVersions::getPrettyVersion('nikic/php-parser');
$out = "# Pomiar etapu 7\n\n";
$out .= sprintf("- Data: %s\n", date('Y-m-d H:i:s P'));
$out .= sprintf("- PHP: %s; nikic/php-parser: %s; Octant: %s\n", PHP_VERSION, (string) $parser, Octant::VERSION);
$out .= sprintf("- Maszyna: %s\n", php_uname());
$out .= sprintf("- Polecenie: `php bench/run.php %s %d`\n", $argv[1] ?? 'vendor', $runs);
$out .= sprintf("- Korpus: `%s`, %d plików `*.php`, %d bajtów (RecursiveDirectoryIterator, suma `getSize()`)\n", $root, $files, $bytes);
$out .= sprintf("- Budowa ciepłego indeksu (`buildIndex()`, jeden przebieg): %d plików sparsowanych, %.0f ms\n", $indexed, $buildMs);
$out .= sprintf("- Czas: mediana z %d przebiegów `find(selektor)->get()` w nowym obszarze roboczym, `hrtime`; jedna maszyna, jeden pomiar\n", $runs);
$out .= sprintf("- Wyniki między trybami: %s (skrót SHA-1 listy plik:zakres:rodzaj:nazwa)\n\n", $mismatches === [] ? 'identyczne dla wszystkich selektorów' : 'RÓŻNE: ' . implode('; ', $mismatches));
$out .= "| Klasa selektora | Selektor | Tryb | Dopasowania | Sparsowane pliki | Czas [ms] |\n|---|---|---|---|---|---|\n";
foreach ($rows as [$label, $selector, $mode, $count, $parsed, $time]) {
    $out .= sprintf("| %s | `%s` | %s | %d | %d | %.1f |\n", $label, str_replace('|', '\\|', $selector), $mode, $count, $parsed, $time);
}
echo $out;
file_put_contents(__DIR__ . '/RESULTS.md', $out);
exit($mismatches === [] ? 0 : 1);
