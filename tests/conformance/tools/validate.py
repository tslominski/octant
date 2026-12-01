#!/usr/bin/env python3
"""Sprawdza spójność zestawu testów zgodności Octant. Format: ../README.md.

Użycie:  OCTANT_PHP_PARSER_AUTOLOAD=/ścieżka/vendor/autoload.php python3 tools/validate.py [plik.yaml ...]

Sprawdza: budowę plików YAML, unikalność identyfikatorów, składnię selektorów (tools/selector.py),
drzewa i równoważności w syntax/, położenie i tekst oczekiwanych dopasowań względem plików źródłowych
oraz względem węzłów nikic/php-parser 5.x, poprawność składni plików PHP przed zmianą i po zmianie.
Nie wykonuje selektorów: zgodność oczekiwanych wyników ze specyfikacją sprawdza dopiero implementacja.
"""

from __future__ import annotations

import fnmatch
import json
import os
import re
import subprocess
import sys
from pathlib import Path

import yaml

sys.path.insert(0, str(Path(__file__).parent))
import selector as sel  # noqa: E402

ROOT = Path(__file__).resolve().parent.parent
DEFAULT_PHP = "8.3"

TOOL_CHECKED_ERRORS = {"syntax", "missing-combinator", "nth-zero", "as-nested", "line-relation",
                       "unknown-kind", "unknown-flag", "unknown-attr", "unknown-role", "unknown-pseudo",
                       "attr-not-on-kind", "bad-value", "bad-argument", "bad-regex"}
# Kody zależne od obszaru roboczego: narzędzie sprawdza tylko, że selektor poza tym jest poprawny.
OTHER_ERRORS = {"flag-not-in-language", "kind-not-in-version"}
EDIT_ERRORS = {"edit-conflict", "mutate-conflict", "syntax-after-edit", "version", "file-changed",
               "not-applicable", "stale-node", "bad-template", "symbol-exists"}
DIRECTIVES = {"rename", "attr", "addFlag", "removeFlag", "toggleFlag", "replaceWith", "remove", "before",
              "after", "prepend", "append", "wrap", "unwrap", "text", "addImport"}


def add_import_ok(arg) -> bool:
    """Argument dyrektywy addImport: nazwa pełna albo mapa {fqn, alias} (03 §4.1)."""
    if isinstance(arg, str):
        return arg != ""
    return (isinstance(arg, dict) and isinstance(arg.get("fqn"), str) and arg["fqn"] != ""
            and set(arg) <= {"fqn", "alias"} and isinstance(arg.get("alias", ""), str))

STMT = "Stmt\\"
KIND_CLASSES = {
    "class": ["Stmt\\Class_"], "interface": ["Stmt\\Interface_"], "trait": ["Stmt\\Trait_"],
    "enum": ["Stmt\\Enum_"], "enum-case": ["Stmt\\EnumCase"], "function": ["Stmt\\Function_"],
    "method": ["Stmt\\ClassMethod"], "closure": ["Expr\\Closure", "Expr\\ArrowFunction"],
    "param": ["Param"], "property": ["PropertyItem"], "const": ["Const_"], "import": ["UseItem"],
    "namespace": ["Stmt\\Namespace_"], "annotation": ["Attribute"], "variable": ["Expr\\Variable"],
    "call": ["Expr\\FuncCall", "Expr\\MethodCall", "Expr\\NullsafeMethodCall", "Expr\\StaticCall", "Expr\\New_"],
    "arg": ["Arg"], "if": ["Stmt\\If_"], "elseif": ["Stmt\\ElseIf_"], "else": ["Stmt\\Else_"],
    "switch": ["Stmt\\Switch_"], "match": ["Expr\\Match_"], "case": ["Stmt\\Case_", "MatchArm"],
    "for": ["Stmt\\For_"], "foreach": ["Stmt\\Foreach_"], "while": ["Stmt\\While_"], "do": ["Stmt\\Do_"],
    "try": ["Stmt\\TryCatch"], "catch": ["Stmt\\Catch_"], "finally": ["Stmt\\Finally_"],
    "return": ["Stmt\\Return_"], "throw": ["Expr\\Throw_"], "break": ["Stmt\\Break_"],
    "continue": ["Stmt\\Continue_"], "yield": ["Expr\\Yield_", "Expr\\YieldFrom"],
    "assign": ["Expr\\Assign", "Expr\\AssignOp\\*", "Expr\\AssignRef"], "binary": ["Expr\\BinaryOp\\*"],
    "unary": ["Expr\\UnaryMinus", "Expr\\UnaryPlus", "Expr\\BooleanNot", "Expr\\BitwiseNot", "Expr\\PreInc",
              "Expr\\PreDec", "Expr\\PostInc", "Expr\\PostDec", "Expr\\ErrorSuppress"],
    "ternary": ["Expr\\Ternary"],
    "member": ["Expr\\PropertyFetch", "Expr\\NullsafePropertyFetch", "Expr\\StaticPropertyFetch"],
    "index": ["Expr\\ArrayDimFetch"], "cast": ["Expr\\Cast\\*"],
    "string": ["Scalar\\String_", "Scalar\\InterpolatedString"], "int": ["Scalar\\Int_"],
    "float": ["Scalar\\Float_"], "array": ["Expr\\Array_"], "bool": ["Expr\\ConstFetch"],
    "null": ["Expr\\ConstFetch"], "block": ["Stmt\\Block"], "expression-statement": ["Stmt\\Expression"],
    "array-item": ["ArrayItem"],
    "type": ["Identifier", "Name", "Name\\*", "NullableType", "UnionType", "IntersectionType"],
    "comment": ["@Comment", "@Doc"], "doc": ["@Doc"],
    "statement": ["Stmt\\*"], "expression": ["Expr\\*", "Scalar\\*"], "*": ["*"],
    "declare": ["Stmt\\Declare_"], "trait-use": ["Stmt\\TraitUse"], "global": ["Stmt\\Global_"],
    "static-var": ["Stmt\\Static_"], "echo": ["Stmt\\Echo_"], "include": ["Expr\\Include_"],
    "heredoc": ["Scalar\\String_", "Scalar\\InterpolatedString"], "exit": ["Expr\\Exit_"],
    "isset": ["Expr\\Isset_"], "empty": ["Expr\\Empty_"], "inline-html": ["Stmt\\InlineHTML"],
    "use-group": ["Stmt\\Use_", "Stmt\\GroupUse"], "property-group": ["Stmt\\Property"],
    "const-group": ["Stmt\\ClassConst", "Stmt\\Const_"],
}
for _name, _members in {
    "class-like": ["class", "interface", "trait", "enum"],
    "function-like": ["function", "method", "closure"],
    "loop": ["for", "foreach", "while", "do"],
    "control": ["if", "switch", "match", "for", "foreach", "while", "do", "try"],
    "literal": ["string", "int", "float", "bool", "null", "array"],
    "declaration": ["class", "interface", "trait", "enum", "function", "method", "closure", "namespace",
                    "import", "property", "const", "enum-case", "param"],
}.items():
    KIND_CLASSES[_name] = sorted({c for m in _members for c in KIND_CLASSES[m]})

errors: list[str] = []
notes: list[str] = []
stats = {"files": 0, "cases": 0, "selectors": 0, "hits": 0, "hits_parser_checked": 0,
         "hits_anchor_only": 0, "php_sources": 0, "errors_unverified": 0}
php_jobs: dict[str, dict] = {}
php_checks: list = []
seen_ids: dict[str, str] = {}


def fail(where: str, msg: str) -> None:
    errors.append(f"{where}: {msg}")


