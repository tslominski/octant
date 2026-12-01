<?php

declare(strict_types=1);

// Generowanie kodu od zera z opisu w tablicy. Jeden opis encji daje: klasę DTO, wyliczenia
// dla pól z listą wartości, interfejs repozytorium i implementację w pamięci.
// Warunki widoczne w wyniku:
//  - readonly i enum tylko dla wersji docelowej PHP >= 8.1 (dla 8.0: bez readonly, klasa ze stałymi),
//  - parametry promowane w konstruktorze dla PHP >= 8.0 (dla 7.4: właściwości i przypisania),
//  - pole nullable dostaje typ ?T i wartość domyślną null, a w konstruktorze stoi po polach wymaganych,
//  - encja z więcej niż 4 polami dostaje metodę statyczną fromArray(),
//  - encja zmienna (immutable: false) dostaje metody withXxx() tylko dla pól oznaczonych editable.

use Octant\Build\Fragment;
use Octant\Code;
use Octant\Octant;
use Octant\Workspace;

require __DIR__ . '/bootstrap.php';

const FROM_ARRAY_THRESHOLD = 4;

$entities = [
    'Customer' => [
        'immutable' => true,
        'fields' => [
            'id' => ['type' => 'int'],
            'email' => ['type' => 'string'],
            'phone' => ['type' => 'string', 'nullable' => true],
            'segment' => ['type' => 'string', 'values' => ['retail', 'wholesale', 'vip']],
        ],
    ],
    'Invoice' => [
        'immutable' => false,
        'fields' => [
            'id' => ['type' => 'int'],
            'customerId' => ['type' => 'int'],
            'number' => ['type' => 'string'],
            'totalCents' => ['type' => 'int', 'editable' => true],
            'state' => ['type' => 'string', 'values' => ['open', 'paid', 'void'], 'editable' => true],
            'note' => ['type' => 'string', 'nullable' => true, 'editable' => true],
        ],
    ],
];

/**
 * @param array<string, array{immutable: bool, fields: array<string, array<string, mixed>>}> $entities
 */
function generate(array $entities, string $phpVersion): Workspace
{
    $modern = version_compare($phpVersion, '8.1', '>=');
    $promoted = version_compare($phpVersion, '8.0', '>=');
    // Obszar roboczy w pamięci; wersję języka nowych plików wtyczka odczytuje z composer.json.
    $ws = Octant::fromFiles([
        'composer.json' => json_encode(['require' => ['php' => '^' . $phpVersion]], JSON_PRETTY_PRINT) . "\n",
    ]);

    foreach ($entities as $entity => $spec) {
        $namespace = 'App\\Generated';
        foreach ($spec['fields'] as $field => $options) {
            if (isset($options['values'])) {
                $ws->create(
                    sprintf('src/Generated/%s.php', valueTypeName($entity, $field)),
                    Code::namespace($namespace)->append(valueType($entity, $field, $options['values'], $modern)),
                );
            }
        }
        $ws->create(sprintf('src/Generated/%s.php', $entity), Code::namespace($namespace)->append(dto($entity, $spec, $modern, $promoted)));
        $ws->create(sprintf('src/Generated/%sRepository.php', $entity), Code::namespace($namespace)->append(repositoryInterface($entity)));
        $ws->create(sprintf('src/Generated/InMemory%sRepository.php', $entity), Code::namespace($namespace)->append(inMemoryRepository($entity)));
    }

    return $ws;
}

function valueTypeName(string $entity, string $field): string
{
    return $entity . ucfirst($field);
}

/** @param array<string, mixed> $options */
function fieldType(string $entity, string $field, array $options, bool $modern): string
{
    // Dla PHP 8.0 pole z listą wartości zostaje napisem; klasa ze stałymi tylko nazywa dozwolone wartości.
    $type = isset($options['values']) && $modern ? valueTypeName($entity, $field) : $options['type'];

    return ($options['nullable'] ?? false) ? '?' . $type : $type;
}

/**
 * Pola wymagane przed polami nullable: parametr z wartością domyślną przed wymaganym jest w PHP 8 przestarzały.
 *
 * @param array<string, array<string, mixed>> $fields
 *
 * @return array<string, array<string, mixed>>
 */
function constructorOrder(array $fields): array
{
    $required = array_filter($fields, static fn (array $options): bool => !($options['nullable'] ?? false));
    $optional = array_filter($fields, static fn (array $options): bool => $options['nullable'] ?? false);

    return $required + $optional;
}

