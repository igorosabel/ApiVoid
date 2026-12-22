#!/usr/bin/env python3

"""Validate ApiVoid using an isolated export of the committed source."""

import argparse
import hashlib
import json
import os
import subprocess
import sys
import tarfile
import tempfile

from pathlib import Path


SOURCE_ROOT = Path(__file__).resolve().parents[1]


def check(condition: bool, message: str) -> None:
    """Raise an explicit error when a validation requirement fails."""
    if not condition:
        raise RuntimeError(f"FAILED: {message}")


def run(
    title: str,
    command: list[str],
    cwd: Path,
    environment: dict[str, str],
) -> None:
    """Execute a validation step and stop on failure."""
    print(f"\n========== {title} ==========", flush=True)

    subprocess.run(
        command,
        cwd=cwd,
        env=environment,
        check=True,
    )


def capture(
    command: list[str],
    cwd: Path,
    environment: dict[str, str],
) -> str:
    """Execute a command and return its standard output."""
    result = subprocess.run(
        command,
        cwd=cwd,
        env=environment,
        check=True,
        stdout=subprocess.PIPE,
        text=True,
    )

    return result.stdout.strip()


def sha256(path: Path) -> str:
    """Calculate the SHA-256 digest of a regular file."""
    check(
        path.is_file() and not path.is_symlink(),
        f"Regular file required: {path.name}",
    )

    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").hexdigest()


def create_environment(
    working_root: Path,
    php_binary: Path,
    node_bin: Path,
) -> dict[str, str]:
    """Build a development-independent process environment."""
    home = working_root / "home"
    temporary = working_root / "tmp"
    composer_home = home / "composer"
    npm_cache = home / "npm-cache"

    for directory in (
        home,
        temporary,
        composer_home,
        npm_cache,
    ):
        directory.mkdir(mode=0o700)

    # npm requires separate paths for user and global configuration.
    npm_user_config = home / "npm-user.conf"
    npm_global_config = home / "npm-global.conf"

    npm_user_config.touch(mode=0o600, exist_ok=False)
    npm_global_config.touch(mode=0o600, exist_ok=False)

    return {
        "PATH": os.pathsep.join(
            [
                str(php_binary.parent),
                str(node_bin),
                "/usr/bin",
                "/bin",
            ]
        ),
        "HOME": str(home),
        "TMPDIR": str(temporary),
        "LANG": "C.UTF-8",
        "LC_ALL": "C.UTF-8",
        "TZ": "UTC",
        "COMPOSER_HOME": str(composer_home),
        "COMPOSER_NO_INTERACTION": "1",
        "NPM_CONFIG_CACHE": str(npm_cache),
        "NPM_CONFIG_USERCONFIG": str(npm_user_config),
        "NPM_CONFIG_GLOBALCONFIG": str(npm_global_config),
        "GIT_CONFIG_GLOBAL": "/dev/null",
        "GIT_CONFIG_NOSYSTEM": "1",
        "GIT_TERMINAL_PROMPT": "0",
    }


def export_source(
    working_root: Path,
    environment: dict[str, str],
) -> tuple[Path, str]:
    """Export the current committed source without Git history."""
    repository_root = capture(
        ["git", "rev-parse", "--show-toplevel"],
        SOURCE_ROOT,
        environment,
    )

    check(
        Path(repository_root).resolve() == SOURCE_ROOT,
        "Expected ApiVoid repository root",
    )

    subprocess.run(
        ["git", "diff", "--quiet", "HEAD", "--"],
        cwd=SOURCE_ROOT,
        env=environment,
        check=True,
    )

    commit = capture(
        ["git", "rev-parse", "HEAD"],
        SOURCE_ROOT,
        environment,
    )

    application = working_root / "application"
    application.mkdir(mode=0o700)

    archive = working_root / "source.tar"

    with archive.open("wb") as output:
        subprocess.run(
            ["git", "archive", "--format=tar", commit],
            cwd=SOURCE_ROOT,
            env=environment,
            stdout=output,
            check=True,
        )

    with tarfile.open(archive, "r") as source:
        members = source.getmembers()

        check(
            all(
                member.isfile() or member.isdir()
                for member in members
            ),
            "Archive contains only regular files and directories",
        )

        source.extractall(
            path=application,
            members=members,
            filter="data",
        )

    archive.unlink()

    return application, commit