def parse_selector(where: str, text, extra=None, aliases=None, unvalidated: bool = False):
    """unvalidated: zestawy parse i equivalence porównują drzewo po etapach 1–3 (bez walidacji).
    Narzędzie mimo to uruchamia walidację i dopuszcza tylko rodzaj wtyczki niezaładowanej."""
    stats["selectors"] += 1
    if not isinstance(text, str):
        fail(where, f"selektor nie jest napisem: {text!r}")
        return None
    try:
        return sel.parse(text, extra_pseudos=extra, aliases=aliases)
    except sel.SelectorError as e:
        if unvalidated and e.code == "unknown-kind" and "wtyczki niezaładowanej" in e.message:
            try:
                return sel.parse(text, strict_schema=False, extra_pseudos=extra, aliases=aliases)
            except sel.SelectorError as e2:
                e = e2
        fail(where, f"selektor {text!r}: {e}")
        return None


def php_version_for(ws: dict, path: str) -> str:
    for o in ws.get("overrides", []) or []:
        if fnmatch.fnmatch(path, o["paths"]) and "php" in o:
            return str(o["php"])
    return str((ws.get("languages") or {}).get("php", DEFAULT_PHP))


def load_workspace(where: str, ws) -> dict[str, bytes] | None:
    """Zwraca mapę ścieżka → treść."""
    if not isinstance(ws, dict):
        fail(where, "brak sekcji workspace")
        return None
    files: dict[str, bytes] = {}
    if "root" in ws:
        base = ROOT / "fixtures" / ws["root"]
        if not base.is_dir():
            fail(where, f"brak katalogu fixtures/{ws['root']}")
            return None
        for p in sorted(base.rglob("*")):
            if p.is_file():
                files[p.relative_to(base).as_posix()] = p.read_bytes()
    for path, content in (ws.get("files") or {}).items():
        if not isinstance(content, str):
            fail(where, f"treść pliku {path} nie jest napisem")
            continue
        data = content
        if ws.get("eol") == "crlf":
            data = data.replace("\r\n", "\n").replace("\n", "\r\n")
        raw = data.encode("utf-8")
        if ws.get("bom"):
            raw = b"\xef\xbb\xbf" + raw
        files[path] = raw
    if not files:
        fail(where, "obszar roboczy bez plików")
    return files


def queue_php(where: str, ws: dict, files: dict[str, bytes], allow_errors=()) -> None:
    for path, raw in files.items():
        if not path.endswith(".php"):
            continue
        key = f"{where}::{path}"
        code = raw.decode("utf-8", errors="replace")
        php_jobs[key] = {"id": key, "version": php_version_for(ws, path), "code": code,
                         "allow_errors": path in allow_errors or any(fnmatch.fnmatch(path, g) for g in allow_errors)}
        stats["php_sources"] += 1


def class_matches(cls: str, patterns) -> bool:
    return any(fnmatch.fnmatchcase(cls, p) for p in patterns)


def kind_patterns(kind: str):
    if kind in KIND_CLASSES:
        return KIND_CLASSES[kind]
    if kind.startswith("php|") and kind[4:5].isupper():
        return [kind[4:].replace("_", "\\", 1) if "_" in kind[4:] else kind[4:]]
    return None


def check_hit(where: str, ws: dict, files: dict[str, bytes], hit: dict) -> None:
    stats["hits"] += 1
    kind = hit.get("kind")
    if kind == "dir":
        d = hit.get("dir")
        if d is None or not any(f.startswith(d.rstrip("/") + "/") for f in files):
            fail(where, f"katalog {d!r} nie istnieje w obszarze roboczym")
        return
    path = hit.get("file")
    if path not in files:
        fail(where, f"plik {path!r} nie istnieje w obszarze roboczym")
        return
    if kind == "file":
        return
    if kind is None or "line" not in hit:
        fail(where, f"dopasowanie bez kind albo line: {hit}")
        return
    if ("text" in hit) == ("head" in hit):
        fail(where, f"dopasowanie musi mieć dokładnie jedno z pól text, head: {hit}")
        return
    text = files[path].decode("utf-8", errors="replace")
    lines = text.split("\n")
    line = hit["line"]
    if not (1 <= line <= len(lines)):
        fail(where, f"{path}:{line} poza plikiem ({len(lines)} linii)")
        return
    expected = hit.get("text", hit.get("head"))
    first = expected.split("\n")[0]
    src_line = lines[line - 1].rstrip("\r")
    if kind == "line":
        if "text" not in hit or hit["text"] != src_line:
            fail(where, f"{path}:{line} linia ma treść {src_line!r}, oczekiwano {hit.get('text')!r}")
        return
    col = hit.get("col")
    if col is not None:
        if src_line.encode("utf-8")[col - 1:].decode("utf-8", errors="replace")[:len(first)] != first:
            fail(where, f"{path}:{line}:{col} nie zaczyna się od {first!r}")
            return
    elif first not in src_line:
        fail(where, f"{path}:{line} nie zawiera {first!r}; linia: {src_line!r}")
        return
    for name, cap in (hit.get("captures") or {}).items():
        if not isinstance(cap, dict) or "kind" not in cap or "line" not in cap:
            fail(where, f"przechwycenie {name} wymaga kind i line")
    patterns = kind_patterns(kind)
    if patterns is None or not path.endswith(".php"):
        stats["hits_anchor_only"] += 1
        notes.append(f"{where}: rodzaj {kind!r} sprawdzony tylko po tekście linii")
        return
    php_checks.append((where, path, hit, patterns))


def run_php() -> dict:
    if not php_jobs:
        return {}
    autoload = os.environ.get("OCTANT_PHP_PARSER_AUTOLOAD")
    if not autoload and not (Path(__file__).parent / "vendor" / "autoload.php").is_file():
        notes.append("OCTANT_PHP_PARSER_AUTOLOAD nieustawione: pominięto kontrolę na php-parser")
        return {}
    payload = json.dumps([{k: v for k, v in j.items() if k != "allow_errors"} for j in php_jobs.values()])
    proc = subprocess.run(["php", str(Path(__file__).parent / "php_nodes.php")], input=payload,
                          capture_output=True, text=True)
    if proc.returncode != 0:
        fail("php_nodes.php", proc.stderr.strip() or proc.stdout[:400])
        return {}
    return json.loads(proc.stdout)


def finish_php_checks(result: dict) -> None:
    if not result:
        return
    for key, job in php_jobs.items():
        errs = result[key]["errors"]
        if errs and not job["allow_errors"]:
            fail(key, f"błąd składni PHP {job['version']}: {errs[0]}")
        if not errs and job["allow_errors"]:
            fail(key, "plik oznaczony jako niepoprawny składniowo parsuje się bez błędu")
    for where, path, hit, patterns in php_checks:
        key = f"{where.split(' ')[0]}::{path}" if False else None
        # klucz zadania: prefiks obszaru roboczego zapisany w hit["_ws"]
        key = f"{hit['_ws']}::{path}"
        res = result.get(key)
        if res is None:
            continue
        code = php_jobs[key]["code"].encode("utf-8")
        line = hit["line"]
        expected = hit.get("text", hit.get("head"))
        exact = "text" in hit
        found = False
        candidates = []
        for n in res["nodes"]:
            if n["sl"] != line or not class_matches(n["c"], patterns):
                continue
            src = code[n["s"]:n["e"]].decode("utf-8", errors="replace").replace("\r\n", "\n")
            candidates.append(f"{n['c']}: {src[:60]!r}")
            ok = (src == expected) if exact else src.startswith(expected)
            if ok and "endLine" in hit and n["el"] != hit["endLine"]:
                ok = False
            if ok and "col" in hit:
                line_start = code.rfind(b"\n", 0, n["s"]) + 1
                ok = (n["s"] - line_start + 1) == hit["col"]
            if ok:
                found = True
                break
        if found:
            stats["hits_parser_checked"] += 1
        else:
            fail(where, f"{path}:{line} brak węzła php-parser rodzaju {hit['kind']!r} z tekstem {expected[:60]!r}"
                        f"{' i endLine ' + str(hit['endLine']) if 'endLine' in hit else ''}; "
                        f"kandydaci w tej linii: {candidates or 'brak'}")


# --- zestawy -----------------------------------------------------------------

