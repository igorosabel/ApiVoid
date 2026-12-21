#!/usr/bin/env python3

"""Verify the closed ApiVoid HTTP boundary using loopback servers."""

import argparse
import http.client
import json
import os
import re
import shutil
import socket
import subprocess
import tempfile
import time
import uuid

from datetime import datetime
from pathlib import Path


APPLICATION_ROOT = Path(__file__).resolve().parents[1]

EXPECTED_ERROR = {
    "code": "SERVICE_UNAVAILABLE",
    "message": "Service unavailable.",
    "details": {},
}

SERVER_TIME_PATTERN = re.compile(
    r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$"
)

CLIENT_REQUEST_ID = "00000000-0000-4000-8000-000000000001"
CLIENT_MARKER = "APIVOID_UNTRUSTED_TEST_INPUT"

REQUESTS = [
    ("GET", "/", None),
    ("GET", "/api/v1/game/player", None),
    ("GET", "/?environment=production", None),
    ("GET", "/src/Config/Config.json", None),
    (
        "POST",
        "/api/v1/auth/login",
        json.dumps({"input": CLIENT_MARKER}),
    ),
    ("OPTIONS", "/api/v1/game/player", None),
    ("HEAD", "/", None),
]


def check(condition: bool, message: str) -> None:
    """Raise an explicit error when a verification fails."""
    if not condition:
        raise RuntimeError(f"FAILED: {message}")


def reserve_port() -> int:
    """Select an available loopback TCP port."""
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


def wait_for_server(
    process: subprocess.Popen,
    port: int,
    server_log: Path,
) -> None:
    """Wait for the temporary PHP server to start."""
    deadline = time.monotonic() + 10

    while time.monotonic() < deadline:
        check(
            process.poll() is None,
            "Temporary PHP server exited unexpectedly",
        )

        log_content = server_log.read_text(
            encoding="utf-8",
            errors="replace",
        )

        if f"http://127.0.0.1:{port}" in log_content:
            try:
                with socket.create_connection(
                    ("127.0.0.1", port),
                    timeout=0.2,
                ):
                    return
            except OSError:
                pass

        time.sleep(0.05)

    raise RuntimeError("FAILED: PHP server startup timeout")


def verify_request(
    port: int,
    method: str,
    path: str,
    payload: str | None,
) -> str:
    """Verify one closed HTTP response and return its request ID."""
    connection = http.client.HTTPConnection(
        "127.0.0.1",
        port,
        timeout=5,
    )

    try:
        connection.request(
            method,
            path,
            body=payload,
            headers={
                "Content-Type": "application/json",
                "X-Request-ID": CLIENT_REQUEST_ID,
                "X-Void-Client": "game",
                "Origin": "https://void.osumi.es",
            },
        )

        response = connection.getresponse()
        body = response.read()

        check(response.status == 503, "HTTP status is 503")

        check(
            response.getheader("Content-Type")
            == "application/json; charset=utf-8",
            "JSON content type",
        )

        check(
            response.getheader("Cache-Control") == "no-store",
            "Cache disabled",
        )

        check(
            response.getheader("X-Content-Type-Options") == "nosniff",
            "MIME sniffing disabled",
        )

        check(
            response.getheader("X-Robots-Tag") == "noindex, nofollow",
            "Indexing disabled",
        )

        check(
            response.getheader("X-Powered-By") is None,
            "PHP identification header not exposed",
        )

        check(
            response.getheader("Access-Control-Allow-Origin") is None,
            "CORS access not granted",
        )

        check(
            response.getheader("Set-Cookie") is None,
            "No session cookie created",
        )

        request_id = response.getheader("X-Request-ID")

        check(request_id is not None, "Request ID present")

        parsed_id = uuid.UUID(request_id)

        check(parsed_id.version == 4, "Request ID is UUID v4")

        check(
            str(parsed_id) == request_id,
            "Canonical UUID representation",
        )

        check(
            request_id != CLIENT_REQUEST_ID,
            "Client request ID not trusted",
        )

        if method == "HEAD":
            check(body == b"", "HEAD response has no body")
            return request_id

        data = json.loads(body)

        check(
            set(data.keys()) == {"error", "meta"},
            "Exact error response envelope",
        )

        check(
            data["error"] == EXPECTED_ERROR,
            "Safe generic error",
        )

        check(
            set(data["meta"].keys()) == {"requestId", "serverTime"},
            "Exact response metadata",
        )

        check(
            data["meta"]["requestId"] == request_id,
            "Header and body correlation match",
        )

        server_time = data["meta"]["serverTime"]

        check(
            SERVER_TIME_PATTERN.fullmatch(server_time) is not None,
            "UTC timestamp with millisecond precision",
        )

        datetime.fromisoformat(server_time)

        check(
            CLIENT_MARKER.encode() not in body,
            "Untrusted request content not reflected",
        )

        return request_id

    finally:
        connection.close()


