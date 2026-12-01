<?php

declare(strict_types=1);

namespace Octant\Selector;

use Octant\Schema\CommonSchema;
use Octant\Schema\SchemaSet;
use Octant\Selector\Ast\Pseudo;
use Octant\Selector\Ast\SelectorList;
use Octant\Selector\Ast\Step;
use Octant\Selector\Ast\Value;

/**
 * Walidacja drzewa selektora względem schematów i deklaracji pseudoklas (dokument 03, rozdział 8.1,
 * etap 4) oraz kompilacja wyrażeń regularnych (etap 5). Zbiera wszystkie błędy etapu i zgłasza
 * pierwszy według kolumny (dokument 02, rozdział 8).
 */
final class Validator
{
    private const RESERVED_CAPTURES = ['self', 'name'];

    /** @var list<array{int, SelectorErrorCode, string}> pozycja, kod, komunikat */
    private array $errors = [];
    /** @var list<Value> */
    private array $regexes = [];

    public function __construct(
        private readonly SchemaSet $schemas,
        private readonly PseudoRegistry $pseudos,
    ) {
    }

    /**
     * @param string $mode   Parser::MODE_TOP, Value::MODE_RELATIVE albo Value::MODE_NESTED
     * @param bool   $nested prawda, gdy drzewo jest argumentem pseudoklasy (treść aliasu)
     */
    public function validate(SelectorList $list, string $mode = Parser::MODE_TOP, bool $nested = false): void
    {
        $this->errors = [];
        $this->regexes = [];
        $this->selectors($list, $mode, null, $nested);

        if ($this->errors !== []) {
            $first = $this->errors[0];
            foreach ($this->errors as $error) {
                if ($error[0] < $first[0]) {
                    $first = $error;
                }
            }
            throw new SelectorError($first[1], $first[0] + 1, $first[2]);
        }

        $bad = null;
        foreach ($this->regexes as $regex) {
            if (!self::compiles($regex) && ($bad === null || $regex->pos < $bad->pos)) {
                $bad = $regex;
            }
        }
        if ($bad !== null) {
            throw new SelectorError(
                SelectorErrorCode::BadRegex,
                $bad->pos + 1,
                sprintf('Wyrażenia regularnego r"%s" nie da się skompilować.', $bad->text),
            );
        }
    }

    public static function compiles(Value $regex): bool
    {
        $pattern = '~' . str_replace('~', '\~', $regex->text) . '~' . $regex->flags;

        return @preg_match($pattern, '') !== false;
    }

    private function add(int $pos, SelectorErrorCode $code, string $message): void
    {
        $this->errors[] = [$pos, $code, $message];
    }

    private function selectors(SelectorList $list, string $mode, ?string $ownerKind, bool $nested): void
    {
        foreach ($list->selectors as $complex) {
            $previous = null;
            foreach ($complex->steps as $step) {
                $this->step($step, $nested);
                if ($step->kind === 'line' && !$this->lineAllowed($step, $previous, $mode, $ownerKind)) {
                    $this->add(
                        $step->pos,
                        SelectorErrorCode::LineRelation,
                        'Rodzaj "line" jest dostępny tylko jako pierwszy krok albo przez "file/line" i "file//line".',
                    );
                }
                $previous = $step;
            }
        }
    }

    private function lineAllowed(Step $step, ?Step $previous, string $mode, ?string $ownerKind): bool
    {
        $descends = $step->combinator === '/' || $step->combinator === '//';
        if ($previous !== null) {
            return $previous->kind === 'file' && $descends;
        }
        if ($mode === Value::MODE_RELATIVE) {
            return $ownerKind === 'file' && $descends;
        }

        return $step->combinator === null || $descends;
    }

