#!/usr/bin/env python3

"""Check native Osumi Framework logging under concurrent writes."""

import argparse
import collections
import json
import os
import re
import stat
import subprocess
import tempfile
import time

from pathlib import Path


APPLICATION_ROOT = Path(__file__).resolve().parents[1]
WRITER = APPLICATION_ROOT / "scripts" / "probes" / "olog-writer.php"

MAX_LOG_SIZE = 1024 * 1024
PAYLOAD_SIZE = 8192

LOG_PATTERN = re.compile(
    rb"^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]"
    rb" - \[INFO\]"
    rb" - \[OLogProbe\]"
    rb" - \[olog-writer\.php - \d+\]"
    rb" - VOID-OLOG-PROBE worker=(\d+) seq=(\d+)"
    rb" payload=([A-E]+)$"
)


def check(condition: bool, message: str) -> None:
    """Raise a diagnostic error when a probe requirement fails."""
    if not condition:
        raise RuntimeError(f"FAILED: {message}")


def verify_private_directory(path: Path) -> None:
    """Verify ownership and permissions of a private directory."""
    metadata = path.lstat()

    check(path.is_dir(), "Private directory exists")

    check(
        path.resolve() == path,
        "Directory path is canonical",
    )

    check(
        metadata.st_uid == os.geteuid(),
        "Private directory ownership",
    )

    check(
        stat.S_IMODE(metadata.st_mode) == 0o700,
        "Private directory permissions",
    )


def stop_processes(processes: list[subprocess.Popen]) -> None:
    """Stop only the child processes created by this probe."""
    for process in processes:
        if process.poll() is None:
            process.terminate()

    for process in processes:
        try:
            process.communicate(timeout=3)
        except subprocess.TimeoutExpired:
            process.kill()
            process.communicate()


def run_wave(
    php_binary: str,
    fixture: Path,
    workers: dict[int, int],
) -> list[dict]:
    """Start synchronized native OLog writer processes."""
    processes: list[subprocess.Popen] = []
    results: list[dict] = []

    gate = fixture / "start"

    check(not gate.exists(), "Initial start gate is absent")

    try:
        for worker_id, count in workers.items():
            ready = fixture / f"ready-{worker_id}"

            check(not ready.exists(), "Writer ready file is absent")

            process = subprocess.Popen(
                [
                    php_binary,
                    str(WRITER),
                    str(fixture),
                    str(worker_id),
                    str(count),
                    str(PAYLOAD_SIZE),
                ],
                cwd=APPLICATION_ROOT,
                stdin=subprocess.DEVNULL,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
            )

            processes.append(process)

        deadline = time.monotonic() + 10

        while True:
            for process in processes:
                check(
                    process.poll() is None,
                    "Writer exited before the start gate",
                )

            if all(
                (fixture / f"ready-{worker_id}").is_file()
                for worker_id in workers
            ):
                break

            check(
                time.monotonic() < deadline,
                "Writer startup deadline",
            )

            time.sleep(0.005)

        # Release all initialized writers together.
        with gate.open("x", encoding="utf-8") as handle:
            handle.write("start")

        for process in processes:
            output, errors = process.communicate(timeout=30)

            check(
                process.returncode == 0,
                "Writer process completed successfully",
            )

            check(
                errors == "",
                "No unexpected writer diagnostics",
            )

            result = json.loads(output)

            worker_id = result["worker"]

            check(
                worker_id in workers,
                "Known writer identity",
            )

            check(
                result["attempted"] == workers[worker_id],
                "Expected writer request count",
            )

            check(
                result["accepted"]
                + result["rejected"]
                + result["exceptions"]
                == result["attempted"],
                "Writer totals are consistent",
            )

            results.append(result)

        check(
            {result["worker"] for result in results}
            == set(workers),
            "All expected writers returned results",
        )

        return results

    finally:
        stop_processes(processes)

        if gate.exists():
            gate.unlink()