def case_id(path: Path, case: dict) -> str:
    cid = case.get("id")
    where = f"{path.relative_to(ROOT)}#{cid}"
    if not cid or not re.fullmatch(r"[a-z0-9][a-z0-9-]*", str(cid)):
        fail(where, "brak albo niepoprawne id (małe litery, cyfry, łącznik)")
    elif cid in seen_ids:
        fail(where, f"id powtórzone (także w {seen_ids[cid]})")
    else:
        seen_ids[cid] = str(path.relative_to(ROOT))
    stats["cases"] += 1
    return where


def suite_parse(path, doc):
    for case in doc["cases"]:
        where = case_id(path, case)
        tree = parse_selector(where, case.get("selector"), case.get("pseudos"), case.get("aliases"), True)
        if tree is None or "tree" not in case:
            if "tree" not in case:
                fail(where, "brak pola tree")
            continue
        try:
            expected = sel.normalize(case["tree"])
        except Exception as e:  # noqa: BLE001
            fail(where, f"pole tree ma złą budowę: {e!r}")
            continue
        if expected != tree:
            fail(where, "drzewo różni się od wyniku parsera referencyjnego:\n      oczekiwane: "
                 + json.dumps(expected, ensure_ascii=False) + "\n      parser:     " + json.dumps(tree, ensure_ascii=False))


def suite_equivalence(path, doc):
    for case in doc["cases"]:
        where = case_id(path, case)
        trees = [parse_selector(where, s, case.get("pseudos"), case.get("aliases"), True)
                 for s in case.get("selectors", [])]
        if len(trees) < 2 or any(t is None for t in trees):
            if len(trees) < 2:
                fail(where, "pole selectors wymaga co najmniej dwóch selektorów")
            continue
        equal = all(t == trees[0] for t in trees)
        if case.get("equal", True) != equal:
            fail(where, f"selektory {'nie są' if not equal else 'są'} równe po normalizacji, a equal={case.get('equal', True)}")


def suite_errors(path, doc):
    for case in doc["cases"]:
        where = case_id(path, case)
        err = case.get("error") or {}
        code = err.get("code")
        if code not in TOOL_CHECKED_ERRORS | OTHER_ERRORS:
            fail(where, f"nieznany kod błędu {code!r}")
            continue
        stats["selectors"] += 1
        if code in OTHER_ERRORS and not case.get("strict"):
            fail(where, f"kod {code} wymaga strict: true")
        try:
            sel.parse(case["selector"], extra_pseudos=case.get("pseudos"), aliases=case.get("aliases"))
            if code in TOOL_CHECKED_ERRORS:
                fail(where, f"parser referencyjny przyjmuje selektor {case['selector']!r}, oczekiwano {code}")
            else:
                stats["errors_unverified"] += 1
        except sel.SelectorError as e:
            if e.code != code:
                fail(where, f"parser referencyjny zgłasza {e.code} (kolumna {e.column}), oczekiwano {code}")
            elif "column" in err and err["column"] != e.column:
                fail(where, f"parser referencyjny zgłasza kolumnę {e.column}, oczekiwano {err['column']}")


def suite_match(path, doc):
    ws = doc.get("workspace")
    base = str(path.relative_to(ROOT))
    files = load_workspace(base, ws)
    if files is None:
        return
    queue_php(base, ws, files, ws.get("parse-errors") or ())
    for case in doc["cases"]:
        where = case_id(path, case)
        parse_selector(where, case.get("selector"), doc.get("pseudos"))
        for extra in case.get("equivalent", []) or []:
            parse_selector(where, extra, doc.get("pseudos"))
        if "context" in case:
            parse_selector(where, case["context"], doc.get("pseudos"))
        if "error" in case:
            continue
        hits = case.get("hits")
        if not isinstance(hits, list):
            fail(where, "brak listy hits (pusta lista = brak dopasowań)")
            continue
        for hit in hits:
            hit["_ws"] = base
            check_hit(where, ws, files, hit)
        check_order(where, hits)


def path_key(path: str):
    """Kolejność dokumentu dla ścieżek: segment po segmencie, segmenty bajt po bajcie (02 §3.8)."""
    return tuple(seg.encode("utf-8") for seg in path.split("/") if seg != "")


def check_order(where: str, hits) -> None:
    prev = None
    for hit in hits:
        path = hit.get("dir") if hit.get("kind") == "dir" else hit.get("file")
        if not isinstance(path, str):
            continue
        key = (path_key(path), hit.get("line", 0) if hit.get("kind") not in ("dir", "file") else 0)
        if prev is not None and key < prev:
            fail(where, f"kolejność trafień: {path}:{hit.get('line', '')} stoi po trafieniu późniejszym "
                        "w kolejności dokumentu (ścieżki segment po segmencie, potem linia)")
        prev = key


def suite_edit(path, doc):
    default_ws = doc.get("workspace")
    for case in doc["cases"]:
        where = case_id(path, case)
        ws = case.get("workspace", default_ws)
        files = load_workspace(where, ws)
        if files is None:
            continue
        queue_php(where + " [przed]", ws, files)
        steps = case.get("steps") or [{"selector": case.get("selector"), "do": case.get("do")}]
        for n, step in enumerate(steps):
            if "reuse" in step:
                r = step["reuse"]
                if "selector" in step or not isinstance(r, int) or not 1 <= r <= n:
                    fail(where, f"krok {n + 1}: reuse wskazuje wcześniejszy krok i zastępuje selector")
            else:
                parse_selector(f"{where} krok {n + 1}", step.get("selector"))
            for p, content in (step.get("touch") or {}).items():
                if p not in files or not isinstance(content, str):
                    fail(where, f"krok {n + 1}: touch wymaga istniejącego pliku i treści napisowej")
            ops = step.get("do")
            if not isinstance(ops, list) or not ops:
                fail(where, f"krok {n + 1}: brak listy do")
                continue
            for op in ops:
                if not isinstance(op, dict) or len(op) != 1 or next(iter(op)) not in DIRECTIVES:
                    fail(where, f"krok {n + 1}: nieznana dyrektywa {op!r}")
                elif "addImport" in op and not add_import_ok(op["addImport"]):
                    fail(where, f"krok {n + 1}: addImport przyjmuje nazwę pełną albo mapę fqn, alias: {op!r}")
        expect = case.get("expect")
        if not isinstance(expect, dict) or not ({"files", "error", "unchanged"} & set(expect)):
            fail(where, "brak expect.files, expect.unchanged albo expect.error")
            continue
        if "error" in expect and expect["error"].get("code") not in EDIT_ERRORS:
            fail(where, f"nieznany kod błędu {expect['error'].get('code')!r}")
        if "skipped" in expect and not (isinstance(expect["skipped"], int) and expect["skipped"] >= 0):
            fail(where, "expect.skipped nie jest liczbą nieujemną")
        out_ws = dict(ws, files=expect.get("files") or {})
        out_ws.pop("root", None)
        if expect.get("files"):
            out = load_workspace(where, out_ws)
            if out:
                queue_php(where + " [po]", out_ws, out)
        for p in expect.get("unchanged", []) or []:
            if p not in files:
                fail(where, f"expect.unchanged: plik {p!r} nie istnieje")


def _camel(kind: str) -> str:
    head, *rest = kind.split("-")
    return head + "".join(r.capitalize() for r in rest)


KIND_METHODS = {_camel(k): k for k in sel.KINDS}
NAV_METHODS = {"find": "//", "members": "/", "children": ">", "next": "+", "nextAll": "~"}


def _contains_as(tree) -> bool:
    for steps in tree:
        for step in steps:
            for p in step.get("pseudos", []):
                if p["name"] == "as":
                    return True
                if any("selectors" in a and _contains_as(a["selectors"]) for a in p.get("args", [])):
                    return True
    return False