/** @param list<string> $values */
function valueType(string $entity, string $field, array $values, bool $modern): Fragment
{
    $name = valueTypeName($entity, $field);
    if ($modern) {
        $enum = Code::enum($name, type: 'string');
        foreach ($values as $value) {
            $enum->enumCase(ucfirst($value), value: var_export($value, true))->end();
        }

        return $enum;
    }
    $class = Code::class($name)->addFlag('final');
    foreach ($values as $value) {
        $class->const(strtoupper($value), value: var_export($value, true))->addFlag('public')->end();
    }

    return $class;
}

/** @param array{immutable: bool, fields: array<string, array<string, mixed>>} $spec */
function dto(string $entity, array $spec, bool $modern, bool $promoted): Fragment
{
    $class = Code::class($entity)->addFlag('final');
    $class->append(sprintf('/** Wygenerowane z opisu encji %s; nie edytować ręcznie. */', $entity), 'doc');

    $readonly = $spec['immutable'] && $modern;
    if (!$promoted) {
        // PHP 7.4: właściwości jako osobne deklaracje, wartości przypisuje ciało konstruktora.
        foreach ($spec['fields'] as $field => $options) {
            $class->property($field, type: fieldType($entity, $field, $options, $modern))->addFlag('private')->end();
        }
    }

    $constructor = Code::method('__construct')->addFlag('public');
    foreach (constructorOrder($spec['fields']) as $field => $options) {
        $param = $constructor->param($field, type: fieldType($entity, $field, $options, $modern));
        if ($options['nullable'] ?? false) {
            $param->attr('default', 'null');
        }
        if ($promoted) {
            // Flaga widoczności na parametrze konstruktora czyni go parametrem promowanym.
            $param->addFlag('private');
            if ($readonly) {
                $param->addFlag('readonly');
            }
        }
        $param->end();
        if (!$promoted) {
            $constructor->append(sprintf('$this->%1$s = $%1$s;', $field));
        }
    }
    $class->append($constructor);

    foreach ($spec['fields'] as $field => $options) {
        $type = fieldType($entity, $field, $options, $modern);
        $class->method($field, returns: $type)->addFlag('public')
            ->append(sprintf('return $this->%s;', $field))
            ->end();
        if (!$spec['immutable'] && ($options['editable'] ?? false)) {
            $class->method('with' . ucfirst($field), returns: 'self')->addFlag('public')
                // Kilka instrukcji w jednym append(): każdy napis spoza słownika ról jest kolejnym tekstem.
                ->append('$copy = clone $this;', sprintf('$copy->%1$s = $%1$s;', $field), '', 'return $copy;')
                ->param($field, type: $type)
                ->end()
                ->end();
        }
    }

    if (count($spec['fields']) > FROM_ARRAY_THRESHOLD) {
        $arguments = [];
        foreach (constructorOrder($spec['fields']) as $field => $options) {
            $read = sprintf("\$data['%s']", $field);
            if (isset($options['values']) && $modern) {
                $read = sprintf('%s::from(%s)', valueTypeName($entity, $field), $read);
            }
            $arguments[] = ($options['nullable'] ?? false) ? sprintf("\$data['%s'] ?? null", $field) : $read;
        }
        $class->method('fromArray', returns: 'self')->addFlag('public', 'static')
            ->append("return new self(\n    " . implode(",\n    ", $arguments) . ",\n);")
            ->append('/** @param array<string, mixed> $data */', 'doc')
            ->param('data', type: 'array');
    }

    return $class;
}

function repositoryInterface(string $entity): Fragment
{
    return Code::interface($entity . 'Repository')->append(
        Code::method('find', returns: '?' . $entity)->addFlag('public')->append(Code::param('id', type: 'int')),
        Code::method('save', returns: 'void')->addFlag('public')->append(Code::param(lcfirst($entity), type: $entity)),
    );
}

function inMemoryRepository(string $entity): Fragment
{
    $variable = lcfirst($entity);

    return Code::class('InMemory' . $entity . 'Repository', implements: [$entity . 'Repository'])->addFlag('final')->append(
        Code::property('items', type: 'array', default: '[]')->addFlag('private')
            ->append(sprintf('/** @var array<int, %s> */', $entity), 'doc'),
        Code::method('find', returns: '?' . $entity)->addFlag('public')
            ->append('return $this->items[$id] ?? null;')
            ->append(Code::param('id', type: 'int')),
        Code::method('save', returns: 'void')->addFlag('public')
            ->append(sprintf('$this->items[$%1$s->id()] = $%1$s;', $variable))
            ->append(Code::param($variable, type: $entity)),
    );
}