def verify_logs(
    fixture: Path,
    expected_workers: dict[int, int],
    results: list[dict],
) -> bool:
    """Compare every stored log record against the expected records."""
    expected = {
        (worker_id, sequence)
        for worker_id, count in expected_workers.items()
        for sequence in range(1, count + 1)
    }

    observed: collections.Counter = collections.Counter()

    invalid_lines = 0
    oversized_files = 0
    unexpected_files = 0

    allowed_names = {
        "olog-probe.log",
        "olog-probe_1.log",
        "olog-probe_2.log",
        "olog-probe_3.log",
    }

    log_directory = fixture / "logs"

    files = sorted(log_directory.glob("*.log"))

    for path in files:
        if path.name not in allowed_names:
            unexpected_files += 1

        size = path.stat().st_size

        print(f"  {path.name}: {size} bytes")

        if size > MAX_LOG_SIZE:
            oversized_files += 1

        with path.open("rb") as handle:
            for raw_line in handle:
                if not raw_line.endswith(b"\n"):
                    invalid_lines += 1
                    continue

                match = LOG_PATTERN.fullmatch(raw_line[:-1])

                if match is None:
                    invalid_lines += 1
                    continue

                worker_id = int(match.group(1))
                sequence = int(match.group(2))
                payload = match.group(3)

                if worker_id not in range(5):
                    invalid_lines += 1
                    continue

                expected_payload = bytes(
                    [65 + worker_id],
                ) * PAYLOAD_SIZE

                if payload != expected_payload:
                    invalid_lines += 1
                    continue

                observed[(worker_id, sequence)] += 1

    missing = expected.difference(observed)

    duplicates = sum(
        max(0, count - 1)
        for count in observed.values()
    )

    unexpected = set(observed).difference(expected)

    attempted = sum(
        result["attempted"]
        for result in results
    )

    accepted = sum(
        result["accepted"]
        for result in results
    )

    rejected = sum(
        result["rejected"]
        for result in results
    )

    warnings = sum(
        result["warnings"]
        for result in results
    )

    exceptions = sum(
        result["exceptions"]
        for result in results
    )

    versions = {
        result["version"]
        for result in results
    }

    check(
        len(versions) == 1,
        "All writers use the same framework version",
    )

    version = next(iter(versions))

    print()
    print(f"Framework version: {version}")
    print(f"Expected messages: {len(expected)}")
    print(f"Attempted writes: {attempted}")
    print(f"Accepted writes: {accepted}")
    print(f"Rejected writes: {rejected}")
    print(f"Writer warnings: {warnings}")
    print(f"Writer exceptions: {exceptions}")
    print(f"Recovered records: {sum(observed.values())}")
    print(f"Missing messages: {len(missing)}")
    print(f"Duplicate messages: {duplicates}")
    print(f"Unexpected messages: {len(unexpected)}")
    print(f"Invalid lines: {invalid_lines}")
    print(f"Oversized files: {oversized_files}")
    print(f"Unexpected log files: {unexpected_files}")

    if missing:
        print(
            "First missing identities:",
            sorted(missing)[:10],
        )

    valid = (
        attempted == len(expected)
        and accepted == len(expected)
        and not missing
        and not duplicates
        and not unexpected
        and invalid_lines == 0
        and rejected == 0
        and warnings == 0
        and exceptions == 0
        and oversized_files == 0
        and unexpected_files == 0
    )

    if valid:
        print("PASS: All log records preserved")
    else:
        print("FAIL: Native OLog deviations detected")

    return valid


def run_scenario(
    php_binary: str,
    working_root: Path,
    name: str,
    seed: dict[int, int],
    writers: dict[int, int],
) -> bool:
    """Run an independent logging scenario."""
    print(f"\n========== {name.upper()} ==========", flush=True)

    fixture = working_root / name

    fixture.mkdir(mode=0o700)
    (fixture / "logs").mkdir(mode=0o700)

    expected_workers = seed | writers

    expected_count = sum(expected_workers.values())

    # Conservative upper estimate for each log line.
    estimated_bytes = expected_count * (PAYLOAD_SIZE + 256)

    check(
        estimated_bytes < 3 * MAX_LOG_SIZE,
        "Scenario fits within the nominal log retention capacity",
    )

    results: list[dict] = []

    if seed:
        results.extend(
            run_wave(
                php_binary,
                fixture,
                seed,
            ),
        )

    results.extend(
        run_wave(
            php_binary,
            fixture,
            writers,
        ),
    )

    return verify_logs(
        fixture,
        expected_workers,
        results,
    )


def main() -> int:
    """Run control and concurrent OLog scenarios."""
    parser = argparse.ArgumentParser(
        description="Verify native OLog concurrency.",
    )

    parser.add_argument("--php", required=True)
    parser.add_argument("--storage-tmp", required=True)

    args = parser.parse_args()

    check(
        os.geteuid() != 0,
        "Non-root execution",
    )

    os.umask(0o077)

    php_binary = Path(args.php)

    check(
        php_binary.is_absolute() and php_binary.is_file(),
        "Absolute PHP binary path",
    )

    check(
        WRITER.is_file(),
        "Native writer script exists",
    )

    storage_tmp = Path(args.storage_tmp)

    check(
        storage_tmp.is_absolute(),
        "Absolute temporary storage path",
    )

    check(
        storage_tmp.name == "tmp"
        and storage_tmp.parent.name == "storage",
        "Expected profile temporary storage directory",
    )

    verify_private_directory(storage_tmp)

    outcomes: dict[str, bool] = {}

    with tempfile.TemporaryDirectory(
        prefix="apivoid-olog-",
        dir=storage_tmp,
    ) as directory:
        working_root = Path(directory).resolve()

        outcomes["serial"] = run_scenario(
            str(php_binary),
            working_root,
            "serial",
            {0: 120},
            {1: 128},
        )

        if not outcomes["serial"]:
            print(
                "\nSTOP: Sequential control failed.",
            )

            return 2

        outcomes["cold"] = run_scenario(
            str(php_binary),
            working_root,
            "cold",
            {},
            {
                1: 16,
                2: 16,
                3: 16,
                4: 16,
            },
        )

        for number in range(1, 4):
            name = f"rotation-{number}"

            outcomes[name] = run_scenario(
                str(php_binary),
                working_root,
                name,
                {0: 120},
                {
                    1: 32,
                    2: 32,
                    3: 32,
                    4: 32,
                },
            )

    print("\n========== FINAL RESULT ==========")

    for name, result in outcomes.items():
        status = "PASS" if result else "FAIL"

        print(f"{name}: {status}")

    print("PASS: Temporary fixtures removed")
    print("PASS: Writer processes stopped")

    if all(outcomes.values()):
        print("PASS: No native OLog deviations observed")

        return 0

    print("FAIL: Native OLog deviations reproduced")

    return 2


if __name__ == "__main__":
    raise SystemExit(main())
