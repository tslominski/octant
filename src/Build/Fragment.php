<?php

declare(strict_types=1);

namespace Octant\Build;

use Octant\Edit\EditError;
use Octant\Language\LanguageRegistry;
use Octant\Schema\CommonSchema;
use Octant\Schema\SchemaSet;
use Octant\Selector\SelectorError;
use Octant\Selector\SelectorErrorCode;
use Octant\Edit\EditErrorCode;
use Octant\Attr;
use Octant\Flag;
use Octant\Role;
use Octant\Schema\Names;

/**
 * Fragment: opis węzła, którego nie ma jeszcze w żadnym pliku (dokument 03, rozdział 13).
 * Obiekt jest jednym węzłem drzewa fragmentu; metoda rodzaju zwraca węzeł dziecka, więc łańcuch
 * wywołań przesuwa się po drzewie. Odbiorca fragmentu (dyrektywa, `create()`, `append()`
 * innego fragmentu, `render()`) bierze drzewo od korzenia i je kopiuje.
 *
 * @method self namespace(?string $name = null, string|array|null ...$attributes)
 * @method self import(string $name, string|array|null ...$attributes)
 * @method self class(?string $name = null, string|array|null ...$attributes)
 * @method self interface(string $name, string|array|null ...$attributes)
 * @method self trait(string $name, string|array|null ...$attributes)
 * @method self enum(string $name, string|array|null ...$attributes)
 * @method self enumCase(string $name, string|array|null ...$attributes)
 * @method self function(string $name, string|array|null ...$attributes)
 * @method self method(string $name, string|array|null ...$attributes)
 * @method self param(string $name, string|array|null ...$attributes)
 * @method self property(string $name, string|array|null ...$attributes)
 * @method self const(string $name, string|array|null ...$attributes)
 */
final class Fragment
{
    public const ROLE_BODY = 'body';
    public const ROLE_PARAMS = 'params';
    public const ROLE_DOC = 'doc';

    /** Dzieci dodawane metodą rodzaju: rodzic → rodzaje dzieci (rozdział 13.3, reguła 1). */
    private const ACCEPTS = [
        'namespace' => ['import', 'class', 'interface', 'trait', 'enum', 'function', 'const', 'declare'],
        'class' => ['method', 'property', 'const', 'trait-use'],
        'interface' => ['method', 'property', 'const', 'trait-use'],
        'trait' => ['method', 'property', 'const', 'trait-use'],
        'enum' => ['method', 'property', 'const', 'trait-use', 'enum-case'],
        'function' => ['param'],
        'method' => ['param'],
    ];

    private const BUILDABLE = [
        'namespace', 'import', 'class', 'interface', 'trait', 'enum', 'enum-case', 'function', 'method',
        'param', 'property', 'const', 'trait-use', 'declare',
    ];

    /** Flagi słownika, które są modyfikatorami rodzaju; czy język je ma, rozstrzyga wydruk wtyczki. */
    private const MODIFIERS = [
        'class' => ['abstract', 'final', 'sealed', 'readonly', 'static', 'partial'],
        'interface' => ['abstract', 'final', 'sealed', 'readonly', 'static', 'partial'],
        'trait' => ['abstract', 'final', 'sealed', 'readonly', 'static', 'partial'],
        'enum' => ['abstract', 'final', 'sealed', 'readonly', 'static', 'partial'],
        'function' => ['static', 'abstract', 'final', 'async', 'public', 'protected', 'private'],
        'method' => ['static', 'abstract', 'final', 'async', 'public', 'protected', 'private'],
        'property' => ['static', 'readonly', 'public', 'protected', 'private'],
        'const' => ['final', 'public', 'protected', 'private'],
        'param' => ['variadic', 'by-ref', 'public', 'protected', 'private', 'readonly'],
        'enum-case' => ['public', 'protected', 'private'],
    ];

