"""Parser referencyjny selektorów Octant (docs/02-specyfikacja-dsl.md, rozdziały 3, 4 i 8).

Narzędzie sprawdzające zestaw testów, nie implementacja biblioteki. Zwraca drzewo
selektora w postaci znormalizowanej opisanej w tests/conformance/README.md.

Etapy (dokument 03, rozdział 8.1): 1–2 lekser i parser (błędy `syntax`,
`missing-combinator`), 3 rozwinięcie skrótów, 4 walidacja względem słownika
wspólnego i wtyczki PHP, 5 kompilacja wyrażeń regularnych (`bad-regex`).
Zgłaszany jest pierwszy błąd według kolejności etapów, w etapie według kolumny.
"""

from __future__ import annotations

import datetime
import json
import os
import re
import shutil
import subprocess
import unicodedata

COMBINATORS = ("//", "/", ">", "+", "~")
OPERATORS = ("!=", "^=", "$=", "*=", "~=", "<=", ">=", "=", "<", ">")
WHITESPACE = " \t\n\r"

# Deklaracje pseudoklas (02 §3.6): typy argumentów. "sel" i "rel" = lista selektorów
# (tylko na ostatniej pozycji), "string" = napis w cudzysłowie albo bez, "regex" = r"…",
# "pattern" = glob (w cudzysłowie albo bez) albo r"…", pozostałe = raw-arg typowany.
PSEUDOS = {
    "is": ["sel"], "not": ["sel"], "has": ["rel"], "in": ["sel"],
    "nth": ["int"], "first": [], "last": [], "empty": [], "as": ["string"],
    "contains": ["string"], "matches": ["regex"],
    "line": ["lineno"], "lines": ["range"], "lang": ["lang"], "path": ["pattern"],
    "extends": ["pattern"], "implements": ["pattern"], "uses": ["pattern"],
    "calls": ["pattern"], "arg": ["int", "sel"],
    # Poziom S2 (03 §7.1).
    "subtype-of": ["pattern"], "referenced": [], "unused": [],
}
RAW_TYPES = {"int", "capture", "lineno", "range", "lang", "raw"}

KINDS = set("""
dir file namespace import class interface trait enum enum-case function method closure param
property const variable annotation comment doc type block if elseif else switch case match for
foreach while do try catch finally return throw break continue yield expression-statement call arg
assign binary unary ternary member index cast string int float bool null array array-item line
class-like function-like declaration statement loop control expression literal
""".split())

FLAGS = set("""
hidden executable generated abstract final sealed readonly static partial anonymous async generator
public protected private arrow variadic by-ref optional promoted nullable read write function method
new dynamic nullsafe callable-ref ambiguous-namespace spread named default interpolated doc block line from
""".split())

ROLES = set("""
params returns body extends implements cond then elseifs else init step subject key value arms
catches finally callee receiver args lines doc comments annotations left right type default var items uses
""".split())

