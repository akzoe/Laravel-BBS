"""Compare the shared Laravel route registrations against the published OpenAPI paths."""
from pathlib import Path
import subprocess

import yaml

root = Path(__file__).resolve().parents[1]
# Pure-Python PyYAML installations do not ship the optional LibYAML bindings.
safe_loader = getattr(yaml, "CSafeLoader", yaml.SafeLoader)
spec = (root / "Docs/knowledge.openapi.yaml").read_text(encoding="utf-8")
paths = yaml.load(spec, Loader=safe_loader)["paths"]
# These routes are registered by the authenticated HTTP entry points, outside the shared router.
bootstrap = {"/api/v1/session", "/api/v1/sites", "/{site}/api/v1/admin/session"}
expected = set()
for path, item in paths.items():
    if path in bootstrap:
        continue
    if "$ref" in item:
        target = item["$ref"].removeprefix("#/paths/").replace("~1", "/").replace("~0", "~")
        item = paths[target]
    for verb in item.keys() & {"get", "post", "patch", "delete", "put", "options", "trace"}:
        expected.add(f"{verb.upper()} {path}")

actual = set(subprocess.check_output(
    ["php", root / "docker/check-knowledge.php", "--routes"], text=True
).splitlines())
if expected != actual:
    raise SystemExit(f"OpenAPI 缺失 {sorted(actual - expected)}，Laravel 缺失 {sorted(expected - actual)}")
print(f"PASS OpenAPI · {len(actual)} shared routes")
