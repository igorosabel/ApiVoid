# OLog 9.12.1 — Native concurrency validation

## Identification

- Date: 2026-12-21.
- Milestone: A1.1.E.5.1.
- Framework: Osumi Framework 9.12.1.
- Framework commit: d86244adb0f8ea51a67a82e525439997ba9bf91a.
- PHP CLI: 8.6.1.
- Environment: Debian development server.
- Execution user: non-root subscription user.
- Result: concurrent logging defect reproduced.

## Probe implementation

- scripts/check-olog-concurrency.py
- scripts/probes/olog-writer.php

The probe uses native OLog and synthetic OConfig settings.

Each scenario runs in an isolated temporary directory within the
private development storage filesystem.

No application logs, real user data, credentials or application
configuration files are modified.

## Probe configuration

- Maximum log file size: 1 MiB.
- Historical files: 3.
- Log level: DEBUG.
- Payload size: 8192 bytes.
- Concurrent writers: 4.
- Sequential control included.
- Temporary fixtures removed after execution.

## Results

| Scenario | Expected | Accepted | Recovered | Missing | Result |
|---|---:|---:|---:|---:|---|
| Serial | 248 | 248 | 248 | 0 | PASS |
| Cold | 64 | 64 | 64 | 0 | PASS |
| Rotation 1 | 248 | 248 | 248 | 0 | PASS |
| Rotation 2 | 248 | 247 | 246 | 2 | FAIL |
| Rotation 3 | 248 | 248 | 248 | 0 | PASS |
| Total | 1056 | 1055 | 1054 | 2 | FAIL |

## Failed scenario

Scenario: rotation-2.

- Expected messages: 248.
- Attempted writes: 248.
- Accepted writes: 247.
- Rejected writes: 1.
- Writer warnings: 1.
- Writer exceptions: 0.
- Recovered records: 246.
- Missing messages: 2.
- Duplicate messages: 0.
- Unexpected messages: 0.
- Invalid lines: 0.
- Oversized files: 1.
- Unexpected log files: 0.

Missing identities:

- Worker 2, sequence 3.
- Worker 4, sequence 7.

Observed files:

| File | Size in bytes |
|---|---:|
| olog-probe.log | 980082 |
| olog-probe_1.log | 8305 |
| olog-probe_2.log | 1054867 |

At least one write reported as successful was not preserved.

The exact warning message and interleaving of filesystem operations
were not captured by this probe.

## Assessment

The previously documented OLog rotation concurrency risk has been
reproduced experimentally.

The current implementation uses exclusive locking for individual
file writes, but does not serialize the complete sequence of file
existence checks, size inspection, rotation and writing.

The failed scenario is consistent with concurrent rotation races.

The successful scenarios do not prove the absence of other races.

The workload fits within the nominal configured retention capacity.
The observed loss is not explained by normal retention requirements.

## Resolution

The defect must be addressed in Osumi Framework independently of
ApiVoid.

Do not modify Composer vendor files or introduce an independent
application logger as a workaround.

After a corrected framework release becomes available:

1. Verify the released version.
2. Update the ApiVoid dependency deliberately.
3. Repeat the native concurrency probe.
4. Verify all existing ApiVoid regression tests.
5. Record the corrected framework version and validation results.
6. Continue the application logging implementation.

## Scope limitations

Abrupt process termination, filesystem failure recovery, PHP-FPM
concurrency and long-term retention policies have not been verified.

The application remains closed to public API access.

## Final probe exit status

2 - Native OLog deviations reproduced.
