# OLog 9.12.2 — Concurrency revalidation

## Identification

- Date: 2026-12-22.
- Milestone: A1.1.E.5.2.
- Framework: Osumi Framework 9.12.2.
- Framework commit: bed3bba6f8bb020de242fe85dd5e874449b9cd06.
- ApiVoid dependency commit: 869ee553ad91d133e2415dfd953b52a908ce8a95.

## Previous evidence

See [OLog 9.12.1 concurrency validation](olog-9.12.1-concurrency.md).

The original validation reproduced a concurrent rotation defect with
two missing messages, one rejected write, one warning and one
oversized log file.

## Framework correction

Osumi Framework 9.12.2 introduces a stable independent lock file
protecting the complete log writing and rotation operation.

The implementation also clears cached filesystem metadata after
lock acquisition and verifies complete byte writes.

The native OLog public API remains available.

ApiVoid requires Osumi Framework ^9.12.2 and resolves version 9.12.2
in composer.lock.

No vendor patches or alternative application logger are used.

## Revalidation

The original native concurrency probe was repeated three times
without changing its workload or validation criteria.

The project owner confirmed successful completion of the requested
validation and regression tests.

Expected and confirmed successful workload:

- Complete probe executions: 3.
- Logging scenarios: 15.
- Concurrent rotation scenarios: 9.
- Expected records: 3168.
- Missing records: 0.
- Duplicate records: 0.
- Rejected writes: 0.
- Invalid lines: 0.
- Writer warnings: 0.
- Oversized files: 0.

The individual terminal transcripts were not retained in this
document. Results are based on the project owner's confirmation.

## ApiVoid regression validation

- PHPUnit: 68 tests.
- HTTP integration: 21 requests.
- Configuration guard: passed.
- Private storage: passed.
- Native CLI: passed.

## Assessment

The previously reproduced concurrency defect did not recur in the
confirmed revalidation.

The framework dependency required by A1.1.E.5.2 is resolved.

The probe does not establish crash durability, recovery from partial
filesystem operations, PHP-FPM concurrency or compliance with
long-term operational retention requirements.

These remain subject to their corresponding validation procedures.