# Atrybuty węzła według rodzaju (02 §2.6). `name` ma każdy węzeł z nazwą.
COMMON_ATTRS = {"lines", "line", "text", "lang", "name"}
# `refs` (03 §7.1): liczba odwołań do deklaracji symbolu; mają go rodzaje deklaracji symboli.
_CLASS_LIKE = {"fqn", "namespace", "extends", "implements", "uses", "modifiers", "refs"}
_FUNCTION_LIKE = {"fqn", "visibility", "returns", "params", "modifiers"}
KIND_ATTRS = {
    "dir": {"path", "depth"},
    "file": {"ext", "path", "dir", "depth", "size", "mtime", "ctime", "lang-version", "lang-version-max", "encoding"},
    "namespace": {"fqn"},
    "import": {"fqn", "alias"},
    "class": _CLASS_LIKE, "interface": _CLASS_LIKE, "trait": _CLASS_LIKE, "enum": _CLASS_LIKE | {"type"},
    "class-like": _CLASS_LIKE,
    "function": _FUNCTION_LIKE | {"refs"}, "method": _FUNCTION_LIKE | {"refs"}, "closure": _FUNCTION_LIKE,
    "function-like": _FUNCTION_LIKE,
    "param": {"type", "default", "index"},
    "property": {"type", "visibility", "default", "modifiers", "refs"},
    "const": {"type", "visibility", "value", "modifiers", "refs"},
    "enum-case": {"value", "refs"},
    "call": {"args", "fqn", "class"},
    "arg": {"index"},
    "string": {"value"}, "int": {"value"}, "float": {"value"}, "bool": {"value"}, "null": {"value"},
    "array": {"value"}, "literal": {"value"},
    "binary": {"op"}, "unary": {"op"}, "assign": {"op"},
}
PARENT_KINDS = {
    "declaration": ["class-like", "function-like", "namespace", "import", "property", "const", "enum-case",
                    "param"],
    "statement": ["if", "switch", "loop", "try", "return", "break", "continue", "block",
                  "expression-statement", "declaration"],
    "loop": ["for", "foreach", "while", "do"],
    "control": ["if", "switch", "match", "loop", "try"],
    "expression": ["call", "assign", "binary", "unary", "ternary", "match", "variable", "member", "index",
                   "literal", "cast", "closure", "throw", "yield"],
}
ATTRS = set(COMMON_ATTRS).union(*KIND_ATTRS.values())
ATTR_TYPES = {
    "lines": "number", "line": "number", "depth": "number", "params": "number", "index": "number",
    "args": "number", "refs": "number", "size": "size", "mtime": "date", "ctime": "date",
    "lang-version": "version", "lang-version-max": "version",
}
RESERVED_CAPTURES = {"self", "name"}
LOADED_PREFIXES = {"php"}
# Rodzaje swoiste wtyczki PHP (03 §10.3); w selektorze bez przedrostka języka (02 §2.5).
PHP_KINDS = set("""
declare trait-use global static-var echo include heredoc exit isset empty inline-html unset
use-group property-group const-group
""".split())
_php_native: set | None = None
_php_native_tried = False


def php_native_kind(local: str):
    """True/False: czy `local` jest wynikiem getType() klasy php-parser; None = nie sprawdzono."""
    global _php_native, _php_native_tried
    if not _php_native_tried:
        _php_native_tried = True
        autoload = os.environ.get("OCTANT_PHP_PARSER_AUTOLOAD", "")
        if autoload and shutil.which("php"):
            code = ('require $argv[1]; $d = dirname((new ReflectionClass("PhpParser\\\\NodeAbstract"))->getFileName());'
                    '$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$d/Node"));'
                    'foreach ($it as $f) { if (substr($f, -4) !== ".php") continue;'
                    '$c = "PhpParser\\\\Node\\\\" . str_replace("/", "\\\\", substr($f, strlen("$d/Node/"), -4));'
                    'if (!class_exists($c)) continue; $r = new ReflectionClass($c); if ($r->isAbstract()) continue;'
                    'echo $r->newInstanceWithoutConstructor()->getType(), "\\n"; }')
            proc = subprocess.run(["php", "-r", code, "--", autoload], capture_output=True, text=True)
            if proc.returncode == 0 and proc.stdout.strip():
                _php_native = set(proc.stdout.split())
    if _php_native is None:
        return None
    return local in _php_native


class SelectorError(Exception):
    def __init__(self, code: str, column: int, message: str):
        super().__init__(f"{code} (kolumna {column}): {message}")
        self.code = code
        self.column = column
        self.message = message


def _is_letter(ch: str) -> bool:
    return ch == "_" or (ch != "" and unicodedata.category(ch).startswith("L"))


def _is_digit(ch: str) -> bool:
    return ch != "" and "0" <= ch <= "9"


def _is_mark(ch: str) -> bool:
    return ch != "" and unicodedata.category(ch) in ("Mn", "Mc")


def _is_ident_char(ch: str) -> bool:
    return _is_letter(ch) or _is_digit(ch) or ch == "-" or _is_mark(ch)


def _is_bare_char(ch: str) -> bool:
    return _is_letter(ch) or _is_digit(ch) or _is_mark(ch) or ch in ("-", "\\", "*", "?")


# 02 §4: bare = bare-char , { bare-char } — znak Mn/Mc jest dozwolony także na początku.
_is_bare_start = _is_bare_char


def _is_var_char(ch: str) -> bool:
    return _is_letter(ch) or _is_digit(ch) or ch in ("*", "?")


def _is_ident(text: str) -> bool:
    return text != "" and _is_letter(text[0]) and all(_is_ident_char(c) for c in text)


def unescape(text: str) -> str:
    """Sekwencja dwóch znaków ukośnika wstecznego oznacza jeden (02 §3.3)."""
    return text.replace("\\\\", "\\")


