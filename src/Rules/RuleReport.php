<?php

declare(strict_types=1);

namespace Octant\Rules;

/**
 * Raport wykonania pliku reguł: wpisy w kolejności reguł, w regule w kolejności dokumentu.
 */
final readonly class RuleReport
{
    /**
     * @param list<ReportEntry> $entries
     * @param list<string>      $files   pliki zmienione przez reguły z `do`, w kolejności dokumentu
     */
    public function __construct(
        public array $entries = [],
        public array $files = [],
    ) {
    }

    public function hasErrors(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->severity === Severity::Error) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{rule: string, severity: string, file: string, line?: int, message: string}>
     */
    public function toArray(): array
    {
        return array_map(static fn (ReportEntry $entry): array => $entry->toArray(), $this->entries);
    }
}
