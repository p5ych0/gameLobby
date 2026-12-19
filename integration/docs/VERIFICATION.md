# Integration verification

Verified locally on 2026-12-19 with PHP 8.5.11, PHPUnit 13.5.4, PCOV 1.0.12 and PostgreSQL 17.

| Gate | Result |
| --- | --- |
| Compose equivalent of `bash scripts/check.sh` | Passed |
| Compose equivalent of `bash scripts/coverage.sh` | Passed, 172 tests / 1768 assertions |
| Failures / errors / skipped | 0 / 0 / 0 |
| PHP rule checker | 121 files, zero violations |
| Rule checker mutation controls | All 20 invalid fixtures rejected |
| Executable line coverage | 92.83% (1179/1270), rounded from Clover |
| Compose equivalent of `bash scripts/demo.sh` | Passed |

The exact final coverage report is `../coverage/run-gss19pg/html/index.html`;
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


## Waiting rooms, match ownership and discovery

`WaitingGuestCleanupTest` and `WaitingAccessTest` check admission loss, replacement,
continued play, competing maintenance jobs and a failed refund transaction.
`ConnectedHoldDeadlineTest` compares views with commands at 599, 600 and 601
seconds, including a device change and a race between readiness and cleanup.
`PlayerActivationRaceTest` runs two PHP processes against the player store
without inserting any game session. It checks competing instances, rollback
and duplicate confirmations without a reference. `DiscoveryAccessTest`
checks both SQL candidate lists before the page limit and the authorized
public result, including rollback and grants with different deadlines.

## Additional regressions

The current gate includes all eight profile round trips, two concurrent
Blackjack starts sharing a single bank, a 3:2 payout, competing journal
reversals, provider reconciliation, active session access, seat expiry and
reconnect races, quota preservation through settlement and a repeated
maintenance worker with a database digest check. Malformed engine envelopes
fail validation before authorization routines consume their typed fields.
The same command ID remains usable after correction.

The integration workflow records all checked repository revisions in
`coverage/revisions.txt`. Separate CardGames and GamePlayer integration
workflows exercise the changed package against the other default branches.
This local verification used the working trees. Remote workflow runs require
the corresponding changes to be present in their respective repositories.

## Posting, admission and discovery verification

The local sources were based on GameLobby `fb728c3`, GamePlayer `3e98a7d`,
CardGames `27a77c8`, CardDeck `81a9298` and GameOctane `0d9ee7c`.
On the original checkout, all six independent cases failed with the expected
symptoms. These included a missing settlement after a cursor, a stale ending
balance, a running table after a block, an invalid ready action and query
counts of 62 and 65. The updated suite covers those cases and the following
extensions.

- [Posting order](PLAYER-READS.md) includes overlapping writes to different
  assets, a rollback after the first payout and a retry with a new clock.
- [Participation](WAITING.md) includes closure, blocking, reconnection,
  expiry, simultaneous moves and settlement. All eight card profiles check
  readiness and start availability across the hosted views.
- [Catalogue reads](TABLE-READS.md) include a single-instance read,
  spectator-only batches, engine capabilities and private grant filtering.

## Stability regressions

The original 145-test suite plus the eight supplied cases produced one
duplicate-key error and six failures on the baseline. Only the 121-byte
control passed among the new cases. The final suite includes all eight
cases. The provider tests also exercise top-ups, a sustained simulated
outage and a race between different terminal replies.

Ownership tests cover room creation against closure, remaining tables,
delegated management, a distinct house treasury and unfinished rounds.
House funding affects start eligibility. The command checks again with
the treasury locked. Paused room tests compare actions and actual command
rejection across card profiles while preserving leave and active play.
Work schedule tests exercise locked selectors, a batch with 65 eligible rows,
bounded retries, obsolete lease tokens and an invitation expiring during
acknowledgement. The Octane probes measure unattended execution separately.

See [catalogue measurements](CATALOG-BENCHMARK.md) for mixed and sparse
results, concurrent availability changes and limitations.