def attrs_of_kind(kind: str):
    """Zbiór atrybutów rodzaju albo None, gdy rodzaju nie da się sprawdzić (`*`, rodzaj wtyczki)."""
    if kind == "*" or "|" in kind:
        return None
    if kind in PARENT_KINDS:
        result = set(COMMON_ATTRS)
        for child in PARENT_KINDS[kind]:
            result |= attrs_of_kind(child)
        return result
    return COMMON_ATTRS | KIND_ATTRS.get(kind, set())


def pseudo_decl(spec):
    """Deklaracja z pola `pseudos` przypadku: lista typów albo {args: [...], optional: n}."""
    if isinstance(spec, dict):
        return list(spec.get("args", [])), int(spec.get("optional", 0))
    return list(spec or []), 0


class Parser:
    def __init__(self, text: str, extra_pseudos=None, aliases=None):
        self.t = text
        self.i = 0
        self.pseudos = {name: (types, 0) for name, types in PSEUDOS.items()}
        for name, spec in (extra_pseudos or {}).items():
            self.pseudos[name] = pseudo_decl(spec)
        for name in (aliases or {}):
            self.pseudos[name] = ([], 0)

    # --- pomocnicze -------------------------------------------------------
    def peek(self, n: int = 1) -> str:
        return self.t[self.i:self.i + n]

    def eof(self) -> bool:
        return self.i >= len(self.t)

    def ws(self) -> bool:
        start = self.i
        while not self.eof() and self.t[self.i] in WHITESPACE:
            self.i += 1
        return self.i > start

    def err(self, code: str, message: str, at: int | None = None):
        raise SelectorError(code, (self.i if at is None else at) + 1, message)

    def expect(self, s: str) -> None:
        if self.peek(len(s)) != s:
            self.err("syntax", f"oczekiwano {s!r}")
        self.i += len(s)

    def read_while(self, pred) -> str:
        start = self.i
        while not self.eof() and pred(self.t[self.i]):
            self.i += 1
        return self.t[start:self.i]

    def at_string(self) -> bool:
        return self.peek() in ('"', "'")

    def at_regex(self) -> bool:
        return self.peek() == "r" and self.peek(2)[1:] in ('"', "'")

    def read_string(self, verbatim: bool = False) -> str:
        """Napis; `\\\\` oznacza jeden znak `\\` (02 §3.3), poza treścią wyrażenia regularnego."""
        quote = self.peek()
        start = self.i
        self.i += 1
        end = self.t.find(quote, self.i)
        if end < 0:
            self.err("syntax", "niezamknięty napis", start)
        value = self.t[self.i:end]
        self.i = end + 1
        return value if verbatim else unescape(value)

    def read_regex(self) -> dict:
        start = self.i
        self.i += 1  # r
        body = self.read_string(True)
        flags = self.read_while(lambda c: c in "isux")
        if _is_letter(self.peek()) or _is_digit(self.peek()):
            self.err("syntax", f"znak {self.peek()!r} bezpośrednio po flagach wyrażenia regularnego")
        return {"regex": body, "flags": "".join(sorted(set(flags))), "_pos": start}

    def read_ident(self) -> str:
        start = self.i
        if not _is_letter(self.peek()):
            self.err("syntax", "oczekiwano identyfikatora")
        self.read_while(_is_ident_char)
        return self.t[start:self.i]

    def read_bare(self) -> str:
        if not _is_bare_start(self.peek()):
            return ""
        return unescape(self.read_while(_is_bare_char))

    # --- gramatyka --------------------------------------------------------
    def selector_list(self, mode: str, closing: str | None):
        """mode: 'top' | 'rel' (:has) | 'sel' (:is, :not, :in, :arg)."""
        result = []
        while True:
            result.append(self.complex(mode, closing))
            self.ws()
            if self.peek() == ",":
                self.i += 1
                continue
            break
        return result

    def combinator(self) -> str | None:
        for c in COMBINATORS:
            if self.peek(len(c)) == c:
                self.i += len(c)
                return c
        return None

    def complex(self, mode: str, closing: str | None):
        self.ws()
        at = self.i
        comb = self.combinator()
        explicit = comb is not None
        if explicit and mode == "sel":
            self.err("syntax", "kombinator na początku argumentu :is(), :not(), :in(), :arg()", at)
        if comb is None:
            comb = None if mode == "sel" else "//"
        steps = []
        while True:
            self.ws()
            step = self.step()
            step["comb"] = comb
            step["_explicit"] = explicit if not steps else True
            steps.append(step)
            had_ws = self.ws()
            if self.eof() or self.peek() == "," or (closing and self.peek() == closing):
                break
            comb = self.combinator()
            if comb is None:
                ch = self.peek()
                starts_step = _is_bare_start(ch) or ch in ('$', '"', "'", '#', '.', '@', '[', ':')
                if had_ws and starts_step:
                    self.err("missing-combinator", "brak kombinatora między krokami")
                self.err("syntax", f"nieoczekiwany znak {ch!r}")
        return steps

    def step(self) -> dict:
        step = {"comb": None, "kind": "*", "names": [], "flags": [], "roles": [], "attrs": [], "pseudos": [],
                "_pos": self.i, "_flag_pos": [], "_role_pos": []}
        start = self.i
        ch = self.peek()
        has_head = False
        if self.at_regex():
            self.err("syntax", "wyrażenie regularne nie może zaczynać kroku; użyj #r\"…\"")
        if self.at_string():
            value = self.read_string()
            if self.peek(2) == "()":
                self.i += 2
                step["kind"] = "call"
                step["flags"].append("function")
                step["_flag_pos"].append(start)
                step["names"].append({"glob": value})
            else:
                step["kind"] = "file"
                step["pseudos"].append({"name": "path", "args": [{"glob": value}], "_pos": start,
                                        "_parens": True})
            has_head = True
        elif ch == "$":
            self.i += 1
            name = self.read_while(_is_var_char)
            if not name:
                self.err("syntax", "oczekiwano nazwy zmiennej po $")
            step["kind"] = "variable"
            step["names"].append({"glob": name})
            has_head = True
        elif _is_bare_start(ch):
            word = self.read_bare()
            if self.peek(2) == "()":
                self.i += 2
                step["kind"] = "call"
                step["flags"].append("function")
                step["_flag_pos"].append(start)
                step["names"].append({"glob": word})
            elif word == "*":
                step["kind"] = "*"
            else:
                if not _is_ident(word):
                    self.err("syntax", f"niepoprawny rodzaj {word!r}", start)
                kind = word
                if self.peek() == "|":
                    self.i += 1
                    kind = word + "|" + self.read_ident()
                step["kind"] = kind
            has_head = True

        count = 0
        while True:
            ch = self.peek()
            if ch == "#":
                self.i += 1
                if self.at_regex():
                    step["names"].append(self.read_regex())
                elif self.at_string():
                    step["names"].append({"glob": self.read_string()})
                else:
                    name = self.read_bare()
                    if not name:
                        self.err("syntax", "oczekiwano wzorca nazwy po #")
                    step["names"].append({"glob": name})
            elif ch == ".":
                self.i += 1
                step["_flag_pos"].append(self.i)
                step["flags"].append(self.read_ident())
            elif ch == "@":
                self.i += 1
                step["_role_pos"].append(self.i)
                step["roles"].append(self.read_ident())
            elif ch == "[":
                self.i += 1
                step["attrs"].append(self.attr())
            elif ch == ":":
                self.i += 1
                step["pseudos"].append(self.pseudo())
            else:
                break
            count += 1
        if not has_head and count == 0:
            self.err("syntax", "oczekiwano kroku", start)
        return step

    def attr(self) -> dict:
        self.ws()
        at = self.i
        key = self.read_ident()
        self.ws()
        if self.peek() == "]":
            self.i += 1
            return {"key": key, "_pos": at}
        op = None
        for o in OPERATORS:
            if self.peek(len(o)) == o:
                op = o
                self.i += len(o)
                break
        if op is None:
            self.err("syntax", "oczekiwano operatora albo ]")
        self.ws()
        if self.at_regex():
            value = self.read_regex()
        elif self.at_string():
            value = {"string": self.read_string()}
        else:
            raw = unescape(self.read_while(lambda c: c not in ("]", '"', "'") and c not in WHITESPACE))
            if raw == "":
                self.err("syntax", "oczekiwano wartości")
            value = {"raw": raw}
        self.ws()
        self.expect("]")
        return {"key": key, "op": op, "value": value, "_pos": at}

    def pseudo(self) -> dict:
        at = self.i - 1
        name = self.read_ident()
        types, _optional = self.pseudos.get(name, (None, 0))
        if self.peek() != "(":
            return {"name": name, "args": [], "_pos": at, "_parens": False}
        self.i += 1
        args = []
        n = 0
        while True:
            self.ws()
            typ = types[n] if types is not None and n < len(types) else "raw"
            if typ in ("sel", "rel"):
                args.append({"selectors": self.selector_list(typ, ")"), "_mode": typ})
                self.ws()
                break
            args.append(self.simple_arg(typ))
            n += 1
            self.ws()
            if self.peek() == ",":
                self.i += 1
                continue
            break
        self.expect(")")
        return {"name": name, "args": args, "_pos": at, "_parens": True}

    def simple_arg(self, typ: str) -> dict:
        """Argument według gramatyki: string | regex | raw-arg. Zgodność z deklaracją sprawdza walidacja."""
        if self.at_regex():
            return self.read_regex()
        if self.at_string():
            value = self.read_string()
            return {"glob": value} if typ == "pattern" else {"string": value}
        raw = unescape(self.read_while(lambda c: c not in (")", ",", '"', "'") and c not in WHITESPACE))
        if raw == "":
            self.err("syntax", "oczekiwano argumentu")
        if typ == "pattern":
            return {"glob": raw}
        if typ == "string":
            return {"string": raw}
        return {"raw": raw}


