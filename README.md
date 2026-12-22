# ApiVoid

Backend API for Void Universe, a persistent multiplayer science fiction
video game built for the web.

## Project status

Development version: 0.1.0.

Milestone A1.1 is complete. A1.2 has established the MariaDB
provisioning, database connection foundations, isolation barriers
and the initial disposable ORM validation bank.

A1.2 is in progress (3/8 completed). The current checkpoint is
A1.2.D.2.1, native ORM plural table mapping diagnosis.

Development is temporarily paused pending the publication and
subsequent integration of Osumi Framework 10.

The playable API is not available yet. HTTP admission remains closed
and the public website is independent of this backend.

See the [A1.1 validation record](docs/validation/a1.1-initialization.md)
and the [A1.2 pause checkpoint](docs/validation/a1.2-ofw10-checkpoint.md)
for implementation evidence, confirmed incompatibilities and
resumption requirements.

## Technology stack

- PHP 8.6
- Osumi Framework 9.12.2
- Composer 2.11.4
- PHPUnit 13.5.4
- Node.js 26.15.0
- npm 12.2.3
- Prettier 3.10.3
- Prettier PHP plugin 0.26.0
- Python 3.13
- MariaDB 12.3.3

Composer and npm dependencies are resolved using their committed lockfiles.

MariaDB development and test databases have been provisioned.
Database connection foundations and testing isolation are implemented.

Persistent authentication, application migrations, REST contracts,
WebSocket integration and the operation engine will be introduced
incrementally according to the approved implementation plan.

## Project structure

| Path | Purpose |
| --- | --- |
| `public/` | Public document root and HTTP front controller |
| `src/Config/` | Configuration templates, profiles and validation |
| `src/Infrastructure/` | Shared technical foundations |
| `scripts/` | Provisioning and development validation tools |
| `tests/Unit/` | Unit tests |
| `tests/Integration/` | Integration tests |
| `tests/Support/` | Test-only supporting classes |
| `docs/validation/` | Technical validation records |
| `of` | Restricted application CLI |
| `.github/workflows/` | Continuous integration |
| `database/fixtures/` | Versioned synthetic database schema fixtures |
| `tests/Fixtures/` | Synthetic models and test resources |

The public document root must point to `public/`, never to the
application root.

## Environment profiles

ApiVoid defines five explicit environment profiles:

| Profile | Purpose | Initial log level |
| --- | --- | --- |
| `development` | Application development | DEBUG |
| `test` | Automated isolated testing | ERROR |
| `benchmark` | Controlled performance testing | ERROR |
| `private` | Future authorized private operation | INFO |
| `production` | Future authorized public operation | INFO |

These profiles do not authorize deployment or public access.

Configuration uses native Osumi Framework OConfig and an application
configuration guard.

Committed configuration templates contain no credentials.
The local selector and external configuration overlays are private.

The selected profile must be explicit, valid and consistent with
the effective framework configuration. Missing or invalid private
configuration is rejected.

No implicit fallback to the development profile is permitted.

## Getting started

Use a non-root Linux user with PHP 8.6, Composer, Node.js, npm and
Python 3.13 available.

Verify the selected tool versions before installing dependencies,
especially on hosts with multiple PHP installations.

From a fresh checkout:

```bash
composer install
npm ci
```

Do not replace either command with dependency updates unless a version
change has been reviewed and authorized.

## Configuration provisioning

For a fresh development installation, select an absolute canonical
data root outside the application directory, with an existing
parent directory.

Replace the example path before running the provisioning command:

```bash
DATA_ROOT="/absolute/path/to/apivoid-data"

php scripts/provision-config.php development "$DATA_ROOT"
```

The provisioning tool prepares the following structure:

```text
<data-root>/
└── development/
    ├── config/
    │   └── Config_development.json
    └── storage/
        ├── cache/
        ├── export/
        ├── logs/
        └── tmp/
```

It also creates the private local selector:

```text
src/Config/Config.json
```

