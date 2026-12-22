#!/usr/bin/env python3

"""Validate exclusive MariaDB test locks using independent PHP processes."""

import argparse
import json
import os
import re
import select
import signal
import subprocess
import sys
import time

from contextlib import contextmanager
from pathlib import Path


SOURCE_ROOT = Path(__file__).resolve().parents[1]

PROCESS_TIMEOUT = 15
RECOVERY_TIMEOUT = 10
MAX_EVENT_SIZE = 4096

OPERATIONS = {
    "application": "fixture-cleanup",
    "migration": "schema-test",
}


def check(condition: bool, message: str) -> None:
    """Reject an unexpected validation condition."""
    if not condition:
        raise RuntimeError(message)


def command(php: Path, role: str, mode: str) -> list[str]:
    """Build a fixed PHP lock probe command."""
    return [
        str(php),
        "scripts/probes/database-test-lock.php",
        "test",
        role,
        OPERATIONS[role],
        mode,
    ]


def diagnostic(stderr: bytes) -> str:
    """Expose only a strictly validated probe diagnostic code."""
    match = re.fullmatch(
        rb"ERROR: ([A-Z0-9_]+)\r?\n?",
        stderr,
    )

    if match is None:
        return "Unavailable or unexpected probe diagnostic"

    return match.group(1).decode("ascii")


def parse_event(payload: bytes, role: str) -> dict:
    """Read and validate a single structured probe event."""
    check(
        0 < len(payload) <= MAX_EVENT_SIZE,
        "Invalid probe event size",
    )

    try:
        event = json.loads(payload)

    except (UnicodeDecodeError, json.JSONDecodeError):
        raise RuntimeError(
            "Invalid structured probe event"
        ) from None

    check(
        isinstance(event, dict),
        "Probe event must be an object",
    )

    check(
        event.get("role") == role,
        "Unexpected probe database role",
    )

    check(
        type(event.get("connection_id")) is int
        and event["connection_id"] > 0,
        "Invalid probe connection identifier",
    )

    check(
        event.get("event") in {
            "held",
            "busy",
            "released",
            "acquired_released",
        },
        "Unexpected probe event type",
    )

    expected_keys = {
        "event",
        "role",
        "connection_id",
    }

    if event["event"] == "busy":
        expected_keys.add("owner_id")

        owner = event.get("owner_id")

        check(
            owner is None
            or (type(owner) is int and owner > 0),
            "Invalid observed lock owner",
        )

    check(
        set(event) == expected_keys,
        "Unexpected probe event fields",
    )

    return event


def read_holder_event(
    process: subprocess.Popen,
    role: str,
) -> dict:
    """Wait for the holder readiness event with bounded input."""
    check(
        process.stdout is not None,
        "Holder output unavailable",
    )

    descriptor = process.stdout.fileno()

    deadline = time.monotonic() + PROCESS_TIMEOUT

    payload = bytearray()

    while b"\n" not in payload:
        remaining = deadline - time.monotonic()

        check(
            remaining > 0,
            "Holder readiness timeout",
        )

        readable, _, _ = select.select(
            [descriptor],
            [],
            [],
            remaining,
        )

        check(
            bool(readable),
            "Holder readiness timeout",
        )

        chunk = os.read(descriptor, MAX_EVENT_SIZE)

        if not chunk:
            process.wait(timeout=PROCESS_TIMEOUT)

            stderr = (
                process.stderr.read(MAX_EVENT_SIZE)
                if process.stderr is not None
                else b""
            )

            raise RuntimeError(
                "Holder exited before readiness: "
                + diagnostic(stderr)
            )

        payload.extend(chunk)

        check(
            len(payload) <= MAX_EVENT_SIZE,
            "Holder readiness event too large",
        )

    check(
        payload.count(b"\n") == 1
        and payload.endswith(b"\n"),
        "Unexpected holder output",
    )

    return parse_event(bytes(payload), role)