def chain_to_tree(where: str, chain, on_workspace: bool):
    """Tłumaczy łańcuch wywołań wariantu funkcyjnego na drzewo selektora (03 §3.3).

    Zgłasza sel.SelectorError tam, gdzie wariant funkcyjny zgłasza błąd kompilacji.
    """
    steps: list[dict] = []

    def new_step(comb, kind="*"):
        steps.append({"comb": comb, "kind": kind, "names": [], "flags": [], "roles": [], "attrs": [], "pseudos": []})

    def sub(arg, mode):
        """Zwraca (drzewo, czy pierwszy kombinator był jawny)."""
        if isinstance(arg, dict) and "q" in arg:
            return chain_to_tree(where, arg["q"], False), False
        # Fragment bez walidacji; całe drzewo waliduje się na końcu (krok-właściciel :has()).
        tree = sel.parse_raw(arg, mode, strict_schema=False, nested=mode != "top")
        return tree, bool(tree[0][0].get("_explicit"))

    for n, call in enumerate(chain):
        method, args = call[0], call[1:]
        first = n == 0
        if method in NAV_METHODS:
            comb = NAV_METHODS[method]
            tree, explicit = sub(args[0], "top")
            if len(tree) != 1:
                raise ValueError("lista selektorów w łańcuchu nie ma jednego drzewa kroków")
            sub_steps = [dict(s) for s in tree[0]]
            if explicit and method != "find":
                raise sel.SelectorError("syntax", 1, f"kombinator na początku argumentu {method}()")
            if not explicit:
                sub_steps[0]["comb"] = comb
            steps.extend(sub_steps)
        elif method in KIND_METHODS or method == "kind":
            if method == "kind":
                kind, args = args[0], args[1:]
            else:
                kind = KIND_METHODS[method]
            new_step("//" if first and on_workspace else ("/" if steps else None), kind)
            if args:
                steps[-1]["names"].append({"glob": args[0]})
        else:
            if not steps:
                new_step(None if not on_workspace else "//")
            s = steps[-1]
            if method == "named":
                s["names"].append({"glob": args[0]})
            elif method == "is":
                if len(args) == 1:
                    s["flags"].append(args[0])
                else:
                    lst = [[{"comb": None, "kind": "*", "flags": [a]}] for a in args]
                    s["pseudos"].append({"name": "is", "args": [{"selectors": lst}]})
            elif method == "where":
                if len(args) == 1:
                    s["attrs"].append({"key": args[0]})
                else:
                    value = args[2]
                    if isinstance(value, bool) or not isinstance(value, (str, int, float)):
                        raise ValueError(f"where(): wartość {value!r} nie jest napisem ani liczbą")
                    node = {"string": value} if isinstance(value, str) else {"raw": str(value)}
                    s["attrs"].append({"key": args[0], "op": args[1], "value": node})
            elif method == "role":
                s["roles"].append(args[0])
            elif method in ("filter", "not", "has", "in"):
                name = "is" if method == "filter" else method
                mode = "rel" if method == "has" else "sel"
                inner, _ = sub(args[0], mode)
                if isinstance(args[0], dict):
                    if _contains_as(inner):
                        raise sel.SelectorError("as-nested", 1, f"as() w obiekcie Q przekazanym do {method}()")
                    if method == "has":
                        inner[0][0]["comb"] = "//"
                s["pseudos"].append({"name": name, "args": [{"selectors": inner}]})
            elif method == "as":
                s["pseudos"].append({"name": "as", "args": [{"string": args[0]}]})
            else:
                raise ValueError(f"metoda {method!r} nie ma odpowiednika tekstowego")
    if not on_workspace:
        return [steps]
    _fill_positions([steps])
    v = sel.Validator({name: (types, 0) for name, types in sel.PSEUDOS.items()}, None)
    v.selectors([steps], "top", None, False)
    if v.errors:
        _col, code, message = v.errors[0]
        raise sel.SelectorError(code, 1, message)
    return sel.normalize([steps])


def _fill_positions(tree) -> None:
    """Uzupełnia pola pozycji, których wymaga sel.Validator, w krokach zbudowanych z łańcucha."""
    for steps in tree:
        for step in steps:
            for key in ("names", "flags", "roles", "attrs", "pseudos"):
                step.setdefault(key, [])
            step.setdefault("_pos", 0)
            step["_flag_pos"] = (list(step.get("_flag_pos", [])) + [0] * len(step["flags"]))[:len(step["flags"])]
            step["_role_pos"] = (list(step.get("_role_pos", [])) + [0] * len(step["roles"]))[:len(step["roles"])]
            for a in step["attrs"]:
                a.setdefault("_pos", 0)
            for p in step["pseudos"]:
                p.setdefault("_pos", 0)
                for a in p.get("args", []):
                    if "selectors" in a:
                        _fill_positions(a["selectors"])


def suite_api(path, doc):
    for case in doc["cases"]:
        where = case_id(path, case)
        if "error" in case:
            code = (case["error"] or {}).get("code")
            try:
                chain_to_tree(where, case["chain"], True)
                fail(where, f"łańcuch nie zgłasza błędu, oczekiwano {code}")
            except sel.SelectorError as e:
                if e.code != code:
                    fail(where, f"łańcuch zgłasza {e.code}, oczekiwano {code}")
            except Exception as e:  # noqa: BLE001
                fail(where, f"łańcuch: {e}")
            continue
        tree = parse_selector(where, case.get("selector"))
        if tree is None:
            continue
        try:
            built = chain_to_tree(where, case["chain"], True)
        except Exception as e:  # noqa: BLE001
            fail(where, f"łańcuch: {e}")
            continue
        if built != tree:
            fail(where, "łańcuch daje inne drzewo niż selektor:\n      łańcuch:  " + json.dumps(built, ensure_ascii=False)
                 + "\n      selektor: " + json.dumps(tree, ensure_ascii=False))


RULE_KEYS = {"id", "select", "do", "message", "severity"}
SEVERITIES = {"error", "warning", "info"}
RULES_ERRORS = EDIT_ERRORS | TOOL_CHECKED_ERRORS | {"bad-rules"}
CLI_COMMANDS = {"find", "count", "apply", "run", "schema", "explain"}
CLI_EXPECT = {"exit", "stdout", "stdout_json", "stdout_contains", "stderr_contains", "files", "unchanged", "absent"}


def mutation_names() -> set:
    """Nazwy mutacji z fixtures/mutations.php (klucze tablicy zwracanej przez plik)."""
    path = ROOT / "fixtures" / "mutations.php"
    if not path.is_file():
        return set()
    return set(re.findall(r"^    '([a-z0-9-]+)' => static function", path.read_text(encoding="utf-8"), re.M))


def check_expect_files(where: str, ws: dict, files: dict, expect: dict, extra_ok: bool = False) -> None:
    """Pola expect.files i expect.unchanged; pliki PHP po zmianie trafiają do kontroli składni."""
    out_files = expect.get("files") or {}
    if not isinstance(out_files, dict):
        fail(where, "expect.files nie jest mapą")
        return
    if out_files:
        out_ws = dict(ws, files=out_files)
        out_ws.pop("root", None)
        out = load_workspace(where, out_ws)
        if out:
            queue_php(where + " [po]", out_ws, out)
    for p in out_files:
        if not extra_ok and p not in files:
            fail(where, f"expect.files: plik {p!r} nie istnieje w obszarze roboczym")
    for p in expect.get("unchanged", []) or []:
        if p not in files:
            fail(where, f"expect.unchanged: plik {p!r} nie istnieje")
        if p in out_files:
            fail(where, f"plik {p!r} jest jednocześnie w expect.files i expect.unchanged")