# --- etap 3: rozwinięcie skrótów ---------------------------------------------

def expand(tree):
    for complex_ in tree:
        for step in complex_:
            out = []
            for p in step["pseudos"]:
                for a in p["args"]:
                    if "selectors" in a:
                        expand(a["selectors"])
                if p["name"] == "first" and not p["args"]:
                    p = dict(p, name="nth", args=[{"raw": "1"}])
                elif p["name"] == "last" and not p["args"]:
                    p = dict(p, name="nth", args=[{"raw": "-1"}])
                elif p["name"] == "calls" and len(p["args"]) == 1 and "selectors" not in p["args"][0]:
                    inner = {"comb": "/", "kind": "call", "names": [p["args"][0]], "flags": [], "roles": [],
                             "attrs": [], "pseudos": []}
                    p = dict(p, name="has", args=[{"selectors": [[inner]], "_mode": "rel"}])
                out.append(p)
            step["pseudos"] = out
    return tree


# --- etap 4: walidacja ---------------------------------------------------------

def _valid_number(text: str) -> bool:
    return re.fullmatch(r"-?\d+(\.\d+)?", text) is not None


def _valid_date(text: str) -> bool:
    if re.fullmatch(r"-\d+[dhm]", text):
        return True
    m = re.fullmatch(r"(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}):(\d{2}))?(Z|[+-]\d{2}:\d{2})?", text)
    if not m or (m.group(7) and not m.group(4)):
        return False
    try:
        datetime.datetime(int(m.group(1)), int(m.group(2)), int(m.group(3)),
                          int(m.group(4) or 0), int(m.group(5) or 0), int(m.group(6) or 0))
    except ValueError:
        return False
    return True