    private function step(Step $step, bool $nested): void
    {
        $kind = $step->kind;
        $status = $this->schemas->kindStatus($kind);
        if ($status === SchemaSet::KIND_PLUGIN_NOT_LOADED) {
            $this->add($step->pos, SelectorErrorCode::UnknownKind, sprintf(
                'Nieznany rodzaj "%s": wtyczka "%s" nie jest załadowana.',
                $kind,
                explode('|', $kind, 2)[0],
            ));
        } elseif ($status === SchemaSet::KIND_UNKNOWN) {
            $this->add($step->pos, SelectorErrorCode::UnknownKind, sprintf(
                'Nieznany rodzaj "%s".%s',
                $kind,
                self::similar($kind, $this->schemas->kinds()),
            ));
        }

        foreach ($step->names as $name) {
            $this->collectRegex($name);
        }
        $flags = $this->schemas->flags();
        foreach ($step->flags as $flag) {
            if (!in_array($flag->text, $flags, true)) {
                $this->add($flag->pos, SelectorErrorCode::UnknownFlag, sprintf(
                    'Nieznana flaga ".%s".%s',
                    $flag->text,
                    self::similar($flag->text, $flags),
                ));
            }
        }
        $roles = $this->schemas->roles();
        foreach ($step->roles as $role) {
            if (!in_array($role->text, $roles, true)) {
                $this->add($role->pos, SelectorErrorCode::UnknownRole, sprintf(
                    'Nieznana rola "@%s".%s',
                    $role->text,
                    self::similar($role->text, $roles),
                ));
            }
        }

        $allowed = $this->schemas->attrsOfKind($kind);
        foreach ($step->attrs as $attr) {
            if (!in_array($attr->key, CommonSchema::attrs(), true)) {
                $this->add($attr->pos, SelectorErrorCode::UnknownAttr, sprintf(
                    'Nieznany atrybut "%s".%s',
                    $attr->key,
                    self::similar($attr->key, CommonSchema::attrs()),
                ));
                continue;
            }
            if ($allowed !== null && !in_array($attr->key, $allowed, true)) {
                $this->add($attr->pos, SelectorErrorCode::AttrNotOnKind, sprintf(
                    'Rodzaj "%s" nie ma atrybutu "%s".',
                    $kind,
                    $attr->key,
                ));
                continue;
            }
            if ($attr->value === null) {
                continue;
            }
            $this->collectRegex($attr->value);
            $type = CommonSchema::ATTR_TYPES[$attr->key] ?? null;
            if ($type !== null && !$attr->value->isRegex() && !self::validTypedValue($type, $attr->value->text)) {
                $this->add($attr->pos, SelectorErrorCode::BadValue, sprintf(
                    'Atrybut "%s" ma typ: %s; podano "%s".',
                    $attr->key,
                    self::typeLabel($type),
                    $attr->value->text,
                ));
            }
        }

        foreach ($step->pseudos as $pseudo) {
            $this->pseudo($pseudo, $kind, $nested);
        }
    }

    private function pseudo(Pseudo $pseudo, string $ownerKind, bool $nested): void
    {
        $name = $pseudo->name;
        $decl = $this->pseudos->get($name);
        if ($decl === null) {
            $this->add($pseudo->pos, SelectorErrorCode::UnknownPseudo, sprintf(
                'Nieznana pseudoklasa ":%s".%s',
                $name,
                self::similar($name, $this->pseudos->names()),
            ));

            return;
        }
        if (!$decl->acceptsCount(count($pseudo->args))) {
            $this->add($pseudo->pos, SelectorErrorCode::BadArgument, sprintf(
                'Pseudoklasa ":%s" przyjmuje %s, podano %d.',
                $name,
                self::countLabel($decl),
                count($pseudo->args),
            ));

            return;
        }
        if ($name === 'as' && $nested) {
            $this->add(
                $pseudo->pos,
                SelectorErrorCode::AsNested,
                'Pseudoklasa ":as()" nie może stać wewnątrz :has(), :not(), :is(), :in() ani :arg().',
            );

            return;
        }
        if ($name === 'as' && $pseudo->args !== [] && $pseudo->args[0]->type === Value::STRING
            && in_array($pseudo->args[0]->text, self::RESERVED_CAPTURES, true)) {
            $this->add($pseudo->pos, SelectorErrorCode::BadArgument, sprintf(
                'Nazwa przechwycenia "%s" jest zastrzeżona.',
                $pseudo->args[0]->text,
            ));

            return;
        }

        foreach ($pseudo->args as $index => $arg) {
            $type = $decl->types[$index];
            if ($type === PseudoDecl::SELECTORS || $type === PseudoDecl::RELATIVE) {
                if ($arg->selectors === null) {
                    $this->add($pseudo->pos, SelectorErrorCode::BadArgument, sprintf(
                        'Pseudoklasa ":%s" wymaga listy selektorów.',
                        $name,
                    ));

                    return;
                }
                $this->selectors($arg->selectors, $type, $ownerKind, true);
                continue;
            }
            $this->collectRegex($arg);
            $matches = match ($type) {
                PseudoDecl::STRING => $arg->type === Value::STRING,
                PseudoDecl::REGEX => $arg->type === Value::REGEX,
                PseudoDecl::PATTERN => $arg->type === Value::GLOB || $arg->type === Value::REGEX,
                default => $arg->type === Value::RAW,
            };
            if (!$matches) {
                $this->add($pseudo->pos, SelectorErrorCode::BadArgument, sprintf(
                    'Argument pseudoklasy ":%s" ma inną postać niż w deklaracji (%s).',
                    $name,
                    self::argLabel($type),
                ));

                return;
            }
            if ($arg->type === Value::RAW) {
                $code = self::checkRawArgument($type, $arg->text);
                if ($code !== null) {
                    $this->add($pseudo->pos, $code, sprintf(
                        'Argument "%s" pseudoklasy ":%s" jest niepoprawny (%s).',
                        $arg->text,
                        $name,
                        self::argLabel($type),
                    ));

                    return;
                }
            }
        }
    }

    private function collectRegex(Value $value): void
    {
        if ($value->isRegex()) {
            $this->regexes[] = $value;
        }
    }