def check_rules_doc(where: str, doc, must_be_valid: bool, selector_error=None):
    """Budowa pliku reguł według README; zwraca listę identyfikatorów reguł albo None.
    must_be_valid: plik ma przejść kontrolę budowy; selector_error: (kod, id reguły) oczekiwanego błędu selektora."""
    def bad(msg):
        if must_be_valid:
            fail(where, f"plik reguł: {msg}")
        return None
    if not isinstance(doc, dict) or set(doc) != {"rules"} or not isinstance(doc["rules"], list):
        return bad("oczekiwano mapy z jednym kluczem rules (lista)")
    ids = []
    for rule in doc["rules"]:
        if not isinstance(rule, dict) or not isinstance(rule.get("id"), str) or not rule["id"]:
            return bad("reguła bez id")
        rid = rule["id"]
        if rid in ids:
            return bad(f"powtórzone id {rid!r}")
        ids.append(rid)
        if set(rule) - RULE_KEYS:
            return bad(f"reguła {rid}: nieznane klucze {sorted(set(rule) - RULE_KEYS)}")
        if not isinstance(rule.get("select"), str):
            return bad(f"reguła {rid}: brak select")
        if "do" not in rule and "message" not in rule:
            return bad(f"reguła {rid}: brak do i message")
        if "message" in rule and not isinstance(rule["message"], str):
            return bad(f"reguła {rid}: message nie jest napisem")
        if "severity" in rule and rule["severity"] not in SEVERITIES:
            return bad(f"reguła {rid}: severity spoza {sorted(SEVERITIES)}")
        if "do" in rule:
            ops = rule["do"]
            if not isinstance(ops, list) or not ops:
                return bad(f"reguła {rid}: do nie jest niepustą listą")
            for op in ops:
                if not isinstance(op, dict) or len(op) != 1:
                    return bad(f"reguła {rid}: dyrektywa nie jest mapą z jednym kluczem")
                name, arg = next(iter(op.items()))
                if name not in DIRECTIVES:
                    return bad(f"reguła {rid}: nieznana dyrektywa {name!r}")
                if name == "attr":
                    # Wartość atrybutu: napis albo null (dokument 03, rozdział 4.2, budowa, punkt 4).
                    ok = isinstance(arg, dict) and bool(arg) and all(v is None or isinstance(v, str) for v in arg.values())
                elif name in ("remove", "unwrap"):
                    ok = arg is True
                elif name in ("prepend", "append") and isinstance(arg, dict):
                    ok = isinstance(arg.get("text"), str) and set(arg) <= {"text", "role"}
                elif name == "addImport":
                    ok = add_import_ok(arg)
                else:
                    ok = isinstance(arg, str)
                if not ok:
                    return bad(f"reguła {rid}: zły argument dyrektywy {name}")
    for rule in doc["rules"]:
        stats["selectors"] += 1
        expected = selector_error[0] if selector_error and selector_error[1] == rule["id"] else None
        try:
            sel.parse(rule["select"])
            if expected:
                fail(where, f"reguła {rule['id']}: parser referencyjny przyjmuje selektor, oczekiwano {expected}")
        except sel.SelectorError as e:
            if expected is None:
                if must_be_valid:
                    fail(where, f"reguła {rule['id']}: selektor {rule['select']!r}: {e}")
                return None
            if e.code != expected:
                fail(where, f"reguła {rule['id']}: parser referencyjny zgłasza {e.code}, oczekiwano {expected}")
            return None
    return ids


def suite_rules(path, doc):
    default_ws = doc.get("workspace")
    for case in doc["cases"]:
        where = case_id(path, case)
        ws = case.get("workspace", default_ws)
        files = load_workspace(where, ws)
        if files is None:
            continue
        queue_php(where + " [przed]", ws, files)
        expect = case.get("expect")
        if "file" not in case or not isinstance(expect, dict) or set(expect) - {"reports", "files", "unchanged", "error"}:
            fail(where, "brak pola file albo expect (reports, files, unchanged, error)")
            continue
        err = expect.get("error")
        if err is not None:
            if not isinstance(err, dict) or err.get("code") not in RULES_ERRORS or set(err) - {"code", "rule"}:
                fail(where, f"expect.error: nieznany kod albo pola {err!r}")
                continue
            if "reports" in expect or "files" in expect:
                fail(where, "expect.error wyklucza reports i files")
            code = err["code"]
            if code == "bad-rules":
                if check_rules_doc(where, case["file"], False) is not None:
                    fail(where, "plik reguł przechodzi kontrolę budowy, oczekiwano bad-rules")
            elif code in TOOL_CHECKED_ERRORS:
                check_rules_doc(where, case["file"], True, (code, err.get("rule")))
            else:
                ids = check_rules_doc(where, case["file"], True)
                if ids is not None and err.get("rule") not in ids:
                    fail(where, f"expect.error.rule {err.get('rule')!r} nie jest regułą pliku")
        else:
            ids = check_rules_doc(where, case["file"], True) or []
            with_message = [r["id"] for r in (case["file"].get("rules") or []) if isinstance(r, dict) and "message" in r] \
                if isinstance(case["file"], dict) else []
            reports = expect.get("reports", [])
            if not isinstance(reports, list):
                fail(where, "expect.reports nie jest listą")
                reports = []
            if with_message and "reports" not in expect:
                fail(where, "plik reguł ma reguły z message, a expect nie ma pola reports")
            order = []
            for entry in reports:
                if not isinstance(entry, dict) or set(entry) - {"rule", "severity", "file", "line", "message"} \
                        or not {"rule", "severity", "file", "message"} <= set(entry):
                    fail(where, f"wpis raportu: wymagane rule, severity, file, message; opcjonalne line: {entry!r}")
                    continue
                if entry["rule"] not in with_message:
                    fail(where, f"wpis raportu: reguła {entry['rule']!r} nie ma message")
                else:
                    order.append(ids.index(entry["rule"]))
                if entry["severity"] not in SEVERITIES:
                    fail(where, f"wpis raportu: severity {entry['severity']!r}")
                if "line" in entry and not (isinstance(entry["line"], int) and entry["line"] >= 1):
                    fail(where, "wpis raportu: line nie jest liczbą dodatnią")
                f = entry["file"]
                if f not in files and not any(p.startswith(f.rstrip("/") + "/") for p in files) and not expect.get("files"):
                    fail(where, f"wpis raportu: {f!r} nie jest plikiem ani katalogiem obszaru roboczego")
            if order != sorted(order):
                fail(where, "wpisy raportu nie są w kolejności reguł")
            if not ({"reports", "files", "unchanged"} & set(expect)):
                fail(where, "expect jest puste")
        check_expect_files(where, ws, files, expect)


def suite_mutate(path, doc):
    default_ws = doc.get("workspace")
    names = mutation_names()
    if not names:
        fail(str(path.relative_to(ROOT)), "brak fixtures/mutations.php albo nie zawiera mutacji")
    for case in doc["cases"]:
        where = case_id(path, case)
        ws = case.get("workspace", default_ws)
        files = load_workspace(where, ws)
        if files is None:
            continue
        queue_php(where + " [przed]", ws, files)
        steps = case.get("steps")
        if steps is None:
            steps = [{k: case[k] for k in ("selector", "mutate", "do") if k in case}]
        elif "selector" in case or "mutate" in case:
            fail(where, "steps wyklucza selector i mutate na poziomie przypadku")
        if not isinstance(steps, list) or not steps:
            fail(where, "brak kroków")
            continue
        for n, step in enumerate(steps):
            if not isinstance(step, dict) or set(step) - {"selector", "reuse", "mutate", "do", "commit", "fails"}:
                fail(where, f"krok {n + 1}: nieznane pola")
                continue
            if "reuse" in step:
                r = step["reuse"]
                if "selector" in step or not isinstance(r, int) or not 1 <= r <= n:
                    fail(where, f"krok {n + 1}: reuse wskazuje wcześniejszy krok i zastępuje selector")
            else:
                parse_selector(f"{where} krok {n + 1}", step.get("selector"))
            if ("mutate" in step) == ("do" in step):
                fail(where, f"krok {n + 1}: wymagane dokładnie jedno z mutate, do")
            if "mutate" in step and step["mutate"] not in names:
                fail(where, f"krok {n + 1}: mutacji {step['mutate']!r} nie ma w fixtures/mutations.php")
            if "do" in step:
                ops = step["do"]
                if not isinstance(ops, list) or not ops or any(
                        not isinstance(op, dict) or len(op) != 1 or next(iter(op)) not in DIRECTIVES for op in ops):
                    fail(where, f"krok {n + 1}: zła lista do")
            if "fails" in step and step["fails"] not in EDIT_ERRORS | {"exception"}:
                fail(where, f"krok {n + 1}: fails przyjmuje kod błędu modyfikacji albo exception")
            if "fails" in step and n == len(steps) - 1:
                fail(where, "ostatni krok nie może mieć fails: po oczekiwanym błędzie potrzebny jest krok z zatwierdzeniem")
            if "commit" in step and step["commit"] is not False:
                fail(where, f"krok {n + 1}: commit przyjmuje tylko false")
            if step.get("commit") is False and n == len(steps) - 1:
                fail(where, "ostatni krok nie może mieć commit: false")
        expect = case.get("expect")
        if not isinstance(expect, dict) or not ({"files", "error", "unchanged"} & set(expect)) \
                or set(expect) - {"files", "error", "unchanged"}:
            fail(where, "expect: wymagane files, unchanged albo error")
            continue
        if "error" in expect:
            err = expect["error"]
            if err.get("code") not in EDIT_ERRORS or not (isinstance(err.get("step"), int) and 1 <= err["step"] <= len(steps)):
                fail(where, f"expect.error: nieznany kod albo krok {err!r}")
        check_expect_files(where, ws, files, expect)