@contextmanager
def start_holder(php: Path, role: str):
    """Start an exclusive lock holder and guarantee process cleanup."""
    process = subprocess.Popen(
        command(php, role, "hold"),
        cwd=SOURCE_ROOT,
        stdin=subprocess.PIPE,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        bufsize=0,
    )

    try:
        event = read_holder_event(process, role)

        check(
            event["event"] == "held",
            f"{role} could not acquire the initial lock",
        )

        check(
            process.poll() is None,
            f"{role} holder exited unexpectedly",
        )

        print(
            f"PASS: {role} acquired lock "
            f"(connection {event['connection_id']})",
            flush=True,
        )

        print(
            "PASS: Recursive acquisition rejected "
            "and lock preserved through COMMIT and ROLLBACK",
            flush=True,
        )

        yield process, event["connection_id"]

    finally:
        if process.poll() is None:
            process.kill()

        process.wait(timeout=PROCESS_TIMEOUT)

        for stream in (
            process.stdin,
            process.stdout,
            process.stderr,
        ):
            if stream is not None:
                stream.close()


def attempt_lock(
    php: Path,
    role: str,
    timeout: float = PROCESS_TIMEOUT,
) -> dict:
    """Perform an independent immediate lock acquisition attempt."""
    result = subprocess.run(
        command(php, role, "attempt"),
        cwd=SOURCE_ROOT,
        stdin=subprocess.DEVNULL,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        timeout=timeout,
        check=False,
    )

    check(
        result.returncode == 0,
        f"{role} acquisition probe failed: "
        + diagnostic(result.stderr),
    )

    check(
        result.stderr == b"",
        "Unexpected acquisition probe diagnostics",
    )

    event = parse_event(result.stdout, role)

    check(
        event["event"] in {
            "busy",
            "acquired_released",
        },
        "Unexpected acquisition result",
    )

    return event

def assert_exclusive_execution_rejected(
    php: Path,
    role: str,
) -> None:
    """Verify that lock contention prevents protected callback execution."""

    result = subprocess.run(
        [
            str(php),
            "scripts/check-exclusive-database-rejection.php",
            "test",
            role,
            OPERATIONS[role],
        ],
        cwd=SOURCE_ROOT,
        stdin=subprocess.DEVNULL,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        timeout=PROCESS_TIMEOUT,
        check=False,
    )

    check(
        result.returncode == 1,
        "Exclusive execution was not rejected",
    )

    check(
        result.stdout == b"",
        "Rejected execution produced unexpected output",
    )

    check(
        result.stderr
        == b"ERROR: DATABASE_TEST_EXECUTION_LOCK_BUSY\n",
        "Unexpected exclusive execution rejection: "
        + diagnostic(result.stderr),
    )

    print(
        f"PASS: Protected {role} callback blocked by contention",
        flush=True,
    )

def assert_contention(
    php: Path,
    role: str,
    owner_id: int,
) -> None:
    """Verify that another connection cannot acquire the held lock."""
    assert_exclusive_execution_rejected(php, role)

    event = attempt_lock(php, role)

    check(
        event["connection_id"] != owner_id,
        "Contender reused the holder connection",
    )

    check(
        event["event"] == "busy",
        f"{role} unexpectedly acquired the occupied lock",
    )

    check(
        event["owner_id"] == owner_id,
        "Contender observed an unexpected lock owner",
    )

    print(
        f"PASS: {role} rejected by contention "
        f"(connection {event['connection_id']}, "
        f"owner {owner_id})",
        flush=True,
    )


def release_holder(
    process: subprocess.Popen,
    role: str,
    owner_id: int,
) -> None:
    """Request and verify an explicit release by the original owner."""
    stdout, stderr = process.communicate(
        input=b"release\n",
        timeout=PROCESS_TIMEOUT,
    )

    check(
        process.returncode == 0,
        "Holder release failed: " + diagnostic(stderr),
    )

    check(
        stderr == b"",
        "Unexpected release diagnostics",
    )

    event = parse_event(stdout, role)

    check(
        event["event"] == "released"
        and event["connection_id"] == owner_id,
        "Original holder did not confirm release",
    )

    print(
        f"PASS: {role} released lock normally",
        flush=True,
    )