    private static function checkRawArgument(string $type, string $text): ?SelectorErrorCode
    {
        switch ($type) {
            case PseudoDecl::INT:
                if (preg_match('/\A-?[0-9]+\z/', $text) !== 1) {
                    return SelectorErrorCode::BadArgument;
                }

                return ltrim($text, '-0') === '' ? SelectorErrorCode::NthZero : null;
            case PseudoDecl::LINE_NUMBER:
                return preg_match('/\A[0-9]+\z/', $text) === 1 && ltrim($text, '0') !== ''
                    ? null
                    : SelectorErrorCode::BadArgument;
            case PseudoDecl::RANGE:
                if (preg_match('/\A([0-9]+)?(\.\.)?([0-9]+)?\z/', $text, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
                    return SelectorErrorCode::BadArgument;
                }
                [$from, $dots, $to] = [$m[1] ?? null, $m[2] ?? null, $m[3] ?? null];
                if (($from === null && $to === null) || ($dots === null && $to !== null)) {
                    return SelectorErrorCode::BadArgument;
                }
                if ($from !== null && $to !== null && self::compareDigits($from, $to) > 0) {
                    return SelectorErrorCode::BadArgument;
                }

                return null;
            case PseudoDecl::LANG:
                return preg_match('/\A[a-z][a-z0-9-]*((!=|<=|>=|=|<|>)[0-9]+(\.[0-9]+)*)?\z/', $text) === 1
                    ? null
                    : SelectorErrorCode::BadArgument;
            default:
                return null;
        }
    }

    /**
     * Porównanie liczb zapisanych cyframi bez ograniczenia zakresu int.
     */
    private static function compareDigits(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private static function validTypedValue(string $type, string $text): bool
    {
        return match ($type) {
            CommonSchema::TYPE_NUMBER => preg_match('/\A-?[0-9]+(\.[0-9]+)?\z/', $text) === 1,
            CommonSchema::TYPE_SIZE => preg_match('/\A[0-9]+(\.[0-9]+)?[kKmMgG]?\z/', $text) === 1,
            CommonSchema::TYPE_VERSION => preg_match('/\A[0-9]+(\.[0-9]+)*\z/', $text) === 1,
            CommonSchema::TYPE_DATE => self::validDate($text),
            default => true,
        };
    }

    /**
     * Postać daty; istnienie daty lokalnej w strefie obszaru roboczego sprawdza wykonanie zapytania.
     */
    private static function validDate(string $text): bool
    {
        if (preg_match('/\A-[0-9]+[dhm]\z/', $text) === 1) {
            return true;
        }
        $pattern = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?:T([0-9]{2}):([0-9]{2}):([0-9]{2}))?(Z|[+-][0-9]{2}:[0-9]{2})?\z/';
        if (preg_match($pattern, $text, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $hasTime = ($m[4] ?? null) !== null;
        if (($m[7] ?? null) !== null && !$hasTime) {
            return false;
        }
        if ((int) $m[1] < 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return !$hasTime || ((int) $m[4] <= 23 && (int) $m[5] <= 59 && (int) $m[6] <= 59);
    }

    private static function typeLabel(string $type): string
    {
        return match ($type) {
            CommonSchema::TYPE_NUMBER => 'liczba',
            CommonSchema::TYPE_SIZE => 'rozmiar',
            CommonSchema::TYPE_DATE => 'data',
            CommonSchema::TYPE_VERSION => 'wersja',
            default => $type,
        };
    }

    private static function argLabel(string $type): string
    {
        return match ($type) {
            PseudoDecl::STRING => 'napis',
            PseudoDecl::REGEX => 'wyrażenie regularne r"…"',
            PseudoDecl::PATTERN => 'wzorzec: glob albo r"…"',
            PseudoDecl::INT => 'liczba całkowita różna od zera, bez znaku "+"',
            PseudoDecl::LINE_NUMBER => 'numer linii od 1',
            PseudoDecl::RANGE => 'zakres linii a..b',
            PseudoDecl::LANG => 'język z opcjonalnym testem wersji, np. php>=8.1',
            default => 'wartość bez cudzysłowu',
        };
    }

    private static function countLabel(PseudoDecl $decl): string
    {
        $max = count($decl->types);
        $min = $max - $decl->optional;

        return $min === $max ? sprintf('argumentów: %d', $max) : sprintf('argumentów: od %d do %d', $min, $max);
    }

    /**
     * @param list<string> $candidates
     */
    private static function similar(string $name, array $candidates): string
    {
        $best = [];
        foreach ($candidates as $candidate) {
            $distance = levenshtein($name, $candidate);
            if ($distance <= max(1, intdiv(strlen($name), 3))) {
                $best[$candidate] = $distance;
            }
        }
        if ($best === []) {
            return '';
        }
        asort($best);

        return ' Podobne: ' . implode(', ', array_slice(array_keys($best), 0, 3)) . '.';
    }
}