def suite_cli(path, doc):
    default_ws = doc.get("workspace")
    for case in doc["cases"]:
        where = case_id(path, case)
        ws = case.get("workspace", default_ws)
        files = load_workspace(where, ws)
        if files is None:
            continue
        expect = case.get("expect")
        args = case.get("args")
        if not isinstance(args, list) or any(not isinstance(a, str) for a in args):
            fail(where, "args nie jest listą napisów")
            continue
        if not isinstance(expect, dict) or set(expect) - CLI_EXPECT or expect.get("exit") not in (0, 1, 2):
            fail(where, f"expect: wymagane exit (0, 1, 2); dozwolone pola {sorted(CLI_EXPECT)}")
            continue
        ok = expect["exit"] != 2
        if ok:
            queue_php(where + " [przed]", ws, files, ws.get("parse-errors") or ())
        if sum(k in expect for k in ("stdout", "stdout_json", "stdout_contains")) != 1:
            fail(where, "expect: wymagane dokładnie jedno z stdout, stdout_json, stdout_contains")
        if "stdout" in expect and not isinstance(expect["stdout"], str):
            fail(where, "expect.stdout nie jest napisem")
        if "stdout_json" in expect and not isinstance(expect["stdout_json"], list):
            fail(where, "expect.stdout_json nie jest listą")
        for key in ("stdout_contains", "stderr_contains", "absent"):
            if key in expect and (not isinstance(expect[key], list) or any(not isinstance(x, str) for x in expect[key])):
                fail(where, f"expect.{key} nie jest listą napisów")
        if not ok and (not expect.get("stderr_contains") or expect.get("stdout") != ""):
            fail(where, "kod wyjścia 2 wymaga niepustego stderr_contains i pustego stdout")
        if not ok and expect.get("files"):
            fail(where, "kod wyjścia 2 wyklucza expect.files")
        command = args[0] if args else None
        if ok and command not in CLI_COMMANDS:
            fail(where, f"nieznane polecenie {command!r} przy kodzie wyjścia {expect['exit']}")
        if ok and command in ("find", "count", "apply", "explain"):
            parse_selector(where, args[1] if len(args) > 1 else None)
        if ok and command == "run":
            rules_path = args[1] if len(args) > 1 else None
            if rules_path not in files:
                fail(where, f"plik reguł {rules_path!r} nie istnieje w obszarze roboczym")
            else:
                try:
                    check_rules_doc(where, yaml.safe_load(files[rules_path].decode("utf-8")), True)
                except yaml.YAMLError as e:
                    fail(where, f"plik reguł: błąd YAML: {e}")
        for row in expect.get("stdout_json") or []:
            if not isinstance(row, dict):
                fail(where, "expect.stdout_json: element nie jest mapą")
            elif "file" in row and row["file"] not in files:
                fail(where, f"expect.stdout_json: plik {row['file']!r} nie istnieje")
        for p in expect.get("absent", []) or []:
            if p in files or p in (expect.get("files") or {}):
                fail(where, f"expect.absent: {p!r} istnieje w obszarze roboczym albo w expect.files")
        check_expect_files(where, ws, files, expect, extra_ok=True)


BUILD_ERRORS = EDIT_ERRORS | {"file-exists", "unknown-kind", "unknown-flag", "unknown-attr"}
BUILD_METHODS = {"kind", "addFlag", "attr", "append", "prepend", "end", "root"}
BUILD_USES = {"append", "prepend", "before", "after", "replaceWith"}
# Rodzaj korzenia fragmentu → otoczka, w której wydruk jest poprawnym plikiem PHP.
BUILD_WRAP = {"method": "class X {\n%s\n}", "property": "class X {\n%s\n}", "const": "class X {\n%s\n}",
              "trait-use": "class X {\n%s\n}", "enum-case": "enum X {\n%s\n}", "param": "function f(%s) {}"}


def check_build_chain(where: str, chain, fragments=(), loose: bool = False):
    """Łańcuch wywołań Code::… (03 §13.2–13.3). Zwraca rodzaj korzenia albo None.
    loose: przypadek oczekuje błędu budowy, więc nazwy rodzajów nie są sprawdzane."""
    if isinstance(chain, dict) and set(chain) == {"ref"}:
        if chain["ref"] not in fragments:
            fail(where, f"ref {chain['ref']!r} nie jest nazwą z pola fragments")
        return None
    if not isinstance(chain, list) or not chain:
        fail(where, "łańcuch nie jest niepustą listą wywołań")
        return None
    root = None
    for n, call in enumerate(chain):
        if not isinstance(call, list) or not call or not isinstance(call[0], str):
            fail(where, f"wywołanie {n + 1}: oczekiwano [metoda, argument, …]")
            return None
        method, args = call[0], call[1:]
        if method in BUILD_METHODS:
            if n == 0 and method != "kind":
                fail(where, f"łańcuch zaczyna się od metody rodzaju albo kind, nie od {method}")
            kind = args[0] if method == "kind" and args else None
        elif method in KIND_METHODS:
            kind = KIND_METHODS[method]
        elif loose:
            kind = None
        else:
            fail(where, f"wywołanie {n + 1}: nieznana metoda {method!r}")
            continue
        if n == 0:
            root = kind
        if method == "kind" and not loose and kind not in sel.KINDS and kind not in sel.PHP_KINDS:
            fail(where, f"wywołanie {n + 1}: nieznany rodzaj {kind!r}")
        for a in args:
            if isinstance(a, dict) and "code" in a:
                if set(a) != {"code"}:
                    fail(where, f"wywołanie {n + 1}: argument z code ma tylko klucz code")
                check_build_chain(where, a["code"], fragments, loose)
            elif isinstance(a, dict) and "ref" in a:
                check_build_chain(where, a, fragments, loose)
            elif isinstance(a, dict):
                if a is not args[-1] or method in BUILD_METHODS and method != "kind":
                    fail(where, f"wywołanie {n + 1}: argumenty nazwane stoją na końcu wywołania metody rodzaju")
                for k, v in a.items():
                    if not isinstance(k, str) or not (v is None or isinstance(v, (str, list))):
                        fail(where, f"wywołanie {n + 1}: argument nazwany {k!r} ma wartość napis, lista napisów albo null")
            elif isinstance(a, list):
                if not all(isinstance(x, str) for x in a):
                    fail(where, f"wywołanie {n + 1}: lista nie składa się z napisów")
            elif not (a is None or isinstance(a, str)):
                fail(where, f"wywołanie {n + 1}: argument {a!r} nie jest napisem (liczby i wartości logiczne w apostrofach)")
    return root