def verify_clean_application(application: Path) -> None:
    """Reject private configuration and preinstalled dependencies."""
    forbidden = (
        "vendor",
        "node_modules",
        "ofw",
        ".tools",
        ".git",
        ".phpunit.cache",
        "auth.json",
        ".npmrc",
        ".env",
        "src/Config/Config.json",
    )

    for relative_path in forbidden:
        path = application / relative_path

        check(
            not path.exists() and not path.is_symlink(),
            f"Private or generated path absent: {relative_path}",
        )

    check(
        not list(application.glob(".env.*")),
        "Private environment files absent",
    )

    for path in (application / "src/Config").glob("Config_*.json"):
        check(
            path.name.endswith(".example.json"),
            "Only committed configuration templates are present",
        )

    for relative_path in (
        "composer.json",
        "composer.lock",
        "package.json",
        "package-lock.json",
        "phpunit.xml.dist",
        ".ofw-migrations.json",
        "public/index.php",
    ):
        check(
            (application / relative_path).is_file(),
            f"Required source file exists: {relative_path}",
        )


def snapshot_source(application: Path) -> dict[str, str]:
    """Record the digests of all exported source files."""
    return {
        str(path.relative_to(application)): sha256(path)
        for path in sorted(application.rglob("*"))
        if path.is_file()
    }


def verify_source_integrity(
    application: Path,
    snapshot: dict[str, str],
) -> None:
    """Ensure validation has not modified exported source files."""
    for relative_path, expected_digest in snapshot.items():
        path = application / relative_path

        check(
            sha256(path) == expected_digest,
            f"Exported source remains unchanged: {relative_path}",
        )

    print(
        f"PASS: {len(snapshot)} exported source files unchanged",
        flush=True,
    )


def lint_php(
    application: Path,
    php_binary: Path,
    environment: dict[str, str],
) -> None:
    """Check all application-owned PHP files."""
    print("\n========== PHP SYNTAX ==========", flush=True)

    files: list[Path] = []

    for directory in ("src", "tests", "scripts", "public"):
        files.extend(
            sorted((application / directory).rglob("*.php"))
        )

    files.append(application / "of")

    check(bool(files), "PHP source files discovered")

    for path in files:
        capture(
            [str(php_binary), "-l", str(path)],
            application,
            environment,
        )

    print(f"PASS: {len(files)} PHP files checked", flush=True)


