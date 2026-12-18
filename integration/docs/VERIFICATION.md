# Integration verification

Verified locally on 2026-12-18 with PHP 8.5.11, PHPUnit 13.5.4, PCOV 1.0.12 and PostgreSQL 17.

| Gate | Result |
| --- | --- |
| Clean Compose `bash scripts/check.sh` | Passed |
| Clean Compose `bash scripts/coverage.sh` | Passed, 47 tests / 255 assertions |
| Failures / errors / skipped | 0 / 0 / 0 |
| PHP rule checker | 88 files, zero violations |
| Rule checker mutation controls | All 20 invalid fixtures rejected |
| Executable line coverage | 87.75% (781/890), rounded from Clover |
| Clean Compose `bash scripts/demo.sh` | Passed |

The exact final coverage report is `../coverage/run-CHpv1nLw/html/index.html`;
Clover, JUnit and the text report are in that directory. Coverage includes only this
application's source. Separate race-child process coverage is not merged; standalone
GamePlayer, GameLobby and CardGames sources have their own reports.

The check runs Composer strict validation, clean installation, platform requirements,
lint, AST rules, mutation controls and PHPUnit. Each invocation creates an empty,
guarded, disposable PostgreSQL database. No production data or migration is involved.

Actual two-process races use distinct PHP PIDs and PostgreSQL backends: last room
quota, last seat, two reservations, withdrawal versus reservation, double start,
duplicate settlement and start versus expiry. Rollback tests inject faults after
engine creation, reserve, session save, first payout and before commit. A lost
response after commit returns the original receipt without replaying money effects.

Privacy checks cover three viewers, replaced controllers, old command receipts,
wrong session IDs, current blocked profiles and invitation revocation. A complete
private Preferans hand creates participation scores without financial journal
entries. Holdem individual contributions conserve 2150 chips through reservations,
restart and settlement; duplicate settlement changes no persisted digest.

The fixed-stack demo reserves 600/600 whole chips, finishes at 595/605 and pays out
once. After the first player withdraws 100, available CHIP units are 2790/3010
(1395/1505 whole chips), with no remaining reserves. The journal audit passes.

Live Fiber and Swoole coroutine transaction-ownership tests passed without skips.
The separate `/home/ck/Work/gameOctane` host now also verifies actual Laravel
Octane bindings, fixture authentication, repeated HTTP requests, HTTP concurrency
and server restart. Its `docs/VERIFICATION.md` records the tested versions and
configuration; the standalone integration gate does not itself run Laravel. The payment provider, slot
and roulette modules are explicit reference/test implementations. No publication,
version change or migration was performed.

The compliance audit regressions now pass: revoked/expired participants cannot
start, all three core memory adapters reject alien Swoole access, and model-owned
timeout/cancellation policies produce recoverable, exact settlements. A fault
before commit rolls back the automatic move and its settlement job together.

The two additional start-receipt regressions pass for guest invitation revocation
and expiry after commit. Existing sender/controller authorization still precedes
receipt disclosure; roster start authorization runs only for new execution.
Composer-installed resource lookup is also exercised by the clean Octane host.