def suite_build(path, doc):
    step_keys = {"selector", "use", "code", "role", "create", "items", "text", "extend", "calls", "reset", "commit"}
    for case in doc["cases"]:
        where = case_id(path, case)
        expect = case.get("expect")
        if not isinstance(expect, dict):
            fail(where, "brak expect")
            continue
        err = expect.get("error")
        if err is not None and (not isinstance(err, dict) or err.get("code") not in BUILD_ERRORS):
            fail(where, f"nieznany kod błędu {err!r}")
            continue
        if "build" in case:  # --- wydruk ---
            if set(case) - {"id", "spec", "note", "build", "render", "equivalent", "expect"}:
                fail(where, f"nieznane pola: {sorted(set(case) - {'id', 'spec', 'note', 'build', 'render', 'equivalent', 'expect'})}")
            loose = err is not None and err["code"] == "unknown-kind"
            root = check_build_chain(where, case["build"], loose=loose)
            for other in case.get("equivalent", []) or []:
                check_build_chain(where + " [equivalent]", other)
            render = case.get("render") or {}
            if set(render) - {"lang", "version"} or render.get("lang", "php") != "php":
                fail(where, "render: dozwolone pola lang (php) i version")
            if (err is None) == ("text" not in expect) or set(expect) - {"text", "error"}:
                fail(where, "expect ma dokładnie jedno z text, error")
            if err is not None and "step" in err:
                fail(where, "błąd wydruku nie ma pola step")
            text = expect.get("text")
            if text is not None:
                if not isinstance(text, str) or text.endswith("\n"):
                    fail(where, "expect.text jest napisem bez końcowego znaku końca linii")
                else:
                    ws = {"languages": {"php": str(render.get("version", DEFAULT_PHP))}}
                    queue_php(where + " [wydruk]", ws,
                              {"render.php": ("<?php\n" + BUILD_WRAP.get(root, "%s") % text + "\n").encode("utf-8")})
            continue
        # --- użycie na obszarze roboczym ---
        if set(case) - {"id", "spec", "note", "workspace", "fragments", "steps", "write", "expect"} - step_keys:
            fail(where, "nieznane pola przypadku")
        ws = case.get("workspace")
        files = load_workspace(where, ws)
        if files is None:
            continue
        queue_php(where + " [przed]", ws, files)
        fragments = case.get("fragments") or {}
        for name, chain in fragments.items():
            check_build_chain(f"{where} fragment {name}", chain)
        if ("steps" in case) == bool(step_keys & set(case)):
            fail(where, "przypadek ma steps albo pola jednego kroku")
        steps = case.get("steps") or [{k: case[k] for k in step_keys if k in case}]
        for n, step in enumerate(steps):
            sw = f"{where} krok {n + 1}"
            if not isinstance(step, dict) or set(step) - step_keys:
                fail(sw, "nieznane pola kroku")
                continue
            forms = [k for k in ("use", "create", "extend", "reset") if k in step]
            if len(forms) != 1:
                fail(sw, "krok ma dokładnie jedno z use, create, extend, reset")
                continue
            if "commit" in step and step["commit"] is not False:
                fail(sw, "commit ma tylko wartość false")
            form = forms[0]
            if form == "use":
                if step["use"] not in BUILD_USES or set(step) - {"selector", "use", "code", "role", "commit"}:
                    fail(sw, f"use: jedno z {sorted(BUILD_USES)}; pola selector, code, role")
                if "role" in step and (step["use"] not in ("append", "prepend") or step["role"] not in sel.ROLES):
                    fail(sw, "role tylko dla append i prepend, ze słownika ról")
                parse_selector(sw, step.get("selector"))
                check_build_chain(sw, step.get("code"), fragments)
            elif form == "create":
                if set(step) - {"create", "items", "text", "commit"} or ("items" in step) == ("text" in step):
                    fail(sw, "create: ścieżka i dokładnie jedno z items, text")
                p = step["create"]
                if not isinstance(p, str) or p.startswith("/") or ".." in p.split("/"):
                    fail(sw, "create: ścieżka względna bez ..")
                if "text" in step and not isinstance(step["text"], str):
                    fail(sw, "text nie jest napisem")
                for item in step.get("items", []) or []:
                    check_build_chain(sw, item, fragments)
                if "items" in step and not step["items"]:
                    fail(sw, "items jest puste")
            elif form == "extend":
                if set(step) - {"extend", "calls", "commit"} or step["extend"] not in fragments:
                    fail(sw, "extend: nazwa z pola fragments i pole calls")
                calls = step.get("calls")
                if not isinstance(calls, list) or not calls or not all(
                        isinstance(c, list) and c and (c[0] in BUILD_METHODS or c[0] in KIND_METHODS) for c in calls):
                    fail(sw, "calls: niepusta lista wywołań na fragmencie")
            elif step.get("reset") is not True or set(step) - {"reset", "commit"}:
                fail(sw, "reset: true bez innych pól poza commit")
        if set(expect) - {"files", "unchanged", "absent", "error", "find", "diff", "written"}:
            fail(where, "nieznane pola expect")
        if err is not None and not (isinstance(err.get("step"), int) and 1 <= err["step"] <= len(steps)):
            fail(where, "expect.error.step wskazuje krok przypadku")
        if err is None and not expect.get("files") and not expect.get("absent"):
            fail(where, "przypadek bez błędu ma expect.files albo expect.absent")
        check_expect_files(where, ws, files, expect, extra_ok=True)
        created = [st["create"] for st in steps if isinstance(st, dict) and "create" in st]
        for p in expect.get("files") or {}:
            if p not in files and p not in created:
                fail(where, f"expect.files: plik {p!r} nie istnieje i nie jest tworzony")
        for p in expect.get("absent", []) or []:
            if p in files or p in (expect.get("files") or {}):
                fail(where, f"expect.absent: plik {p!r} istnieje")
        for f in expect.get("find", []) or []:
            if not isinstance(f, dict) or set(f) != {"selector", "count"} or not (
                    isinstance(f["count"], int) and not isinstance(f["count"], bool) and f["count"] >= 0):
                fail(where, "expect.find: lista {selector, count}")
                continue
            parse_selector(where + " [find]", f["selector"])
        if "diff" in expect and not (isinstance(expect["diff"], str) and expect["diff"].startswith("--- ")):
            fail(where, "expect.diff nie jest zunifikowanym diffem")
        if ("written" in expect) != (case.get("write") is True):
            fail(where, "expect.written występuje dokładnie wtedy, gdy przypadek ma write: true")
        written = expect.get("written")
        if written is not None:
            if written != sorted(expect.get("files") or {}, key=path_key):
                fail(where, "expect.written: ścieżki z expect.files w kolejności dokumentu")


SEMANTIC_ERRORS = EDIT_ERRORS | {"symbol-exists", "ambiguous-reference"}
UNRESOLVED_MODES = {"fail", "skip", "rename"}


def _semantic_workspace(where: str, case: dict, default_ws):
    """Obszar roboczy przypadku: własny, odziedziczony albo własne opcje z plikami odziedziczonymi."""
    ws = case.get("workspace", default_ws)
    if not isinstance(ws, dict):
        fail(where, "brak sekcji workspace (w przypadku albo na poziomie pliku)")
        return None
    if "files" not in ws:
        if not isinstance(default_ws, dict) or "files" not in default_ws:
            fail(where, "workspace bez files wymaga plików na poziomie pliku zestawu")
            return None
        ws = dict(ws, files=default_ws["files"])
    unknown = set(ws) - {"files", "include", "exclude", "eol", "bom", "languages", "overrides"}
    if unknown:
        fail(where, f"nieznane opcje obszaru roboczego: {sorted(unknown)}")
    for opt in ("include", "exclude"):
        globs = ws.get(opt, [])
        if not isinstance(globs, list) or not all(isinstance(g, str) and g for g in globs):
            fail(where, f"{opt} jest listą globów ścieżek")
    return ws


def _excluded(path: str, globs) -> bool:
    for g in globs or []:
        rx = re.escape(g).replace(r"\*\*/", "(?:.*/)?").replace(r"\*\*", ".*").replace(r"\*", "[^/]*")
        if re.fullmatch(rx, path):
            return True
    return False


