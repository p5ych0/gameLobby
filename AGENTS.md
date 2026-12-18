# Engineering rules

- Maximum 300 physical lines per PHP file and 40 per function, method or closure, including tests. Do not pack statements, suppress findings or raise budgets.
- Use strict types, typed values, strict comparisons and explicit imports for all classes, including exceptions and attributes. Mark scalar secrets with SensitiveParameter.
- Stateful work belongs to instance services with explicit dependencies. No mutable statics, globals or worker-wide request, profile, balance or transaction state.
- Services join one transaction owner. Nested calls never commit their caller. No network I/O or coroutine suspension while a transaction is held. Durable external work uses an outbox after the outer commit.
- The core describes engines through contracts, never game-specific branches. Production require has no CardGames, GamePlayer or Laravel dependency. Cross-package adapters belong in integration.
- Policy domains use explicit types and units; never silently clamp explicit input or mix half-chip and whole-chip constraints. Quotas and engine placement change atomically.
- Verify negative, idempotency, privacy, rollback, reconciliation and cross-worker scenarios. PCOV measures line coverage; do not describe it as branch coverage or claim an Octane deployment was tested without running one.
- English documentation, no migrations, no version changes, no publication for this task. Preserve other contributors' work.