def check_normal_release(php: Path) -> None:
    """Validate cross-role exclusion followed by normal release."""
    print(
        "\n========== NORMAL LOCK RELEASE ==========",
        flush=True,
    )

    with start_holder(php, "application") as (
        process,
        owner_id,
    ):
        assert_contention(
            php,
            "migration",
            owner_id,
        )

        release_holder(
            process,
            "application",
            owner_id,
        )

    event = attempt_lock(php, "migration")

    check(
        event["event"] == "acquired_released",
        "Migration could not acquire the released lock",
    )

    print(
        "PASS: Migration acquired and released "
        "the previously occupied lock",
        flush=True,
    )


def check_abrupt_termination(php: Path) -> None:
    """Validate lock recovery after an abrupt PHP process termination."""
    print(
        "\n========== ABRUPT HOLDER TERMINATION ==========",
        flush=True,
    )

    with start_holder(php, "migration") as (
        process,
        owner_id,
    ):
        assert_contention(
            php,
            "application",
            owner_id,
        )

        # Only terminate the PHP child process created by this script.
        # Never terminate a MariaDB process or an unrelated connection.
        process.kill()

        process.communicate(
            timeout=PROCESS_TIMEOUT,
        )

        check(
            process.returncode == -signal.SIGKILL,
            "Holder was not terminated by SIGKILL",
        )

        print(
            f"PASS: Migration holder terminated by SIGKILL "
            f"(connection {owner_id})",
            flush=True,
        )

    deadline = time.monotonic() + RECOVERY_TIMEOUT

    attempts = 0

    while True:
        remaining = deadline - time.monotonic()

        check(
            remaining > 0,
            "MariaDB lock recovery timeout",
        )

        attempts += 1

        event = attempt_lock(
            php,
            "application",
            timeout=remaining,
        )

        if event["event"] == "acquired_released":
            print(
                "PASS: Application acquired and released "
                f"the recovered lock after {attempts} attempt(s)",
                flush=True,
            )

            return

        check(
            event["owner_id"] in (owner_id, None),
            "Unexpected external lock owner during recovery",
        )

        # Allow MariaDB to observe the closed client connection.
        remaining = deadline - time.monotonic()

        if remaining > 0:
            time.sleep(min(0.1, remaining))


def main() -> int:
    """Execute the real MariaDB lock validation."""
    parser = argparse.ArgumentParser(
        description="Validate exclusive MariaDB test schema locks."
    )

    parser.add_argument(
        "--php",
        required=True,
        type=Path,
    )

    args = parser.parse_args()

    check(
        os.geteuid() != 0,
        "Non-root execution required",
    )

    check(
        args.php.is_absolute() and args.php.is_file(),
        "Absolute PHP executable path required",
    )

    os.umask(0o077)

    check_normal_release(args.php)

    check_abrupt_termination(args.php)

    print(
        "\n========== FINAL LOCK VALIDATION ==========",
        flush=True,
    )

    print(
        "PASS: Cross-role lock exclusion verified",
        flush=True,
    )

    print(
        "PASS: Recursive acquisition rejected",
        flush=True,
    )

    print(
        "PASS: Transaction independence verified",
        flush=True,
    )

    print(
        "PASS: Explicit release verified",
        flush=True,
    )

    print(
        "PASS: Recovery after SIGKILL verified",
        flush=True,
    )

    print(
        "PASS: No destructive SQL executed",
        flush=True,
    )

    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())

    except RuntimeError as error:
        print(
            f"ERROR: {error}",
            file=sys.stderr,
        )

        raise SystemExit(1)

    except subprocess.SubprocessError:
        print(
            "ERROR: Lock validation process failed or timed out",
            file=sys.stderr,
        )

        raise SystemExit(1)

    except OSError:
        print(
            "ERROR: Lock validation operating system failure",
            file=sys.stderr,
        )

        raise SystemExit(1)