def validate(
    application: Path,
    data_root: Path,
    php_binary: Path,
    composer_binary: Path,
    node_bin: Path,
    environment: dict[str, str],
) -> None:
    """Install dependencies and execute the isolated validation."""
    php = str(php_binary)
    composer = [php, str(composer_binary)]
    node = str(node_bin / "node")
    npm = str(node_bin / "npm")

    print("\n========== TOOL VERSIONS ==========", flush=True)

    for command in (
        [php, "--version"],
        composer + ["--version"],
        [node, "--version"],
        [npm, "--version"],
        [sys.executable, "--version"],
    ):
        print(
            capture(command, application, environment),
            flush=True,
        )

    package = json.loads(
        (application / "package.json").read_text(
            encoding="utf-8"
        )
    )

    check(
        capture(
            [node, "--version"],
            application,
            environment,
        ) == "v" + package["engines"]["node"],
        "Expected Node.js version",
    )

    check(
        capture(
            [npm, "--version"],
            application,
            environment,
        ) == package["engines"]["npm"],
        "Expected npm version",
    )

    run(
        "COMPOSER VALIDATION",
        composer + ["validate", "--strict"],
        application,
        environment,
    )

    run(
        "COMPOSER INSTALL",
        composer + [
            "install",
            "--no-interaction",
            "--prefer-dist",
            "--no-progress",
        ],
        application,
        environment,
    )

    run(
        "PHP PLATFORM REQUIREMENTS",
        composer + ["check-platform-reqs"],
        application,
        environment,
    )

    run(
        "NPM INSTALL",
        [npm, "ci", "--no-audit", "--no-fund"],
        application,
        environment,
    )

    lint_php(
        application,
        php_binary,
        environment,
    )

    run(
        "FORMAT CHECK",
        [npm, "run", "format:check"],
        application,
        environment,
    )

    local_config = application / "src/Config/Config.json"

    check(
        not local_config.exists()
        and not local_config.is_symlink(),
        "Application configuration absent before PHPUnit",
    )

    run(
        "PHPUNIT",
        composer + ["test"],
        application,
        environment,
    )

    check(
        not local_config.exists()
        and not local_config.is_symlink(),
        "PHPUnit leaves application configuration untouched",
    )

    run(
        "TEST PROFILE PROVISIONING",
        [
            php,
            "scripts/provision-config.php",
            "test",
            str(data_root),
        ],
        application,
        environment,
    )

    run(
        "TEST PROFILE VALIDATION",
        [php, "scripts/check-config.php", "test"],
        application,
        environment,
    )

    run(
        "CLI BOOTSTRAP",
        [php, "of", "version"],
        application,
        environment,
    )

    run(
        "PRIVATE STORAGE",
        [php, "scripts/check-storage.php", "test"],
        application,
        environment,
    )

    run(
        "HTTP BOUNDARY",
        [
            sys.executable,
            "scripts/check-http-boundary.py",
            "--php",
            php,
        ],
        application,
        environment,
    )

    storage_tmp = data_root / "test/storage/tmp"

    run(
        "NATIVE OLOG CONCURRENCY",
        [
            sys.executable,
            "scripts/check-olog-concurrency.py",
            "--php",
            php,
            "--storage-tmp",
            str(storage_tmp),
        ],
        application,
        environment,
    )


def main() -> int:
    """Create, validate and remove an independent application export."""
    parser = argparse.ArgumentParser(
        description="Validate an isolated ApiVoid application export."
    )

    parser.add_argument("--php", required=True, type=Path)
    parser.add_argument("--composer", required=True, type=Path)
    parser.add_argument("--node-bin", required=True, type=Path)

    args = parser.parse_args()

    check(
        os.geteuid() != 0,
        "Non-root execution required",
    )

    php_binary = args.php
    composer_binary = args.composer
    node_bin = args.node_bin

    for executable in (
        php_binary,
        composer_binary,
        node_bin / "node",
        node_bin / "npm",
    ):
        check(
            executable.is_absolute() and executable.is_file(),
            f"Absolute tool path required: {executable.name}",
        )

    os.umask(0o077)

    with tempfile.TemporaryDirectory(
        prefix="apivoid-validation-",
        dir="/tmp",
    ) as directory:
        working_root = Path(directory).resolve()

        environment = create_environment(
            working_root,
            php_binary,
            node_bin,
        )

        print("========== ISOLATED SOURCE ==========", flush=True)

        application, commit = export_source(
            working_root,
            environment,
        )

        data_root = working_root / "data"

        print(f"Source commit: {commit}", flush=True)

        verify_clean_application(application)

        print("PASS: Clean application export", flush=True)
        print("PASS: Private source configuration absent", flush=True)

        snapshot = snapshot_source(application)

        print(
            "Composer lock SHA-256: "
            + snapshot["composer.lock"],
            flush=True,
        )

        print(
            "npm lock SHA-256: "
            + snapshot["package-lock.json"],
            flush=True,
        )

        validate(
            application,
            data_root,
            php_binary,
            composer_binary,
            node_bin,
            environment,
        )

        print("\n========== SOURCE INTEGRITY ==========", flush=True)

        verify_source_integrity(
            application,
            snapshot,
        )

    check(
        not working_root.exists(),
        "Temporary validation directory removed",
    )

    print("\n========== FINAL RESULT ==========", flush=True)
    print("PASS: Isolated validation completed", flush=True)
    print("PASS: Exported source files preserved", flush=True)
    print("PASS: Temporary application and data removed", flush=True)
    print("PASS: No public application deployment", flush=True)

    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (RuntimeError, OSError, subprocess.SubprocessError) as error:
        print(f"ERROR: {error}", file=sys.stderr)
        raise SystemExit(1)