def verify_application(
    php_binary: str,
    application_root: Path,
    working_root: Path,
    label: str,
    expect_bootstrap_failure: bool,
) -> None:
    """Start, verify and stop one isolated HTTP server."""
    print(f"\n========== {label} ==========", flush=True)

    port = reserve_port()

    server_log = working_root / f"{label}-server.log"
    error_log = working_root / f"{label}-error.log"

    public_root = application_root / "public"
    front_controller = public_root / "index.php"

    environment = os.environ.copy()
    environment.pop("PHP_CLI_SERVER_WORKERS", None)

    request_ids: list[str] = []

    with server_log.open("wb") as output:
        process = subprocess.Popen(
            [
                php_binary,
                "-d",
                "display_errors=1",
                "-d",
                "display_startup_errors=1",
                "-d",
                "log_errors=1",
                "-d",
                "expose_php=1",
                "-d",
                f"error_log={error_log}",
                "-S",
                f"127.0.0.1:{port}",
                "-t",
                str(public_root),
                str(front_controller),
            ],
            cwd=application_root,
            env=environment,
            stdout=output,
            stderr=subprocess.STDOUT,
        )

        try:
            wait_for_server(process, port, server_log)

            for method, path, payload in REQUESTS:
                request_id = verify_request(port, method, path, payload)

                check(
                    request_id not in request_ids,
                    "Request IDs are unique",
                )

                request_ids.append(request_id)

                print(f"PASS: {method} {path}", flush=True)

        finally:
            if process.poll() is None:
                process.terminate()

                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait()

    diagnostics = ""

    if error_log.exists():
        diagnostics = error_log.read_text(
            encoding="utf-8",
            errors="replace",
        )

    lines = diagnostics.splitlines()

    if expect_bootstrap_failure:
        expected_messages = [
            f"APIVOID_HTTP_BOOTSTRAP_FAILED request_id={request_id}"
            for request_id in request_ids
        ]

        check(
            len(lines) == len(expected_messages),
            "Only sanitized bootstrap failures recorded",
        )

        for message in expected_messages:
            check(
                any(line.endswith(message) for line in lines),
                "Failure diagnosis correlated with request",
            )

        print("PASS: Sanitized bootstrap failure diagnostics")
    else:
        check(
            diagnostics == "",
            "No unexpected application diagnostics",
        )

        print("PASS: Application initialized without errors")

    print("PASS: Temporary server stopped")


def create_fixture(
    root: Path,
    with_vendor: bool,
) -> None:
    """Create an intentionally incomplete synthetic application."""
    public_root = root / "public"
    public_root.mkdir(parents=True, mode=0o700)

    shutil.copyfile(
        APPLICATION_ROOT / "public" / "index.php",
        public_root / "index.php",
    )

    if with_vendor:
        (root / "vendor").symlink_to(
            APPLICATION_ROOT / "vendor",
            target_is_directory=True,
        )


def main() -> None:
    """Verify the real application and both negative fixtures."""
    parser = argparse.ArgumentParser(
        description="Verify the closed ApiVoid HTTP boundary.",
    )

    parser.add_argument("--php", required=True)
    args = parser.parse_args()

    php_binary = Path(args.php)

    check(php_binary.is_absolute(), "Absolute PHP binary path")
    check(php_binary.is_file(), "PHP binary exists")
    check(os.geteuid() != 0, "Non-root execution")

    os.umask(0o077)

    with tempfile.TemporaryDirectory(
        prefix="apivoid-http-boundary-",
    ) as directory:
        working_root = Path(directory).resolve()

        missing_config = working_root / "missing-config"
        missing_vendor = working_root / "missing-vendor"

        create_fixture(missing_config, with_vendor=True)
        create_fixture(missing_vendor, with_vendor=False)

        verify_application(
            str(php_binary),
            APPLICATION_ROOT,
            working_root,
            "VALID_CONFIGURATION",
            expect_bootstrap_failure=False,
        )

        verify_application(
            str(php_binary),
            missing_config,
            working_root,
            "MISSING_CONFIGURATION",
            expect_bootstrap_failure=True,
        )

        verify_application(
            str(php_binary),
            missing_vendor,
            working_root,
            "MISSING_VENDOR",
            expect_bootstrap_failure=True,
        )

    total_requests = len(REQUESTS) * 3

    print(f"\n========== RESULT ==========")
    print(f"PASS: {total_requests} HTTP requests verified")
    print("PASS: All temporary servers stopped")
    print("PASS: Temporary fixtures removed")
    print("PASS: HTTP admission remains closed")


if __name__ == "__main__":
    main()
