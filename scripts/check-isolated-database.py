#!/usr/bin/env python3

"""Provision and validate an isolated ApiVoid test database profile."""

import argparse
import getpass
import os
import runpy
import stat
import subprocess
import sys
import tempfile
import warnings

from pathlib import Path


SOURCE_ROOT = Path(__file__).resolve().parents[1]

# Reuse the existing isolated source validation infrastructure.
TOOLS = runpy.run_path(
    str(SOURCE_ROOT / "scripts/check-isolated-validation.py")
)

check = TOOLS["check"]
run = TOOLS["run"]
create_environment = TOOLS["create_environment"]
export_source = TOOLS["export_source"]
verify_clean_application = TOOLS["verify_clean_application"]
snapshot_source = TOOLS["snapshot_source"]
verify_source_integrity = TOOLS["verify_source_integrity"]


def entry_exists(path: Path) -> bool:
    """Check whether a filesystem entry exists, including dangling links."""
    return os.path.lexists(path)


def assert_private_directory(path: Path) -> None:
    """Verify ownership, permissions and canonical directory identity."""
    metadata = path.lstat()

    check(
        path.resolve(strict=True) == path
        and stat.S_ISDIR(metadata.st_mode)
        and stat.S_IMODE(metadata.st_mode) == 0o700
        and metadata.st_uid == os.geteuid(),
        "Private configuration directory required",
    )


def read_private_file(path: Path) -> bytes:
    """Read a private regular file without following its final symlink."""
    before = path.lstat()

    check(
        path.resolve(strict=True) == path
        and stat.S_ISREG(before.st_mode)
        and stat.S_IMODE(before.st_mode) == 0o600
        and before.st_uid == os.geteuid()
        and before.st_nlink == 1
        and 0 < before.st_size <= 65536,
        "Private regular configuration file required",
    )

    descriptor = os.open(
        path,
        os.O_RDONLY | os.O_NOFOLLOW,
    )

    with os.fdopen(descriptor, "rb") as file:
        opened = os.fstat(file.fileno())

        check(
            before.st_dev == opened.st_dev
            and before.st_ino == opened.st_ino
            and before.st_mode == opened.st_mode
            and before.st_uid == opened.st_uid
            and before.st_nlink == opened.st_nlink
            and before.st_size == opened.st_size
            and before.st_mtime_ns == opened.st_mtime_ns
            and before.st_ctime_ns == opened.st_ctime_ns,
            "Private configuration file identity unchanged",
        )

        content = file.read(65537)

        after = os.fstat(file.fileno())

    current = path.lstat()

    check(
        len(content) == opened.st_size
        and after.st_dev == opened.st_dev
        and after.st_ino == opened.st_ino
        and after.st_mode == opened.st_mode
        and after.st_uid == opened.st_uid
        and after.st_nlink == opened.st_nlink
        and after.st_size == opened.st_size
        and after.st_mtime_ns == opened.st_mtime_ns
        and after.st_ctime_ns == opened.st_ctime_ns
        and current == after,
        "Private configuration file unchanged during reading",
    )

    return content


def write_private_file(path: Path, content: bytes) -> None:
    """Publish a complete private file without replacing an existing entry."""
    check(
        not entry_exists(path),
        "Private configuration destination must be absent",
    )

    descriptor, temporary_name = tempfile.mkstemp(
        prefix=".selector-",
        dir=path.parent,
    )

    temporary = Path(temporary_name)

    try:
        with os.fdopen(descriptor, "wb") as file:
            os.fchmod(file.fileno(), 0o600)

            file.write(content)

            file.flush()
            os.fsync(file.fileno())

        check(
            read_private_file(temporary) == content,
            "Temporary selector content verified",
        )

        os.link(temporary, path)

    finally:
        temporary.unlink()

    check(
        read_private_file(path) == content,
        "Published selector content verified",
    )


def verify_no_database_credentials(application: Path) -> None:
    """Reject database credentials or private selectors in a source export."""
    forbidden = (
        "Database_application.json",
        "Database_migration.json",
        "Selector_test.json",
    )

    for filename in forbidden:
        check(
            not list(application.rglob(filename)),
            f"Private file absent from source export: {filename}",
        )


