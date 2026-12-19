<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use DomainException;
use PDO;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\ProviderUnavailable;
use P5ych0\GamePlayer\Transfer\TopUpProvider;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use P5ych0\GamePlayer\Transfer\UnknownTransfer;
use P5ych0\GamePlayer\Transfer\WithdrawalProvider;
use RuntimeException;

/** Durable fake remote system on a separate connection; no external money is transferred. */
final readonly class DemoProvider implements TopUpProvider, WithdrawalProvider
{
    public function __construct(private PgUnit $caller, private ProviderMode $mode = ProviderMode::Success)
    {
    }

    public function id(): string
    {
        return 'demo-provider';
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function topUp(TransferRequest $request): TransferResult
    {
        return $this->send($request, Direction::TopUp);
    }

    public function withdraw(TransferRequest $request): TransferResult
    {
        return $this->send($request, Direction::Withdrawal);
    }

    public function status(OperationId $id): TransferResult
    {
        $pdo = $this->remote();
        $query = $pdo->prepare('SELECT result FROM provider_remote WHERE operation_id = ?');
        $query->execute([$id->value]);
        $result = $query->fetchColumn();
        if ($result === false) {
            throw new UnknownTransfer('This remote operation has not been observed.');
        }

        return (new ProviderResultCodec())->decode($result);
    }

    private function remote(): PDO
    {
        if ($this->caller->active()) {
            throw new DomainException('Remote provider I/O must happen after the caller commits.');
        }
        if ($this->mode === ProviderMode::Unavailable) {
            throw new ProviderUnavailable('Simulated provider transport outage.');
        }

        return (new Connection())->open();
    }

    private function send(TransferRequest $request, Direction $direction): TransferResult
    {
        $pdo = $this->remote();
        $status = match ($this->mode) {
            ProviderMode::Pending => TransferStatus::Pending,
            ProviderMode::Refused => TransferStatus::Failed,
            default => TransferStatus::Succeeded,
        };
        // The remote primary key already uniquely identifies this operation in the provider namespace.
        $result = new TransferResult($request, $direction, $status, $request->id->value);
        $insert = $pdo->prepare('INSERT INTO provider_remote (operation_id, request, result) VALUES (?, ?, ?) ON CONFLICT (operation_id) DO NOTHING');
        $insert->execute([$request->id->value, $request->fingerprint($direction), (new ProviderResultCodec())->encode($result)]);
        $saved = $this->status($request->id);
        if ($saved->request->fingerprint($saved->direction) !== $request->fingerprint($direction)) {
            throw new DomainException('Remote operation identity conflict.');
        }
        if ($this->mode === ProviderMode::TimeoutAfterSuccess) {
            throw new RuntimeException('The remote effect committed, but its response was lost.');
        }

        return $saved;
    }

    public function resolve(OperationId $id, TransferStatus $status): TransferResult
    {
        $saved = $this->status($id);
        if ($saved->status !== TransferStatus::Pending || $status === TransferStatus::Pending) {
            throw new DomainException('Only a pending fake-provider result can resolve.');
        }
        $result = new TransferResult($saved->request, $saved->direction, $status, $saved->providerRef);
        $query = $this->remote()->prepare("UPDATE provider_remote SET result = ? WHERE operation_id = ? AND result::json->>'status' = ?");
        $query->execute([(new ProviderResultCodec())->encode($result), $id->value, TransferStatus::Pending->value]);
        if ($query->rowCount() !== 1) {
            throw new DomainException('The remote transfer already resolved.');
        }

        return $result;
    }
}