Runtime lock directories are created when needed.

Private directories use permissions `0700`. Private configuration
and lock files use permissions `0600`.

The provisioning command refuses to overwrite an existing
configuration. Do not remove an existing configuration simply
to rerun provisioning.

Never commit private configuration, credentials or runtime data.

## Development commands

| Command | Description |
| --- | --- |
| `composer test` | Run all PHPUnit tests |
| `composer test:unit` | Run unit tests |
| `composer test:integration` | Run integration tests |
| `composer validate --strict` | Validate Composer configuration |
| `composer check-platform-reqs` | Validate PHP platform requirements |
| `npm run format` | Format project source files |
| `npm run format:check` | Verify source formatting |
| `php of` | Display allowed CLI commands |
| `php of version` | Display the Osumi Framework version |
| `php scripts/check-config.php development` | Validate development configuration |
| `php scripts/check-storage.php development` | Validate development storage and locking |

On hosts with multiple PHP versions, invoke Composer and PHP scripts
using the explicitly selected PHP executable.

PHPUnit does not require the application's private development
configuration.

## Isolated validation

The reproducible validation runner creates an independent temporary
export of the current committed source.

It installs dependencies from both lockfiles, validates the application,
runs the complete PHPUnit suite and provisions a synthetic test profile
for CLI, HTTP, storage and logging checks.

It does not copy the existing application's private configuration,
dependencies or credentials.

Provide absolute paths to the selected tools:

```bash
python3 scripts/check-isolated-validation.py \
    --php "$PHP_BIN" \
    --composer "$COMPOSER_BIN" \
    --node-bin "$NODE_BIN"
```

`COMPOSER_BIN` must point to a Composer PHP executable or PHAR
compatible with the selected PHP interpreter.

Tracked source changes must be committed before running the
validator against them.

The validator requires network access to download dependencies.
It removes the temporary application and data after normal completion
or handled failures.

The validator provides configuration and filesystem isolation,
not an operating system security sandbox.

## Continuous integration

GitHub Actions runs the same isolated validation procedure on a
GitHub-hosted Ubuntu runner.

The workflow runs on pushes to main, pull requests targeting main
and manual dispatch.

Continuous integration does not deploy the application, connect to
the development server or authorize public access.

[View workflow runs](https://github.com/igorosabel/ApiVoid/actions).

## Coding conventions

- English identifiers, technical comments and PHPDoc.
- Strict PHP typing.
- Explicit parameter, property and return types.
- Documented classes and methods.
- Osumi Framework conventions and native infrastructure.
- Prettier formatting according to the repository configuration.
- No unnecessary runtime dependencies.
- No secrets or private runtime files in Git.
- No database structure generation through framework build commands.

## Documentation

- [A1.1 initialization validation](docs/validation/a1.1-initialization.md)
- [OLog 9.12.1 concurrency validation](docs/validation/olog-9.12.1-concurrency.md)
- [OLog 9.12.2 concurrency revalidation](docs/validation/olog-9.12.2-concurrency.md)
- [Void Universe documentation](https://github.com/igorosabel/Void/tree/main/docs)
- [Implementation roadmap](https://github.com/igorosabel/Void/blob/main/docs/implementation/roadmap.md)
- [First playable vertical](https://github.com/igorosabel/Void/blob/main/docs/technical/implementation/07-a1-first-playable.md)
- [A1.2 persistence foundations and OFW 10 checkpoint](docs/validation/a1.2-ofw10-checkpoint.md)

## Project ecosystem

- [Void](https://github.com/igorosabel/Void) — Web application
  and main project documentation.
- [ApiVoid](https://github.com/igorosabel/ApiVoid) — Game backend.
- [VoidAdmin](https://github.com/igorosabel/VoidAdmin) — Game administration.
- [Void UI](https://github.com/osumionline/void-ui) — Shared UI components.
- [Osumi Framework](https://github.com/osumionline/framework) — PHP framework.

The public informational website is available at:

https://void.osumi.es