VALUE_CHECKS = {
    "number": _valid_number,
    "size": lambda t: re.fullmatch(r"\d+(\.\d+)?[kKmMgG]?", t) is not None,
    "date": _valid_date,
    "version": lambda t: re.fullmatch(r"\d+(\.\d+)*", t) is not None,
}


def _check_raw_arg(typ: str, text: str):
    """Zwraca kod błędu albo None."""
    if typ == "int":
        if not re.fullmatch(r"-?\d+", text):
            return "bad-argument"
        return "nth-zero" if int(text) == 0 else None
    if typ == "capture":
        return None if _is_ident(text) and text not in RESERVED_CAPTURES else "bad-argument"
    if typ == "lineno":
        return None if re.fullmatch(r"\d+", text) and int(text) > 0 else "bad-argument"
    if typ == "range":
        m = re.fullmatch(r"(\d+)?(\.\.)?(\d+)?", text)
        if not m or (m.group(1) is None and m.group(3) is None) or (m.group(2) is None and m.group(3)):
            return "bad-argument"
        if m.group(1) and m.group(3) and int(m.group(1)) > int(m.group(3)):
            return "bad-argument"
        return None
    if typ == "lang":
        ok = re.fullmatch(r"[a-z][a-z0-9-]*((!=|<=|>=|=|<|>)\d+(\.\d+)*)?", text)
        return None if ok else "bad-argument"
    return None


