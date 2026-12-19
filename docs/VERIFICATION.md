# Verification on 19 December 2026

- Verified through the clean-copy Docker Compose and PCOV gate. Reproduce with `bash scripts/coverage.sh`.
- PHP 8.5.11, PHPUnit 13.5.4, PCOV 1.0.12.
- `composer validate --strict` and `composer check:coverage` passed.
- 69 tests / 288 assertions, 101 PHP files with zero rule violations.
- The checker rejected all 20 mutation fixtures; clean controls passed.
- PCOV line coverage: 93.45% (770/824).
- Local report: `coverage/run-gsr19lobby3/html/index.html`.
- Covered independent rooms, exact policy domains, quotas, private invitations, draining,
  deferred configuration, engine restoration, stale commands, atomic rollback, Fiber isolation and scalar-or-interval entry constraints.
- Cross-package PostgreSQL and actual Octane HTTP tests are separate; see the verification reports in `integration/docs/VERIFICATION.md` and `/home/ck/Work/gameOctane/docs/VERIFICATION.md`.
- No migrations, version changes or publication.

The integration regression suite additionally exercises the core memory adapter
under real Swoole coroutines, including foreign reads/writes and rollback recovery.

Additional regressions exercise projected quotas and removal, hidden-room
continuation, mixed-case cursors, empty and hidden room counts, page bounds
and policy type errors. Invalid management claims grant no extra rooms. A supplied range unit must name a registered unit.
Only an omitted unit inherits the field's unit. Both bounds must be integers.
