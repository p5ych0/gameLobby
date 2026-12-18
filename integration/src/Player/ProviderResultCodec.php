<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;

final readonly class ProviderResultCodec
{
    public function encode(TransferResult $result): string
    {
        return json_encode(['request' => $result->request->toArray(), 'direction' => $result->direction->value,
            'status' => $result->status->value, 'reference' => $result->providerRef], JSON_THROW_ON_ERROR);
    }

    public function decode(string $document): TransferResult
    {
        $data = json_decode($document, true, 64, JSON_THROW_ON_ERROR);

        return new TransferResult(TransferRequest::fromArray($data['request']), Direction::from($data['direction']),
            TransferStatus::from($data['status']), $data['reference']);
    }
}