class Validator:
    def __init__(self, pseudos: dict, aliases: dict | None):
        self.pseudos = pseudos
        self.aliases = aliases or {}
        self.errors: list[tuple[int, str, str]] = []
        self.regexes: list[dict] = []

    def add(self, pos: int, code: str, message: str) -> None:
        self.errors.append((pos + 1, code, message))

    def value(self, v: dict) -> None:
        if "regex" in v:
            self.regexes.append(v)

    def selectors(self, tree, mode: str, owner_kind: str | None, nested: bool) -> None:
        for steps in tree:
            prev = None
            for n, step in enumerate(steps):
                self.step(step, nested)
                if step["kind"] == "line":
                    if n == 0 and mode == "rel":
                        ok = owner_kind == "file" and step["comb"] in ("/", "//")
                    elif n == 0:
                        ok = step["comb"] in (None, "/", "//")
                    else:
                        ok = prev["kind"] == "file" and step["comb"] in ("/", "//")
                    if not ok:
                        self.add(step["_pos"], "line-relation",
                                 "rodzaj line jest dostępny tylko przez file/line albo file//line")
                prev = step

    def step(self, step: dict, nested: bool) -> None:
        kind = step["kind"]
        if "|" in kind:
            prefix, local = kind.split("|", 1)
            if prefix not in LOADED_PREFIXES:
                self.add(step["_pos"], "unknown-kind", f"rodzaj wtyczki niezaładowanej {kind!r}")
            elif local in PHP_KINDS or php_native_kind(local) is False:
                # Przedrostek języka jest tylko dla rodzajów natywnych parsera (02 §2.5).
                self.add(step["_pos"], "unknown-kind", f"nieznany rodzaj natywny PHP {kind!r}")
        elif kind != "*" and kind not in KINDS and kind not in PHP_KINDS:
            self.add(step["_pos"], "unknown-kind", f"nieznany rodzaj {kind!r}")
        for v in step["names"]:
            self.value(v)
        for flag, pos in zip(step["flags"], step["_flag_pos"]):
            if flag not in FLAGS:
                self.add(pos, "unknown-flag", f"nieznana flaga {flag!r}")
        for role, pos in zip(step["roles"], step["_role_pos"]):
            if role not in ROLES:
                self.add(pos, "unknown-role", f"nieznana rola {role!r}")
        allowed = attrs_of_kind(kind) if (kind in KINDS or kind == "*") else None
        for a in step["attrs"]:
            key = a["key"]
            if key not in ATTRS:
                self.add(a["_pos"], "unknown-attr", f"nieznany atrybut {key!r}")
                continue
            if allowed is not None and key not in allowed:
                self.add(a["_pos"], "attr-not-on-kind", f"rodzaj {kind!r} nie ma atrybutu {key!r}")
                continue
            if "value" in a:
                v = a["value"]
                self.value(v)
                check = VALUE_CHECKS.get(ATTR_TYPES.get(key, ""))
                text = v.get("raw", v.get("string"))
                if check and text is not None and not check(text):
                    self.add(a["_pos"], "bad-value", f"wartości {text!r} nie da się odczytać w typie atrybutu {key!r}")
        for p in step["pseudos"]:
            self.pseudo(p, kind, nested)

    def pseudo(self, p: dict, owner_kind: str, nested: bool) -> None:
        name, args, pos = p["name"], p["args"], p["_pos"]
        if name not in self.pseudos:
            self.add(pos, "unknown-pseudo", f"nieznana pseudoklasa :{name}")
            return
        types, optional = self.pseudos[name]
        if not (len(types) - optional <= len(args) <= len(types)):
            self.add(pos, "bad-argument", f":{name} przyjmuje {len(types)} argumentów, podano {len(args)}")
            return
        if name == "as" and nested:
            self.add(pos, "as-nested", ":as() wewnątrz :has(), :not(), :is(), :in(), :arg()")
            return
        if name == "as" and args and args[0].get("string") in RESERVED_CAPTURES:
            self.add(pos, "bad-argument", "nazwy self i name są zastrzeżone")
            return
        for typ, a in zip(types, args):
            if typ in ("sel", "rel"):
                if "selectors" not in a:
                    self.add(pos, "bad-argument", f":{name} wymaga listy selektorów")
                    return
                self.selectors(a["selectors"], typ, owner_kind, True)
                continue
            self.value(a)
            if typ == "string":
                ok = "string" in a
            elif typ == "regex":
                ok = "regex" in a
            elif typ == "pattern":
                ok = "glob" in a or "regex" in a
            else:
                ok = "raw" in a
            if not ok:
                self.add(pos, "bad-argument", f"argument :{name} niezgodny z deklaracją ({typ})")
                return
            if "raw" in a:
                code = _check_raw_arg(typ, a["raw"])
                if code:
                    self.add(pos, code, f"argument {a['raw']!r} pseudoklasy :{name}")
                    return