def suite_semantic(path, doc):
    """Poziom S2 (03 §7.1): przypadki z hits (jak match), z error (błąd kompilacji selektora)
    i z do/steps (jak edit, z dyrektywą renameSymbol)."""
    default_ws = doc.get("workspace")
    for case in doc["cases"]:
        where = case_id(path, case)
        known = {"id", "spec", "note", "workspace", "selector", "context", "equivalent", "hits", "error",
                 "do", "steps", "expect"}
        if set(case) - known:
            fail(where, f"nieznane pola: {sorted(set(case) - known)}")
        modes = [k for k in ("hits", "error", "expect") if k in case]
        if len(modes) != 1:
            fail(where, "przypadek ma dokładnie jedno z pól hits, error, expect")
            continue
        if "error" in case:  # --- błąd kompilacji selektora ---
            err = case["error"]
            code = err.get("code") if isinstance(err, dict) else None
            if code not in TOOL_CHECKED_ERRORS:
                fail(where, f"error.code {code!r} nie jest kodem błędu kompilacji sprawdzanym przez narzędzie")
                continue
            stats["selectors"] += 1
            try:
                sel.parse(case.get("selector"))
                fail(where, f"parser referencyjny przyjmuje selektor {case.get('selector')!r}, oczekiwano {code}")
            except sel.SelectorError as e:
                if e.code != code:
                    fail(where, f"parser referencyjny zgłasza {e.code} (kolumna {e.column}), oczekiwano {code}")
                elif "column" in err and err["column"] != e.column:
                    fail(where, f"parser referencyjny zgłasza kolumnę {e.column}, oczekiwano {err['column']}")
            continue
        ws = _semantic_workspace(where, case, default_ws)
        if ws is None:
            continue
        files = load_workspace(where, ws)
        if files is None:
            continue
        queue_php(where + " [przed]", ws, files)
        if "hits" in case:  # --- zapytanie ---
            if "do" in case or "steps" in case:
                fail(where, "pola do i steps wymagają expect, nie hits")
            parse_selector(where, case.get("selector"))
            for extra in case.get("equivalent", []) or []:
                parse_selector(where, extra)
            if "context" in case:
                parse_selector(where, case["context"])
            hits = case["hits"]
            if not isinstance(hits, list):
                fail(where, "hits nie jest listą (pusta lista = brak dopasowań)")
                continue
            for hit in hits:
                path_ = hit.get("dir") if hit.get("kind") == "dir" else hit.get("file")
                if isinstance(path_, str) and _excluded(path_, ws.get("exclude")):
                    fail(where, f"dopasowanie w pliku wyłączonym przez exclude: {path_}")
                if isinstance(path_, str) and ws.get("include") and not _excluded(path_, ws.get("include")):
                    fail(where, f"dopasowanie w pliku spoza include: {path_}")
                refs = (hit.get("attrs") or {}).get("refs")
                if "attrs" in hit and (set(hit["attrs"]) != {"refs"} or isinstance(refs, bool)
                                       or not isinstance(refs, int) or refs < 0):
                    fail(where, f"attrs dopasowania ma tylko pole refs z liczbą nieujemną: {hit.get('attrs')!r}")
                hit["_ws"] = where + " [przed]"
                check_hit(where, ws, files, hit)
            check_order(where, hits)
            continue
        # --- dyrektywy ---
        steps = case.get("steps") or [{"selector": case.get("selector"), "do": case.get("do")}]
        if "steps" in case and ("selector" in case or "do" in case):
            fail(where, "steps zastępuje pola selector i do")
        for n, step in enumerate(steps):
            if not isinstance(step, dict) or set(step) - {"selector", "do", "commit"}:
                fail(where, f"krok {n + 1}: dozwolone pola to selector, do, commit")
                continue
            if "commit" in step and (step["commit"] is not False or n == len(steps) - 1):
                fail(where, f"krok {n + 1}: commit ma tylko wartość false i nie stoi w ostatnim kroku")
            parse_selector(f"{where} krok {n + 1}", step.get("selector"))
            ops = step.get("do")
            if not isinstance(ops, list) or not ops:
                fail(where, f"krok {n + 1}: brak listy do")
                continue
            for op in ops:
                if not isinstance(op, dict) or len(op) != 1:
                    fail(where, f"krok {n + 1}: dyrektywa jest mapą z jednym kluczem: {op!r}")
                    continue
                name, arg = next(iter(op.items()))
                if name == "renameSymbol":
                    if isinstance(arg, dict):
                        if set(arg) - {"name", "unresolved"} or arg.get("unresolved", "fail") not in UNRESOLVED_MODES:
                            fail(where, f"krok {n + 1}: renameSymbol przyjmuje name i unresolved "
                                        f"({sorted(UNRESOLVED_MODES)}): {arg!r}")
                        arg = arg.get("name")
                    if not isinstance(arg, str) or not re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", arg):
                        fail(where, f"krok {n + 1}: nowa nazwa symbolu nie jest identyfikatorem: {arg!r}")
                elif name not in DIRECTIVES:
                    fail(where, f"krok {n + 1}: nieznana dyrektywa {name!r}")
        expect = case["expect"]
        if not isinstance(expect, dict) or set(expect) - {"files", "unchanged", "error"}:
            fail(where, "expect ma pola files, unchanged, error")
            continue
        if "error" in expect:
            err = expect["error"]
            if not isinstance(err, dict) or err.get("code") not in SEMANTIC_ERRORS:
                fail(where, f"nieznany kod błędu {err!r}")
            elif not isinstance(err.get("step"), int) or not 1 <= err["step"] <= len(steps):
                fail(where, "expect.error.step wskazuje krok przypadku (od 1)")
        elif not expect.get("files"):
            fail(where, "przypadek bez błędu wymaga expect.files")
        check_expect_files(where, ws, files, expect)
        listed = set(expect.get("files") or {}) | set(expect.get("unchanged") or [])
        missing = sorted(set(files) - listed)
        if missing:
            fail(where, f"pliki obszaru roboczego bez pozycji w expect.files ani expect.unchanged: {missing}")
        for p_, content in (expect.get("files") or {}).items():
            if p_ in ws["files"] and content == ws["files"][p_]:
                fail(where, f"expect.files: plik {p_} ma treść sprzed zmiany; należy do expect.unchanged")


SUITES = {"parse": suite_parse, "equivalence": suite_equivalence, "errors": suite_errors,
          "match": suite_match, "edit": suite_edit, "api": suite_api,
          "rules": suite_rules, "mutate": suite_mutate, "cli": suite_cli, "build": suite_build,
          "semantic": suite_semantic}


def main() -> int:
    targets = [Path(a).resolve() for a in sys.argv[1:]] or sorted(
        p for d in ("syntax", "match", "edit", "api", "rules", "mutate", "cli", "build", "semantic") for p in (ROOT / d).rglob("*.yaml"))
    for path in targets:
        stats["files"] += 1
        try:
            doc = yaml.safe_load(path.read_text(encoding="utf-8"))
        except yaml.YAMLError as e:
            fail(str(path.relative_to(ROOT)), f"błąd YAML: {e}")
            continue
        suite = (doc or {}).get("suite")
        if suite not in SUITES or not isinstance(doc.get("cases"), list):
            fail(str(path.relative_to(ROOT)), f"brak suite (jedno z {sorted(SUITES)}) albo listy cases")
            continue
        try:
            SUITES[suite](path, doc)
        except Exception as e:  # noqa: BLE001
            fail(str(path.relative_to(ROOT)), f"wyjątek walidatora: {e!r}")
    finish_php_checks(run_php())
    if "-v" in os.environ.get("OCTANT_VALIDATE_FLAGS", ""):
        for n in notes:
            print("uwaga:", n)
    for e in errors:
        print("BŁĄD:", e)
    print(json.dumps(stats, ensure_ascii=False))
    print(f"błędy: {len(errors)}, uwagi: {len(notes)}")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
