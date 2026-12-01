<?php

declare(strict_types=1);

namespace Octant\Rules;

/**
 * Wpis raportu: jedno dopasowanie reguły z `message`.
 */
final readonly class ReportEntry
{
    /**
     * @param string $file ścieżka pliku albo katalogu względem korzenia obszaru roboczego
     * @param ?int   $line linia początku węzła w migawce, na której reguła się wykonała; null dla `file` i `dir`
     */
    public function __construct(
        public string $rule,
        public Severity $severity,
        public string $file,
        public ?int $line,
        public string $message,
    ) {
    }

    /**
     * @return array{rule: string, severity: string, file: string, line?: int, message: string}
     */
    public function toArray(): array
    {
        $out = ['rule' => $this->rule, 'severity' => $this->severity->value, 'file' => $this->file];
        if ($this->line !== null) {
            $out['line'] = $this->line;
        }
        $out['message'] = $this->message;

        return $out;
    }

    /**
     * Postać z wiersza poleceń: `ścieżka:linia: severity [id] komunikat`.
     */
    public function __toString(): string
    {
        return sprintf('%s: %s [%s] %s', $this->line === null ? $this->file : $this->file . ':' . $this->line, $this->severity->value, $this->rule, $this->message);
    }
}