    /** Atrybuty, które fragment danego rodzaju przyjmuje; pozostałe atrybuty słownika są wyliczane z kodu. */
    private const SETTABLE = [
        'class' => ['extends', 'implements'],
        'interface' => ['extends'],
        'enum' => ['type', 'implements'],
        'function' => ['returns'],
        'method' => ['returns', 'visibility'],
        'param' => ['type', 'default', 'visibility'],
        'property' => ['type', 'default', 'visibility'],
        'const' => ['type', 'value', 'visibility'],
        'enum-case' => ['value'],
        'import' => ['alias'],
        'declare' => ['value'],
    ];

    private const VISIBILITY = ['public', 'protected', 'private'];

    /** Role, w których fragment przyjmuje tekst, według rodzaju. */
    private const TEXT_ROLES = [
        self::ROLE_BODY => ['namespace', 'class', 'interface', 'trait', 'enum', 'function', 'method'],
        self::ROLE_DOC => ['class', 'interface', 'trait', 'enum', 'function', 'method', 'property', 'const', 'enum-case', 'param'],
        self::ROLE_PARAMS => ['function', 'method'],
    ];

    private static ?SchemaSet $schemas = null;

    /** @var list<string> */
    private array $flags = [];
    /** @var array<string, string|list<string>> */
    private array $attrs = [];
    /** @var array<string, list<self|string>> */
    private array $children = [];
    private ?self $parent = null;

    private function __construct(
        public readonly string $kind,
        public readonly ?string $name,
    ) {
    }

    /**
     * Fragment bez rodzica; `$arguments` jak w metodzie rodzaju: nazwa i argumenty nazwane (atrybuty).
     *
     * @param array<int|string, mixed> $arguments
     *
     * @throws SelectorError kody `unknown-kind`, `unknown-attr`
     * @throws EditError     kod `not-applicable`
     */
    public static function create(string $kind, array $arguments = []): self
    {
        return self::build($kind, $arguments);
    }

