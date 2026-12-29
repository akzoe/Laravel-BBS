"""Run the offline suite without agent instructions, then vary its structured inputs."""
from pathlib import Path
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile

root = Path(__file__).resolve().parents[1]


def worktree_vendor():
    listing = subprocess.check_output(["git", "worktree", "list", "--porcelain", "-z"], cwd=root)
    primary = Path(os.fsdecode(listing.split(b"\0", 1)[0].removeprefix(b"worktree "))) / "laravel"
    local = root / "laravel"
    for name in ("composer.json", "composer.lock"):
        if (local / name).read_bytes() != (primary / name).read_bytes():
            raise SystemExit(f"Different {name} in main worktree. Install dependencies in this checkout.")

    def packages(entries):
        return sorted((p["name"], p["version"], p.get("source", {}).get("reference"),
                       p.get("dist", {}).get("reference")) for p in entries)

    manifest = primary / "vendor/composer/installed.json"
    if not manifest.is_file():
        raise SystemExit("Missing main worktree dependencies. Run composer install --no-dev in laravel/.")
    installed = json.loads(manifest.read_bytes())
    lock = json.loads((local / "composer.lock").read_bytes())
    expected = lock["packages"] + (lock["packages-dev"] if installed["dev"] else [])
    if packages(installed["packages"]) != packages(expected):
        raise SystemExit("Main worktree dependencies do not match composer.lock. Reinstall dependencies.")
    return primary / "vendor"


def stage_vendor(source, target):
    # Composer resolves our own classes relative to vendor/composer. Keep that
    # directory local so Forum classes come from the scratch copy of laravel/src.
    target.mkdir()
    for path in source.iterdir():
        dest = target / path.name
        if not path.is_dir():
            shutil.copy2(path, dest)
        elif path.name == "composer":
            shutil.copytree(path, dest)
        else:
            try:
                dest.symlink_to(path, target_is_directory=True)
            except OSError:
                shutil.copytree(path, dest)


def verify(case, expected_error=None, *, args=()):
    result = subprocess.run(["docker/verify", *args], cwd=copy, stdout=subprocess.PIPE,
                            stderr=subprocess.STDOUT, text=True)
    if expected_error is None:
        passed = result.returncode == 0
    else:
        passed = result.returncode != 0 and expected_error in result.stdout
    if not passed:
        raise SystemExit(f"{case} (exit {result.returncode})\n{result.stdout}")
    print(f"PASS {case} (exit {result.returncode})")


if sys.argv[1:] not in ([], ["--worktree"]):
    raise SystemExit("Usage: docker/test-guidance.py [--worktree]")
worktree = bool(sys.argv[1:])
vendor = worktree_vendor() if worktree else root / "laravel/vendor"
(root / "tmp").mkdir(exist_ok=True)
with tempfile.TemporaryDirectory(dir=root / "tmp") as scratch:
    copy = Path(scratch)
    (copy / "tmp").mkdir()
    names = subprocess.check_output([
        "git", "ls-files", "-co", "--exclude-standard", "-z", "--",
        "docker", "laravel", "zhongkao", "Docs", "compose*.yaml", ".dockerignore", ".gitignore",
    ], cwd=root)
    for name in filter(None, names.split(b"\0")):
        path = Path(os.fsdecode(name))
        src = root / path
        if (not worktree and path.suffix in {".md", ".mdc"}) or not src.is_file():
            continue
        (copy / path).parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(src, copy / path)
    stage_vendor(vendor, copy / "laravel/vendor")
    if worktree:
        raise SystemExit(subprocess.call(["sh", "docker/verify", "offline"], cwd=copy))
    # Exercise both harmless changes in one full run. Restore the original
    # spec before testing each independent failure through the same entry point.
    spec = copy / "Docs/knowledge.openapi.yaml"
    original = spec.read_text()
    spec.write_text(original + "\n# description only\n")
    verify("无 Markdown、Cursor 规则和技能，接口只改注释")
    spec.write_text(original)
    boards = copy / "docker/check-properties-boards.php"
    moved = boards.with_suffix(".disabled")
    boards.rename(moved)
    verify("缺少已登记的属性检查", "missing=['check-properties-boards.php']")
    moved.rename(boards)
    unregistered = boards.with_name("check-properties-new.php")
    while unregistered.exists():
        unregistered = unregistered.with_suffix(".new.php")
    unregistered.write_text("<?php\n")
    verify("未登记的属性检查", f"unmapped=[{unregistered.name!r}]")
    unregistered.unlink()
    # Run the selector directly: the broader launch-content check would mask this regression.
    posts = copy / "Docs/100-site-posts.jsonl"
    with (root / "Docs/100-site-posts.jsonl").open() as source, posts.open("w") as subset:
        for line in source:
            if json.loads(line)["site"] != "zhongkao":
                subset.write(line)
    verify("缺少中考首发站", "Missing launch site zhongkao", args=("properties", "boards"))
    shutil.copy2(root / "Docs/100-site-posts.jsonl", posts)
    verify("恢复首发站", args=("properties", "boards"))
    groups = copy / "zhongkao/includes/board-groups.php"
    valid_groups = groups.read_text()
    entry = re.search(r'''(['"])coffee-t09\1''', valid_groups.partition("const BOARD_QUESTIONS")[0])
    if not entry:
        raise SystemExit("Missing coffee-t09 in BOARD_GROUPS mutation fixture")
    extension = "coffee-club-t01"
    while extension in valid_groups:
        extension = "new-" + extension
    for slug, expected in [("coffee-t00", "Unknown board coffee/coffee-t00"), (extension, None)]:
        extra = f"'{slug}', "
        if expected is None and "fresh" not in valid_groups:
            extra += "'fresh', "
        groups.write_text(valid_groups[:entry.start()] + extra + valid_groups[entry.start():])
        verify(f"新增栏目 {slug}", expected)
    groups.write_text(valid_groups)
    boost_config = copy / "laravel/config/boost.php"
    valid_config = boost_config.read_text()
    boost_config.write_text(valid_config + "\nfunction broken(\n")
    verify("Boost 配置语法错误", "laravel/config/boost.php")
    boost_config.write_text(valid_config)
    theme = copy / "zhongkao/assets/css/forum-theme.css"
    css = theme.read_text()
    theme.write_text(css.replace("--forum-ink:", "--forum-wrong:"))
    verify("移除主题变量", "FAIL design")
    theme.write_text(css)
    spec.write_text(original.replace("/{site}/api/v1/checkout:", "/{site}/api/v1/checkout-other:"))
    verify("更改接口路径", "GET /{site}/api/v1/checkout-other")
