<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use P5ych0\GamePlayer\Funds\LedgerAudit;

/** Offline only. Writers and dispatchers must stay stopped across all snapshot boundaries. */
final readonly class RestoredDatabaseAudit
{
    public function __construct(private PgUnit $unit)
    {
    }

    /** Shared command, tests and benchmark order. Stop at the first inconsistency. */
    public function stages(): array
    {
        return [
            'sequence' => new RestoredSequenceAudit($this->unit),
            'transfers' => new RestoredTransferAudit($this->unit),
            'references' => new RestoredReferenceAudit($this->unit),
            'history' => new RestoredHistoryAudit($this->unit),
            'reserves' => new RestoredReserveAudit($this->unit),
            'participations' => new RestoredParticipationAudit($this->unit),
            'sessions' => new RestoredSessionAudit($this->unit),
            'settlements' => new RestoredSettlementAudit($this->unit),
            'maintenance' => new RestoredMaintenanceAudit($this->unit),
            'catalog' => new RestoredCatalogAudit($this->unit),
            'cards' => new RestoredCardHistoryAudit($this->unit),
            'ledger' => new LedgerAudit(new PgPlayerStore($this->unit)),
        ];
    }

    public function verify(): void
    {
        foreach ($this->stages() as $check) {
            $check->verify();
        }
    }
}
