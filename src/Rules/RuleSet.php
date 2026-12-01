<?php

declare(strict_types=1);

namespace Octant\Rules;

use Octant\Edit\Directive;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Octant\Edit\Op;
use Octant\Unresolved;

/**
 * Plik reguł (dokument 03, rozdział 4.2) po kontroli budowy. Selektorów nie kompiluje:
 * robi to obszar roboczy, bo poprawność rodzaju zależy od załadowanych wtyczek.
 */
final readonly class RuleSet
{
    private const RULE_KEYS = ['id', 'select', 'do', 'message', 'severity'];
    private const TEXT_DIRECTIVES = [
        Op::Rename, Op::AddFlag, Op::RemoveFlag, Op::ToggleFlag, Op::ReplaceWith,
        Op::Before, Op::After, Op::Prepend, Op::Append, Op::Wrap, Op::Text,
    ];

    /**
     * @param list<Rule> $rules
     */
    private function __construct(
        public array $rules,
    ) {
    }

    /**
     * @throws RuleError kod `bad-rules`, gdy pliku nie ma albo nie da się go odczytać
     */
    public static function fromFile(string $path): self
    {
        $content = is_file($path) ? @file_get_contents($path) : false;
        if ($content === false) {
            throw new RuleError(RuleErrorCode::BadRules, sprintf('Nie można odczytać pliku reguł "%s".', $path));
        }

        return self::fromYaml($content);
    }

    /**
     * @throws RuleError kod `bad-rules` dla niepoprawnego YAML (także powtórzonego klucza) i złej budowy
     */
    public static function fromYaml(string $yaml): self
    {
        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException $error) {
            throw new RuleError(RuleErrorCode::BadRules, sprintf('Plik reguł nie jest poprawnym YAML: %s', $error->getMessage()), null, $error);
        }

        return self::fromArray($data);
    }

    /**
     * @param mixed $data treść pliku reguł po odczycie YAML
     *
     * @throws RuleError kod `bad-rules`
     */
    public static function fromArray(mixed $data): self
    {
        if (!self::isMap($data) || array_keys($data) !== ['rules']) {
            throw self::bad(null, 'Plik reguł jest mapą z jednym kluczem "rules".');
        }
        if (!is_array($data['rules']) || !array_is_list($data['rules'])) {
            throw self::bad(null, 'Klucz "rules" zawiera listę reguł.');
        }
        $rules = [];
        $seen = [];
        foreach ($data['rules'] as $rule) {
            if (!self::isMap($rule)) {
                throw self::bad(null, 'Reguła jest mapą.');
            }
            $id = $rule['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw self::bad(null, 'Reguła wymaga pola "id" z niepustym napisem.');
            }
            if (isset($seen[$id])) {
                throw self::bad($id, 'Identyfikator reguły powtarza się w pliku.');
            }
            $seen[$id] = true;
            foreach (array_keys($rule) as $key) {
                if (!in_array($key, self::RULE_KEYS, true)) {
                    throw self::bad($id, sprintf('Nieznany klucz "%s"; dozwolone: %s.', $key, implode(', ', self::RULE_KEYS)));
                }
            }
            if (!is_string($rule['select'] ?? null)) {
                throw self::bad($id, 'Reguła wymaga pola "select" z selektorem.');
            }
            $hasDo = array_key_exists('do', $rule);
            $hasMessage = array_key_exists('message', $rule);
            if (!$hasDo && !$hasMessage) {
                throw self::bad($id, 'Reguła wymaga pola "do" albo "message".');
            }
            if ($hasMessage && !is_string($rule['message'])) {
                throw self::bad($id, 'Pole "message" jest napisem.');
            }
            $severity = Severity::DEFAULT;
            if (array_key_exists('severity', $rule)) {
                $severity = $rule['severity'] instanceof Severity ? $rule['severity'] : (is_string($rule['severity']) ? Severity::tryFrom($rule['severity']) : null);
                if ($severity === null) {
                    throw self::bad($id, sprintf('Pole "severity" ma wartość %s.', implode(', ', array_map(static fn (Severity $case): string => $case->value, Severity::cases()))));
                }
            }
            if ($hasDo) {
                self::checkDirectives($id, $rule['do']);
            }
            $rules[] = new Rule($id, $rule['select'], $hasDo ? $rule['do'] : null, $hasMessage ? $rule['message'] : null, $severity);
        }

        return new self($rules);
    }

    private static function checkDirectives(string $id, mixed $do): void
    {
        if (!is_array($do) || $do === [] || !array_is_list($do)) {
            throw self::bad($id, 'Pole "do" jest niepustą listą dyrektyw.');
        }
        foreach ($do as $directive) {
            if (!self::isMap($directive) || count($directive) !== 1) {
                throw self::bad($id, 'Element listy "do" jest mapą z jednym kluczem dyrektywy.');
            }
            $name = (string) array_key_first($directive);
            $argument = $directive[$name];
            $op = Op::tryFrom($name);
            if ($op === null) {
                throw self::bad($id, sprintf('Nieznana dyrektywa "%s".', $name));
            }
            if ($op === Op::RenameSymbol) {
                $name = is_array($argument) ? ($argument['name'] ?? null) : $argument;
                $mode = is_array($argument) ? ($argument['unresolved'] ?? 'fail') : 'fail';
                if (!is_string($name) || $name === '' || (is_array($argument) && array_diff(array_keys($argument), ['name', 'unresolved']) !== [])
                    || !is_string($mode) || Unresolved::tryFrom($mode) === null) {
                    throw self::bad($id, 'Dyrektywa "renameSymbol" wymaga nazwy albo mapy z kluczami "name" i "unresolved" (fail, skip, rename).');
                }
            } elseif ($op === Op::AddImport) {
                $fqn = is_array($argument) ? ($argument['fqn'] ?? null) : $argument;
                $alias = is_array($argument) ? ($argument['alias'] ?? null) : null;
                if (!is_string($fqn) || $fqn === '' || ($alias !== null && !is_string($alias))
                    || (is_array($argument) && array_diff(array_keys($argument), ['fqn', 'alias']) !== [])) {
                    throw self::bad($id, 'Dyrektywa "addImport" wymaga nazwy pełnej albo mapy z kluczami "fqn" i "alias".');
                }
            } elseif ($op === Op::Attr) {
                if (!self::isMap($argument) || $argument === []) {
                    throw self::bad($id, 'Dyrektywa "attr" wymaga mapy atrybut → wartość.');
                }
                foreach ($argument as $key => $value) {
                    if ($value !== null && !is_string($value)) {
                        // Parser YAML nie zachowuje zapisu liczby (0.0 daje 0), a wartość atrybutu jest tekstem źródłowym.
                        throw self::bad($id, sprintf('Wartość atrybutu "%s" jest napisem albo null; liczbę zapisz w apostrofach.', $key));
                    }
                }
            } elseif ($op === Op::Remove || $op === Op::Unwrap) {
                if ($argument !== true) {
                    throw self::bad($id, sprintf('Dyrektywa "%s" ma wartość true.', $name));
                }
            } elseif (($op === Op::Prepend || $op === Op::Append) && is_array($argument)) {
                if (!is_string($argument['text'] ?? null) || array_diff(array_keys($argument), ['text', 'role']) !== []) {
                    throw self::bad($id, sprintf('Dyrektywa "%s" w postaci mapy ma klucze "text" (napis) i "role".', $name));
                }
                if (array_key_exists('role', $argument) && !is_string($argument['role'])) {
                    throw self::bad($id, sprintf('Pole "role" dyrektywy "%s" jest napisem.', $name));
                }
            } elseif (in_array($op, self::TEXT_DIRECTIVES, true)) {
                if (!is_string($argument)) {
                    throw self::bad($id, sprintf('Dyrektywa "%s" wymaga napisu.', $name));
                }
            } else {
                throw self::bad($id, sprintf('Nieznana dyrektywa "%s".', $name));
            }
        }
    }

    /**
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    private static function bad(?string $rule, string $message): RuleError
    {
        return new RuleError(RuleErrorCode::BadRules, $message, $rule);
    }
}