_regex_cache: dict[tuple[str, str], bool | None] = {}
regex_unverified = 0


def regex_compiles(body: str, flags: str) -> bool | None:
    """Kompilacja w PCRE przez PHP. None = nie sprawdzono (brak polecenia php)."""
    global regex_unverified
    key = (body, flags)
    if key not in _regex_cache:
        if shutil.which("php") is None:
            _regex_cache[key] = None
        else:
            code = ('$p = "~" . str_replace("~", "\\\\~", $argv[1]) . "~" . $argv[2];'
                    'exit(@preg_match($p, "") === false ? 1 : 0);')
            proc = subprocess.run(["php", "-r", code, "--", body, flags], capture_output=True)
            _regex_cache[key] = proc.returncode == 0
    if _regex_cache[key] is None:
        regex_unverified += 1
    return _regex_cache[key]


def parse_raw(text: str, mode: str = "top", strict_schema: bool = True, extra_pseudos=None, aliases=None,
              nested: bool = False):
    """Drzewo przed normalizacją (z pozycjami i znacznikiem jawnego kombinatora)."""
    p = Parser(text, extra_pseudos, aliases)
    tree = p.selector_list(mode, None)
    p.ws()
    if not p.eof():
        p.err("syntax", f"nieoczekiwany znak {p.peek()!r}")
    for body in (aliases or {}).values():
        parse_raw(body, "sel", strict_schema, extra_pseudos, None, True)
    if strict_schema:
        v = Validator(p.pseudos, aliases)
        v.selectors(tree, mode, None, nested)
        if v.errors:
            col, code, message = min(v.errors, key=lambda e: e[0])
            raise SelectorError(code, col, message)
        bad = [r for r in v.regexes if regex_compiles(r["regex"], r["flags"]) is False]
        if bad:
            first = min(bad, key=lambda r: r.get("_pos", 0))
            raise SelectorError("bad-regex", first.get("_pos", 0) + 1, f"wyrażenie {first['regex']!r} nie kompiluje się")
    return expand(tree)


def parse(text: str, strict_schema: bool = True, extra_pseudos=None, aliases=None):
    return normalize(parse_raw(text, "top", strict_schema, extra_pseudos, aliases))


def normalize(tree):
    """Uzupełnia pola domyślne, usuwa powtórzenia i sortuje kwalifikatory; kolejność kroków zostaje."""
    out = []
    for complex_ in tree:
        steps = []
        for step in complex_:
            steps.append({
                "comb": step.get("comb", "//"),
                "kind": step.get("kind", "*"),
                "names": _uniq(_norm_value(v) for v in step.get("names", [])),
                "flags": sorted(set(step.get("flags", []))),
                "roles": sorted(set(step.get("roles", []))),
                "attrs": _uniq(_norm_attr(a) for a in step.get("attrs", [])),
                "pseudos": _uniq(_norm_pseudo(p) for p in step.get("pseudos", [])),
            })
        out.append(steps)
    return out


def _key(v) -> str:
    return json.dumps(v, sort_keys=True, ensure_ascii=False)


def _uniq(items):
    return [json.loads(k) for k in sorted({_key(v) for v in items})]


def _norm_value(v):
    if "regex" in v:
        return {"regex": v["regex"], "flags": "".join(sorted(set(v.get("flags", ""))))}
    return {k: val for k, val in v.items() if not k.startswith("_")}


def _norm_attr(a):
    r = {"key": a["key"]}
    if "op" in a:
        r["op"] = a["op"]
        r["value"] = _norm_value(a["value"])
    return r


def _norm_pseudo(p):
    args = []
    for a in p.get("args", []):
        if "selectors" in a:
            args.append({"selectors": normalize_nested(a["selectors"])})
        else:
            args.append(_norm_value(a))
    return {"name": p["name"], "args": args}


def normalize_nested(tree):
    return normalize([[dict(s, comb=s.get("comb", None)) for s in c] for c in tree])


if __name__ == "__main__":
    import sys
    for arg in sys.argv[1:]:
        try:
            print(json.dumps(parse(arg), ensure_ascii=False, indent=1))
        except SelectorError as e:
            print("BŁĄD:", e)
