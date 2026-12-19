# GameLobby

## Engineering rules

- Inspect the working tree first. Preserve unrelated work and stay within the
  requested repositories. Reuse existing contracts and cohesive implementations.
  Validate input at the boundary. Keep adapters, business rules, persistence
  and serialization separate. Remove dead code and unused imports from changes.
  Name domain constants. Explain non-obvious constraints in comments.
  Never swallow errors.
- Use PSR-12, `declare(strict_types=1)`, typed parameters, returns and properties,
  strict comparisons and explicit `use` imports, including exceptions and attributes.
  Mark scalar secrets with `#[SensitiveParameter]` on contracts and implementations.
  Keep credentials and private state out of logs, examples and test artifacts.
- Limit each PHP file to 300 physical lines and each function, method or closure
  to 40, including declaration and closing lines. Include tests and scripts.
  Never pack statements, split code into arbitrary fragments, raise limits or
  suppress findings. Recheck after formatting. Extend the mutation tests in
  `scripts/check-rules.php` when changing a rule in `scripts/rules.php`.
- Use instance services with explicit dependencies for mutable work. Static
  helpers may perform pure calculations or construct values. No mutable static
  properties, function-local statics, globals or mutable state shared across
  requests, jobs, sessions or Swoole coroutines.
- Write repository documentation, reports and examples in English. Preserve
  versions. Do not add migrations or compatibility paths for old snapshots.
- Group related writes in one transaction. Nested services join the caller's
  transaction and never commit it. Follow the documented lock order. Never
  suspend a coroutine or call a provider inside a transaction.
  Schedule notifications after the outer commit. Enqueue durable external work
  in the same transaction via an outbox.

## Lobby contracts

- Keep the core engine-neutral. Express capabilities through contracts without
  game-specific branches or production dependencies on CardGames, GamePlayer or
  Laravel. Put cross-package adapters in `integration/`. Read its `AGENTS.md`
  before editing that subtree.
- Use typed policies and explicit units. Reject invalid input without clamping.
  Change placement and quotas atomically. Count eligible tables after pending
  changes when checking future room minima. Route hosted removal through the
  quota guard. Drop pending configuration on removal and settle the active game
  once on its locked terms before final removal.
- Separate admission to a room from continuation of an active session. Recheck
  identity, active profile, controller, session and allowed action on retries.
  Invitation expiry must not strand a participant or grant access to other
  tables. Forced revocation of the last grant must disconnect atomically.
- Scope table and maintenance lookups to the correct engine. Use bounded public
  projections and stable cursors. Keep private state out of listings. Test
  visibility changes, retries, rollback, reconciliation and cross-worker access
  across engines, including non-card engines.

## Verification and publication

- Reproduce defects before fixing them. Check the test expectation against the
  contract. Cover valid, invalid and boundary cases in PHPUnit. Show that the
  regression fails before the fix and passes afterwards. Never delete, skip or
  weaken tests to obtain a passing result.
- Use Docker Compose for PHP, Composer, examples and tests. Use the repository's
  configured `p5ych0/php-cli` image and its PCOV derivative for coverage.
  From this directory run `bash scripts/check.sh` for the regular suite
  and `bash scripts/coverage.sh` for the full pre-publication check including
  lint, rules, rule mutations, PHPUnit and PCOV. Exercise the catalog example
  in Compose when changing discovery or policy behavior.
- For performance changes compare equivalent results on the same data, image
  and workload before and after. Record sample sizes, timings and peak memory.
- Keep package tests runnable from an independent checkout. For cross-package
  behavior, run the PostgreSQL suite and demo in `gameLobby/integration` and
  HTTP restart checks in `gameOctane` in the suite workspace. Follow each
  directory's instructions and record the source revisions.
- Report the tested revision or local changes, commands, test and assertion counts,
  failures, skips, PCOV line coverage and any unverified conditions. Distinguish
  line coverage from branch coverage and local checks from deployment evidence.
- Review the full diff independently against the original requirements before
  delivery. Search for the same defect in related paths, verify fixes and repeat
  affected checks after changes. Use a separate reviewer when authorized.
- Check the working tree again. Commit only work within scope. Push only on
  explicit user instruction. Authorization to publish code does not authorize
  version changes, tags or releases. After pushing, verify the remote commit
  and CI results for that exact revision.
