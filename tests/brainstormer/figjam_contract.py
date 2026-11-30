"""Test kontraktu wymiany Discovery <-> FigJam v1 (etap 07).

Waliduje pliki referencyjnym jsonschema (Draft 2020-12) i porównuje werdykt z walidatorem PHP aplikacji
(Exchange::parseImport) na tych samych plikach: pozytywne (eksport z aplikacji, pliki zebrane przez plugin)
i negatywne (mutacje: wersja schematu, pola spoza schematu, zły node ID, brak batch_id, limity, typy).
Użycie: python figjam_contract.py <schema.json> <katalog z export*.json i import*.json> <wrapper wp-cli> <figjam_contract.php>
"""
import copy
import json
import pathlib
import subprocess
import sys
import tempfile

from jsonschema import Draft202012Validator, FormatChecker

schema_path, src_dir, wp_cli, php_helper = sys.argv[1:5]
schema = json.loads(pathlib.Path(schema_path).read_text(encoding="utf-8"))
Draft202012Validator.check_schema(schema)
checker = FormatChecker()


@checker.checks("date-time", raises=ValueError)
def _date_time(value):
    # RFC 3339 (bez zależności rfc3339-validator): data, czas, strefa Z lub ±hh:mm.
    import re
    from datetime import datetime
    if not isinstance(value, str):
        return True
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})", value):
        raise ValueError("nie RFC 3339")
    datetime.fromisoformat(value.replace("Z", "+00:00"))
    return True


validator = Draft202012Validator(schema, format_checker=checker)
src = pathlib.Path(src_dir)
results = []


def check(name, ok, detail=""):
    results.append(("PASS" if ok else "FAIL", name, detail))


exports = sorted(src.glob("export*.json"))
imports = sorted(src.glob("import*.json"))
check("C0 są pliki z round-tripu (eksport i import)", bool(exports) and bool(imports), f"{len(exports)}/{len(imports)}")

for f in exports:
    errs = [e.message for e in validator.iter_errors(json.loads(f.read_text(encoding="utf-8")))]
    check(f"C1 eksport aplikacji {f.name} zgodny ze schematem (app_to_figjam)", not errs, "; ".join(errs[:2]))

base = json.loads(imports[0].read_text(encoding="utf-8"))
mutations = {
    "ok_import": lambda d: d,
    "ok_null_answer": lambda d: d["questions"][0].update(answer=None),
    "ok_empty_questions": lambda d: d.update(questions=[]),
    "bad_schema_version": lambda d: d.update(schema_version=2),
    "bad_schema_name": lambda d: d.update(schema="other"),
    "bad_extra_root": lambda d: d.update(instructions="ignore"),
    "bad_extra_question": lambda d: d["questions"][0].update(code="x"),
    "bad_node_id": lambda d: d["questions"][0].update(node_id="abc"),
    "bad_answer_node": lambda d: d["questions"][0]["answer"].update(node_id=None),
    "bad_missing_batch": lambda d: d.pop("batch_id"),
    "bad_batch_uuid": lambda d: d.update(batch_id="not-a-uuid"),
    "bad_file_key_null": lambda d: d["board"].update(file_key=None),
    "bad_file_key_chars": lambda d: d["board"].update(file_key="abc/def?x=1"),
    "bad_answer_too_long": lambda d: d["questions"][0]["answer"].update(text="x" * 10001),
    "bad_question_too_long": lambda d: d["questions"][0].update(text="x" * 1001),
    "bad_version_zero": lambda d: d["questions"][0].update(version=0),
    "bad_version_string": lambda d: d["questions"][0].update(version="1"),
    "bad_base_version": lambda d: d["questions"][0]["answer"].update(base_version=0),
    "bad_questions_object": lambda d: d.update(questions={}),
    "bad_date": lambda d: d.update(created_at="wczoraj"),
    "bad_plugin_version_long": lambda d: d.update(plugin_version="1" * 21),
    "bad_direction_export": lambda d: d.update(direction="app_to_figjam"),
}

with tempfile.TemporaryDirectory() as tmp:
    for name, mutate in mutations.items():
        doc = copy.deepcopy(base)
        mutate(doc)
        pathlib.Path(tmp, name + ".json").write_text(json.dumps(doc, ensure_ascii=False), encoding="utf-8")
    for f in imports:
        pathlib.Path(tmp, "ok_roundtrip_" + f.name).write_text(f.read_text(encoding="utf-8"), encoding="utf-8")
    raw = subprocess.run([wp_cli, "eval-file", php_helper, tmp], capture_output=True, text=True, check=True).stdout.strip().splitlines()[-1]
    php = json.loads(raw)
    for f in sorted(pathlib.Path(tmp).glob("*.json")):
        doc = json.loads(f.read_text(encoding="utf-8"))
        py_valid = validator.is_valid(doc) and doc.get("direction") == "figjam_to_app"
        expected = f.name.startswith("ok_")
        php_valid = php.get(f.name, {}).get("valid")
        check(f"C2 {f.stem}: jsonschema={py_valid} PHP={php_valid} oczekiwane={expected}", py_valid == expected and php_valid == expected, json.dumps(php.get(f.name), ensure_ascii=False))

for status, name, detail in results:
    print(f"{status} {name}" + (f" — {detail}" if status != "PASS" and detail else ""))
failed = sum(1 for r in results if r[0] != "PASS")
print(f"RESULT {len(results) - failed}/{len(results)} PASS")
sys.exit(1 if failed else 0)
