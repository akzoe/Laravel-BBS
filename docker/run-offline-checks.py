"""Run the independent offline checks concurrently in their original order.

FORUM_VERIFY_JOBS=1..32 overrides the default of min(8, CPU count).
"""
from concurrent.futures import FIRST_COMPLETED, ThreadPoolExecutor, wait
from dataclasses import dataclass
import os
from pathlib import Path
import subprocess
import sys
from typing import Optional

from properties import validate_cases


ROOT = Path(__file__).resolve().parents[1]


@dataclass(frozen=True)
class Job:
    command: tuple[str, ...]
    label: Optional[str] = None


@dataclass(frozen=True)
class Result:
    code: int
    stdout: bytes
    stderr: bytes


def offline_jobs():
    validate_cases()
    jobs = [
        Job(("sh", "-c", "sh docker/verify syntax >/dev/null")),
        Job(("php", "docker/lint.php")),
    ]
    jobs.extend(
        Job(("php", path.relative_to(ROOT).as_posix()), path.relative_to(ROOT).as_posix())
        for path in sorted((ROOT / "docker").glob("check-*.php"))
        # The lint job already runs check-payment-proof.php in a separate PHP process.
        if path.name not in {"check-admin-fixtures.php", "check-design.php", "check-payment-proof.php"}
    )
    jobs.extend(
        Job(("python3", "-B", path.relative_to(ROOT).as_posix()))
        for path in sorted((ROOT / "docker").glob("check-*.py"))
        if path.name != "check-openapi.py"
    )
    return jobs


def worker_count():
    raw = os.environ.get("FORUM_VERIFY_JOBS")
    if raw is None:
        return min(8, os.cpu_count() or 1)
    try:
        value = int(raw)
    except ValueError:
        raise SystemExit("FORUM_VERIFY_JOBS must be an integer from 1 to 32") from None
    if not 1 <= value <= 32:
        raise SystemExit("FORUM_VERIFY_JOBS must be an integer from 1 to 32")
    return value


def run(job):
    try:
        process = subprocess.run(
            job.command,
            cwd=ROOT,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
        )
    except OSError as error:
        return Result(127, b"", f"{error}\n".encode())
    code = process.returncode if process.returncode >= 0 else 128 - process.returncode
    return Result(code, process.stdout or b"", process.stderr or b"")


def emit(job, result):
    if job.label is not None:
        sys.stdout.buffer.write((job.label + "\n").encode())
        sys.stdout.buffer.flush()
    sys.stderr.buffer.write(result.stderr)
    sys.stderr.buffer.flush()
    sys.stdout.buffer.write(result.stdout)
    sys.stdout.buffer.flush()


def main():
    jobs = offline_jobs()
    workers = min(worker_count(), len(jobs))
    pending = {}
    results = {}
    next_submit = 0
    next_emit = 0
    first_failure = None

    def submit_next(pool):
        nonlocal next_submit
        while first_failure is None and len(pending) < workers and next_submit < len(jobs):
            pending[pool.submit(run, jobs[next_submit])] = next_submit
            next_submit += 1

    with ThreadPoolExecutor(max_workers=workers) as pool:
        submit_next(pool)
        while pending:
            done, _ = wait(pending, return_when=FIRST_COMPLETED)
            for future in done:
                index = pending.pop(future)
                result = future.result()
                results[index] = result
                if result.code != 0 and (first_failure is None or index < first_failure):
                    first_failure = index
            while next_emit in results and (first_failure is None or next_emit <= first_failure):
                emit(jobs[next_emit], results[next_emit])
                next_emit += 1
            if first_failure is not None and next_emit > first_failure:
                break
            submit_next(pool)
    return results[first_failure].code if first_failure is not None else 0


if __name__ == "__main__":
    raise SystemExit(main())