def prepare_test_selector(
    application: Path,
    data_root: Path,
    php: str,
    environment: dict[str, str],
    provision: bool,
) -> None:
    """Provision or reuse the private test selector."""
    profile_root = data_root / "test"
    config_directory = profile_root / "config"

    saved_selector = config_directory / "Selector_test.json"

    local_selector = application / "src/Config/Config.json"

    if entry_exists(saved_selector):
        print(
            "\n========== REUSE TEST SELECTOR ==========",
            flush=True,
        )

        assert_private_directory(profile_root)
        assert_private_directory(config_directory)

        write_private_file(
            local_selector,
            read_private_file(saved_selector),
        )

        print(
            "PASS: Existing private test selector restored",
            flush=True,
        )

    else:
        check(
            provision,
            "Test profile is not provisioned",
        )

        check(
            not entry_exists(profile_root),
            "Partial test provisioning detected; inspect before continuing",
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

        assert_private_directory(profile_root)
        assert_private_directory(config_directory)

        write_private_file(
            saved_selector,
            read_private_file(local_selector),
        )

        print(
            "PASS: Private reusable test selector created",
            flush=True,
        )

    run(
        "TEST PROFILE VALIDATION",
        [
            php,
            "scripts/check-config.php",
            "test",
        ],
        application,
        environment,
    )


def prepare_database_credentials(
    application: Path,
    data_root: Path,
    php: str,
    environment: dict[str, str],
    provision: bool,
) -> None:
    """Provision missing test credentials or validate existing files."""
    config_directory = data_root / "test/config"

    assert_private_directory(config_directory)

    roles = {
        "application": "void_test_app",
        "migration": "void_test_migrate",
    }

    for role, username in roles.items():
        path = config_directory / f"Database_{role}.json"

        if not entry_exists(path):
            check(
                provision,
                f"Missing database configuration for {role}",
            )

            print(
                f"\n========== PROVISION {role.upper()} ==========",
                flush=True,
            )

            with warnings.catch_warnings():
                warnings.simplefilter(
                    "error",
                    getpass.GetPassWarning,
                )

                password = getpass.getpass(
                    f"Password for {username}: "
                )

            check(
                bool(password),
                "Empty database password is not permitted",
            )

            try:
                subprocess.run(
                    [
                        php,
                        "scripts/database-config.php",
                        "provision",
                        "test",
                        role,
                    ],
                    cwd=application,
                    env=environment,
                    input=password.encode("utf-8"),
                    check=True,
                )
            finally:
                del password

        run(
            f"{role.upper()} CONFIGURATION VALIDATION",
            [
                php,
                "scripts/database-config.php",
                "check",
                "test",
                role,
            ],
            application,
            environment,
        )


def assert_development_profile_untouched(
    original_selector: bytes,
) -> None:
    """Verify that the development selector remains unchanged."""
    current_selector = read_private_file(
        SOURCE_ROOT / "src/Config/Config.json"
    )

    check(
        current_selector == original_selector,
        "Development source selector unchanged",
    )

    print(
        "PASS: Development selector unchanged",
        flush=True,
    )


def main() -> int:
    """Validate the test profile using an isolated source export."""
    parser = argparse.ArgumentParser(
        description="Validate isolated ApiVoid database connections."
    )

    parser.add_argument("--php", required=True, type=Path)
    parser.add_argument("--composer", required=True, type=Path)
    parser.add_argument("--node-bin", required=True, type=Path)
    parser.add_argument("--data-root", required=True, type=Path)

    mode = parser.add_mutually_exclusive_group(required=True)

    mode.add_argument("--provision", action="store_true")
    mode.add_argument("--check", action="store_true")

    args = parser.parse_args()

    check(
        os.geteuid() != 0,
        "Non-root execution required",
    )

    for executable in (
        args.php,
        args.composer,
        args.node_bin / "node",
        args.node_bin / "npm",
    ):
        check(
            executable.is_absolute()
            and executable.is_file(),
            f"Absolute tool path required: {executable.name}",
        )

    data_root = args.data_root

    check(
        data_root.is_absolute()
        and data_root.resolve(strict=True) == data_root
        and not data_root.is_relative_to(SOURCE_ROOT)
        and not SOURCE_ROOT.is_relative_to(data_root),
        "Canonical external data root required",
    )

    os.umask(0o077)

    assert_private_directory(data_root)

    php = str(args.php)

    original_selector = read_private_file(
        SOURCE_ROOT / "src/Config/Config.json"
    )

    with tempfile.TemporaryDirectory(
        prefix="apivoid-database-",
        dir="/tmp",
    ) as directory:
        working_root = Path(directory).resolve()

        environment = create_environment(
            working_root,
            args.php,
            args.node_bin,
        )

        print(
            "========== ISOLATED SOURCE ==========",
            flush=True,
        )

        application, commit = export_source(
            working_root,
            environment,
        )

        print(f"Source commit: {commit}", flush=True)

        verify_clean_application(application)

        verify_no_database_credentials(application)

        snapshot = snapshot_source(application)

        print(
            "PASS: No private configuration in source export",
            flush=True,
        )

        composer = [php, str(args.composer)]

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

        prepare_test_selector(
            application,
            data_root,
            php,
            environment,
            args.provision,
        )

        prepare_database_credentials(
            application,
            data_root,
            php,
            environment,
            args.provision,
        )

        run(
            "ORDINARY CLI",
            [php, "of", "version"],
            application,
            environment,
        )

        for role in ("application", "migration"):
            run(
                f"TEST {role.upper()} DATABASE",
                [
                    php,
                    "scripts/check-database.php",
                    "test",
                    role,
                ],
                application,
                environment,
            )

        destructive_operations = (
            ("application", "fixture-cleanup"),
            ("migration", "schema-test"),
        )

        for role, operation in destructive_operations:
            run(
                f"TEST DESTRUCTIVE PREFLIGHT: {operation.upper()}",
                [
                    php,
                    "scripts/check-destructive-database.php",
                    "test",
                    role,
                    operation,
                ],
                application,
                environment,
            )

        run(
            "TEST DATABASE LOCK CONCURRENCY",
            [
                sys.executable,
                "scripts/check-database-lock.py",
                "--php",
                php,
            ],
            application,
            environment,
        )

        execution_modes = (
            "success",
            "callback-failure",
            "active-transaction",
            "session-drift",
        )

        for role, operation in destructive_operations:
            for execution_mode in execution_modes:
                run(
                    (
                        "TEST EXCLUSIVE DATABASE EXECUTION: "
                        f"{role.upper()} / "
                        f"{execution_mode.upper()}"
                    ),
                    [
                        php,
                        "scripts/check-exclusive-database.php",
                        "test",
                        role,
                        operation,
                        execution_mode,
                    ],
                    application,
                    environment,
                )

        run(
            "ORM BANK SCHEMA VALIDATION",
            [
                php,
                "scripts/check-orm-bank-schema.php",
                "test",
                "migration",
                "schema-test",
            ],
            application,
            environment,
        )

        print(
            "\n========== DEVELOPMENT PROFILE REJECTION ==========",
            flush=True,
        )

        result = subprocess.run(
            [
                php,
                "scripts/check-database.php",
                "development",
                "application",
            ],
            cwd=application,
            env=environment,
            capture_output=True,
            text=True,
        )

        check(
            result.returncode == 1
            and result.stdout == ""
            and result.stderr.strip()
                == "ERROR: CONFIG_PROFILE_MISMATCH",
            "Development profile rejected in test installation",
        )

        print(
            "PASS: Development profile rejected",
            flush=True,
        )

        print(
            "\n========== SOURCE INTEGRITY ==========",
            flush=True,
        )

        verify_source_integrity(
            application,
            snapshot,
        )

        assert_development_profile_untouched(
            original_selector
        )

    check(
        not working_root.exists(),
        "Temporary application directory removed",
    )

    print(
        "\n========== FINAL RESULT ==========",
        flush=True,
    )

    print("PASS: Isolated test database validation completed")
    print("PASS: Test configuration preserved")
    print("PASS: Development configuration unchanged")
    print("PASS: Temporary application removed")
    print("PASS: No public application deployment")

    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (
        RuntimeError,
        OSError,
        EOFError,
        getpass.GetPassWarning,
        subprocess.SubprocessError,
    ) as error:
        print(f"ERROR: {error}", file=sys.stderr)

        raise SystemExit(1)