// --- PHP 8.2 -------------------------------------------------------------------------------

section('Wersja docelowa PHP 8.2: lista utworzonych plików');
$ws = generate($entities, '8.2');
$files = $ws->dump();
lines(array_keys($files));

section('PHP 8.2: Customer.php (encja niezmienna: parametry promowane readonly, typ wyliczeniowy, pole nullable)');
echo $files['src/Generated/Customer.php'];

section('PHP 8.2: CustomerSegment.php');
echo $files['src/Generated/CustomerSegment.php'];

section('PHP 8.2: Invoice.php jako diff (6 pól: fromArray(); pola editable: withXxx())');
echo implode("\n", array_slice(explode("\n", UnifiedSlice::of($ws->diff(), 'src/Generated/Invoice.php')), 0, 200)), "\n";

section('PHP 8.2: zapis do example/out/generated-8.2');
$written = $ws->write(root: OUT_DIR . '/generated-8.2');
printf("  zapisane pliki: %d\n", count($written));

section('PHP 8.2: selektory potwierdzające zgodność kodu z opisem');
foreach ($entities as $entity => $spec) {
    $count = count($spec['fields']);
    printf("  %-8s parametry promowane: %d z %d, akcesory: %d z %d, fromArray: %s (oczekiwane: %s), readonly: %d (oczekiwane: %d)\n",
        $entity,
        $ws->find(sprintf('class#%s/method#__construct/param.promoted', $entity))->count(), $count,
        $ws->find(sprintf('class#%s/method.public[params=0]', $entity))->count(), $count,
        $ws->find(sprintf('class#%s/method.static#fromArray', $entity))->exists() ? 'jest' : 'brak',
        $count > FROM_ARRAY_THRESHOLD ? 'jest' : 'brak',
        $ws->find(sprintf('class#%s/method#__construct/param.promoted.readonly', $entity))->count(),
        $spec['immutable'] ? $count : 0,
    );
}
lines($ws->find('enum:as(e)/enum-case')->format('{{e.name}}::{{name}} = {{value}}'));
lines($ws->find('class:implements(*Repository)')->format('{{name}} implementuje {{implements}}'));

// --- PHP 8.0 -------------------------------------------------------------------------------

section('Wersja docelowa PHP 8.0: Customer.php (parametry promowane bez readonly, segment jako string)');
$legacy = generate($entities, '8.0');
$legacyFiles = $legacy->dump();
echo $legacyFiles['src/Generated/Customer.php'];

section('PHP 8.0: CustomerSegment.php (klasa ze stałymi zamiast enum)');
echo $legacyFiles['src/Generated/CustomerSegment.php'];

section('PHP 8.0: biblioteka odrzuca konstrukcję spoza wersji pliku');
try {
    $legacy->create('src/Generated/Broken.php', Code::enum('Broken'));
    echo "  brak błędu\n";
} catch (Throwable $error) {
    echo '  ', $error->getMessage(), "\n";
}

section('PHP 8.0: zapis do example/out/generated-8.0');
printf("  zapisane pliki: %d\n", count($legacy->write(root: OUT_DIR . '/generated-8.0')));

// --- PHP 7.4 -------------------------------------------------------------------------------

section('Wersja docelowa PHP 7.4: Customer.php (właściwości i przypisania zamiast parametrów promowanych)');
$oldest = generate($entities, '7.4');
echo $oldest->dump()['src/Generated/Customer.php'];

section('PHP 7.4: biblioteka odrzuca parametr promowany');
try {
    $oldest->create('src/Generated/Promoted.php', Code::class('Promoted')->method('__construct')->param('id', type: 'int')->addFlag('private'));
    echo "  brak błędu\n";
} catch (Throwable $error) {
    echo '  ', $error->getMessage(), "\n";
}

/** Wycina z diffu blok jednego pliku. */
final class UnifiedSlice
{
    public static function of(string $diff, string $path): string
    {
        $blocks = preg_split('/^(?=--- )/m', $diff) ?: [];
        foreach ($blocks as $block) {
            if (str_contains(strtok($block, "\n") . "\n" . strtok("\n"), 'b/' . $path)) {
                return rtrim($block, "\n");
            }
        }

        return '';
    }
}