    /**
     * Nazwa metody rodzaju w zapisie camelCase (`enumCase`) → rodzaj (`enum-case`).
     */
    public static function kindOfMethod(string $method): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $method));
    }

    /**
     * Metoda rodzaju: tworzy dziecko w jego roli domyślnej i zwraca je. Fragment, który takiego
     * dziecka nie przyjmuje, oddaje wywołanie najbliższemu przodkowi, który je przyjmuje.
     *
     * @param array<int|string, mixed> $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        return $this->child(self::kindOfMethod($method), $arguments);
    }

    /**
     * Metoda rodzaju dla rodzaju podanego napisem: `kind('trait-use', 'Timestamps')`.
     */
    public function kind(string $kind, mixed ...$arguments): self
    {
        return $this->child($kind, $arguments);
    }

    /**
     * @throws SelectorError kod `unknown-flag`
     * @throws EditError     kod `not-applicable` dla flagi, która nie jest modyfikatorem tego rodzaju
     */
    public function addFlag(Flag|string ...$flags): self
    {
        $flags = array_map(Names::of(...), array_values($flags));
        foreach ($flags as $flag) {
            if (!in_array($flag, self::schemas()->flags(), true)) {
                throw new SelectorError(SelectorErrorCode::UnknownFlag, 1, sprintf('Nieznana flaga "%s".', $flag));
            }
            if (!in_array($flag, self::MODIFIERS[$this->kind] ?? [], true)) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Flaga "%s" nie jest modyfikatorem rodzaju "%s".', $flag, $this->kind));
            }
            if (!in_array($flag, $this->flags, true)) {
                $this->flags[] = $flag;
            }
        }

        return $this;
    }

    /**
     * @param string|list<string>|null $value tekst źródłowy wartości, lista nazw albo null (usuwa atrybut)
     *
     * @throws SelectorError kod `unknown-attr`
     * @throws EditError     kod `not-applicable` dla atrybutu, którego rodzaj nie przyjmuje
     */
    public function attr(Attr|string $key, string|array|null $value): self
    {
        $key = Names::of($key);
        if (!in_array($key, CommonSchema::attrs(), true)) {
            throw new SelectorError(SelectorErrorCode::UnknownAttr, 1, sprintf('Nieznany atrybut "%s".', $key));
        }
        if (!in_array($key, self::SETTABLE[$this->kind] ?? [], true)) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Fragment rodzaju "%s" nie przyjmuje atrybutu "%s".', $this->kind, $key));
        }
        if ($key === 'visibility') {
            $this->flags = array_values(array_diff($this->flags, self::VISIBILITY));
            if ($value !== null) {
                if (!is_string($value) || !in_array($value, self::VISIBILITY, true)) {
                    throw new EditError(EditErrorCode::NotApplicable, 'Atrybut "visibility" przyjmuje public, protected albo private.');
                }
                $this->flags[] = $value;
            }

            return $this;
        }
        if ($value === null) {
            unset($this->attrs[$key]);
        } else {
            $this->attrs[$key] = is_array($value) ? array_values(array_map(strval(...), $value)) : $value;
        }

        return $this;
    }

    /**
     * Dodaje dzieci na końcu listy roli. Napis jako pierwszy argument jest tekstem. Ostatni argument
     * jest rolą, gdy jest przypadkiem `Role` albo napisem równym nazwie roli ze słownika; każdy inny
     * napis jest kolejnym tekstem. Nie wraca do przodka.
     *
     * @throws EditError kod `not-applicable`
     */
    public function append(self|Role|string ...$content): self
    {
        return $this->insert(array_values($content), false);
    }

    /**
     * Jak `append()`, na początku listy roli; kilka fragmentów zachowuje kolejność argumentów.
     */
    public function prepend(self|Role|string ...$content): self
    {
        return $this->insert(array_values($content), true);
    }

    /**
     * Rodzic w drzewie fragmentu; na korzeniu ten sam fragment.
     */
    public function end(): self
    {
        return $this->parent ?? $this;
    }

    public function root(): self
    {
        $fragment = $this;
        while ($fragment->parent !== null) {
            $fragment = $fragment->parent;
        }

        return $fragment;
    }

    /**
     * Tekst fragmentu od korzenia, bez końcowego znaku końca linii.
     *
     * @throws EditError kody `not-applicable` (język nie ma konstrukcji, brak wtyczki z edytorem) i `version`
     */
    public function render(string $language, string $version): string
    {
        $editor = null;
        foreach (LanguageRegistry::create() as $candidate) {
            if ($candidate->id() === $language || in_array($language, $candidate->aliases(), true)) {
                $editor = $candidate->editor();
                break;
            }
        }
        if ($editor === null) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Brak wtyczki języka "%s" z edytorem; fragmentu nie da się wydrukować.', $language));
        }

        return $editor->render($this->root(), $version);
    }

    /**
     * Kopia drzewa od korzenia: odbiorca fragmentu nie widzi jego późniejszych zmian.
     */
    public function snapshot(): self
    {
        return $this->root()->copy(null);
    }

    /**
     * @return list<string>
     */
    public function flags(): array
    {
        return $this->flags;
    }

    public function hasFlag(string $flag): bool
    {
        return in_array($flag, $this->flags, true);
    }

    /**
     * @return string|list<string>|null
     */
    public function attribute(string $key): string|array|null
    {
        return $this->attrs[$key] ?? null;
    }

    /**
     * @return list<self|string> fragmenty i teksty w kolejności dodania
     */
    public function children(string $role): array
    {
        return $this->children[$role] ?? [];
    }

    public function parent(): ?self
    {
        return $this->parent;
    }

    public static function defaultRole(string $kind): string
    {
        return $kind === 'param' ? self::ROLE_PARAMS : self::ROLE_BODY;
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private static function build(string $kind, array $arguments): self
    {
        $status = self::schemas()->kindStatus($kind);
        if ($status !== SchemaSet::KIND_OK || $kind === '*') {
            throw new SelectorError(SelectorErrorCode::UnknownKind, 1, sprintf('Nieznany rodzaj "%s".', $kind));
        }
        if (!in_array($kind, self::BUILDABLE, true)) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Rodzaju "%s" nie buduje się fragmentem; podaj kod tekstem.', $kind));
        }
        $name = null;
        $named = [];
        foreach ($arguments as $key => $value) {
            if (is_string($key)) {
                $named[$key] = $value;
            } elseif ($key === 0) {
                $name = $value === null ? null : (string) $value;
            } else {
                throw new \InvalidArgumentException(sprintf('Metoda rodzaju "%s" przyjmuje nazwę i argumenty nazwane.', $kind));
            }
        }
        $fragment = new self($kind, $name);
        foreach ($named as $key => $value) {
            $fragment->attr($key, $value);
        }

        return $fragment;
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function child(string $kind, array $arguments): self
    {
        $child = self::build($kind, $arguments);
        $owner = $this;
        while ($owner !== null && !in_array($kind, self::ACCEPTS[$owner->kind] ?? [], true)) {
            $owner = $owner->parent;
        }
        if ($owner === null) {
            throw new EditError(EditErrorCode::NotApplicable, sprintf('Ani fragment "%s", ani żaden jego przodek nie przyjmuje dziecka rodzaju "%s".', $this->kind, $kind));
        }
        $child->parent = $owner;
        $owner->children[self::defaultRole($kind)][] = $child;

        return $child;
    }

    /**
     * @param list<self|Role|string> $content
     */
    private function insert(array $content, bool $front): self
    {
        if ($content === []) {
            throw new \InvalidArgumentException('append() i prepend() wymagają fragmentu albo tekstu.');
        }
        $role = null;
        $last = $content[count($content) - 1];
        // Napis spoza słownika ról jest kolejnym tekstem (dokument 03, rozdział 13.3).
        if ($last instanceof Role || (count($content) > 1 && is_string($last) && in_array($last, self::schemas()->roles(), true))) {
            $role = Names::of(array_pop($content));
        }
        $items = [];
        $roles = [];
        foreach ($content as $item) {
            if (is_string($item)) {
                $target = $role ?? self::ROLE_BODY;
                if (!in_array($this->kind, self::TEXT_ROLES[$target] ?? [], true)) {
                    throw new EditError(EditErrorCode::NotApplicable, sprintf('Fragment rodzaju "%s" nie przyjmuje tekstu w roli "%s".', $this->kind, $target));
                }
                $items[] = [$target, $item];
                $roles[$target] = true;
                continue;
            }
            $child = $item->snapshot();
            if (!in_array($child->kind, self::ACCEPTS[$this->kind] ?? [], true)) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Fragment rodzaju "%s" nie przyjmuje dziecka rodzaju "%s".', $this->kind, $child->kind));
            }
            $target = self::defaultRole($child->kind);
            if ($role !== null && $role !== $target) {
                throw new EditError(EditErrorCode::NotApplicable, sprintf('Rodzaj "%s" nie ma roli "%s" dla dziecka rodzaju "%s".', $this->kind, $role, $child->kind));
            }
            $child->parent = $this;
            $items[] = [$target, $child];
            $roles[$target] = true;
        }
        if (count($roles) > 1) {
            throw new EditError(EditErrorCode::NotApplicable, 'Jedno wywołanie przyjmuje dzieci o jednej roli; rolę inną niż domyślna podaj w osobnym wywołaniu.');
        }
        foreach ($front ? array_reverse($items) : $items as [$target, $item]) {
            $this->children[$target] ??= [];
            if ($front) {
                array_unshift($this->children[$target], $item);
            } else {
                $this->children[$target][] = $item;
            }
        }

        return $this;
    }

    private function copy(?self $parent): self
    {
        $copy = new self($this->kind, $this->name);
        $copy->flags = $this->flags;
        $copy->attrs = $this->attrs;
        $copy->parent = $parent;
        foreach ($this->children as $role => $list) {
            foreach ($list as $item) {
                $copy->children[$role][] = $item instanceof self ? $item->copy($copy) : $item;
            }
        }

        return $copy;
    }

    private static function schemas(): SchemaSet
    {
        if (self::$schemas === null) {
            $schemas = [];
            foreach (LanguageRegistry::create() as $language) {
                $schemas[] = $language->schema();
            }
            self::$schemas = new SchemaSet(...$schemas);
        }

        return self::$schemas;
    }
}
