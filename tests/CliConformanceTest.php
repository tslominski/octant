<?php

declare(strict_types=1);

namespace Octant\Tests;

use Octant\Cli\Application;
use Octant\Cli\CliResult;
use Octant\Tests\Support\CaseFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zestaw `cli` z tests/conformance/cli (etap 6 z dokumentu 03, rozdział 11; `find` z etapu 4).
 * Przypadki wykonuje klasa polecenia; osobny test uruchamia `bin/octant` jako proces.
 */
final class CliConformanceTest extends TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        return CaseFiles::cases('cli', 'cli');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $dir) {
            CaseFiles::removeDir($dir);
        }
        $this->temporary = [];
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testCli(array $case): void
    {
        $config = $case['workspace'];
        $input = CaseFiles::input($config);
        $dir = $this->temporary[] = CaseFiles::directory($input);

        $result = (new Application())->run(array_map(strval(...), $case['args']), $dir);

        $this->assertResult($case, $result, $dir, $input);
    }

    public function testBinaryRunsAsProcess(): void
    {
        $dir = $this->temporary[] = CaseFiles::directory(['src/a.php' => "<?php\nfunction sum(int \$a) {}\n"]);
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $run = static function (array $arguments) use ($dir, $descriptors): CliResult {
            $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/octant', ...$arguments], $descriptors, $pipes, $dir);
            self::assertIsResource($process);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return new CliResult(proc_close($process), $stdout, $stderr);
        };

        $found = $run(['find', 'function', 'src/']);
        self::assertSame([0, "src/a.php:2: function sum(int \$a) {}\n", ''], [$found->exit, $found->stdout, $found->stderr]);

        $written = $run(['apply', 'function#sum/param', '--attr', 'type=float', '--write']);
        self::assertSame([0, "src/a.php\n"], [$written->exit, $written->stdout]);
        self::assertSame("<?php\nfunction sum(float \$a) {}\n", file_get_contents($dir . '/src/a.php'));

        $failed = $run(['find', 'metod']);
        self::assertSame([2, ''], [$failed->exit, $failed->stdout]);
        self::assertStringContainsString('unknown-kind', $failed->stderr);
    }

    /**
     * @param array<string, mixed>  $case
     * @param array<string, string> $input
     */
    private function assertResult(array $case, CliResult $result, string $dir, array $input): void
    {
        $config = $case['workspace'];
        $expect = $case['expect'];
        self::assertSame($expect['exit'], $result->exit, sprintf("kod wyjścia; stderr: %s\nstdout: %s", $result->stderr, $result->stdout));
        if (array_key_exists('stdout', $expect)) {
            self::assertSame($expect['stdout'], $result->stdout, 'standardowe wyjście');
        }
        if (array_key_exists('stdout_json', $expect)) {
            $rows = json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($rows);
            self::assertCount(count($expect['stdout_json']), $rows, 'liczba elementów tablicy JSON');
            foreach ($expect['stdout_json'] as $index => $fields) {
                self::assertSubset($fields, $rows[$index], sprintf('stdout_json[%d]', $index));
            }
        }
        foreach ($expect['stdout_contains'] ?? [] as $text) {
            self::assertStringContainsString($text, $result->stdout, 'standardowe wyjście');
        }
        foreach ($expect['stderr_contains'] ?? [] as $text) {
            self::assertStringContainsString($text, $result->stderr, 'wyjście błędów');
        }
        if ($expect['exit'] === CliResult::ERROR) {
            self::assertSame('', $result->stdout, 'przy kodzie 2 standardowe wyjście jest puste');
            self::assertNotSame('', $result->stderr, 'przy kodzie 2 wyjście błędów nie jest puste');
        } else {
            self::assertSame('', $result->stderr, 'wyjście błędów');
        }
        foreach ($expect['files'] ?? [] as $path => $content) {
            self::assertFileExists($dir . '/' . $path);
            self::assertSame(CaseFiles::encode((string) $content, $config), file_get_contents($dir . '/' . $path), sprintf('treść pliku %s na dysku', $path));
        }
        foreach ($expect['unchanged'] ?? [] as $path) {
            self::assertSame($input[$path], file_get_contents($dir . '/' . $path), sprintf('plik %s miał zostać bez zmian', $path));
        }
        foreach ($expect['absent'] ?? [] as $path) {
            self::assertFileDoesNotExist($dir . '/' . $path);
        }
        if ($expect['exit'] === CliResult::ERROR) {
            // Przy kodzie 2 żaden plik nie jest zapisany ani utworzony.
            ksort($input);
            self::assertSame($input, self::tree($dir, ''), 'pliki na dysku po błędzie');
        }
    }

    /**
     * Porównanie podzbioru: mapy zagnieżdżone pole po polu, listy i skalary w całości.
     *
     * @param array<string, mixed> $expected
     */
    private static function assertSubset(array $expected, mixed $actual, string $where): void
    {
        self::assertIsArray($actual, $where);
        foreach ($expected as $key => $value) {
            self::assertArrayHasKey($key, $actual, $where);
            if (is_array($value) && !array_is_list($value)) {
                self::assertSubset($value, $actual[$key], $where . '.' . $key);
            } else {
                self::assertSame($value, $actual[$key], $where . '.' . $key);
            }
        }
    }

    /**
     * @return array<string, string> ścieżka względna → treść
     */
    private static function tree(string $dir, string $prefix): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path)) {
                $out += self::tree($path, $prefix . $name . '/');
            } else {
                $out[$prefix . $name] = (string) file_get_contents($path);
            }
        }
        ksort($out);

        return $out;
    }
}
