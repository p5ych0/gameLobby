# Verification

- Clean-copy Docker Compose gate: `bash scripts/coverage.sh`.
- PHP 8.5.11, PHPUnit 13.5.4, PCOV 1.0.12.
- `composer validate --strict` and `composer check:coverage` passed.
- 54 tests / 238 assertions; 95 PHP files with zero rule violations.
- The checker rejected all 20 mutation fixtures; clean controls passed.
- PCOV line coverage: 92.91% (655/705).
- Local report: `coverage/run-AMjYGsR8/html/index.html`.
- Covered independent rooms, exact policy domains, quotas, private invitations, draining,
  deferred configuration, engine restoration, stale commands, atomic rollback, Fiber isolation and scalar-or-interval entry constraints.
- Cross-package PostgreSQL and actual Octane HTTP tests are separate; see the verification reports in `integration/docs/VERIFICATION.md` and `/home/ck/Work/gameOctane/docs/VERIFICATION.md`.
- No migrations, version changes or publication.

The integration regression suite additionally exercises the core memory adapter
under real Swoole coroutines, including foreign reads/writes and rollback recovery.
