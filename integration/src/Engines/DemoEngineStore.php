<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

use DomainException;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\Sql;

final readonly class DemoEngineStore
{
    private Sql $sql;

    public function __construct(public PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function create(string $id, array $data): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('demo-engine', $id);
        $this->sql->execute('INSERT INTO demo_engines (id, engine_id, revision, document) VALUES (?, ?, ?, ?)',
            [$id, $data['spec']['spec']['engine'], $data['revision'], json_encode($data, JSON_THROW_ON_ERROR)]);
    }

    public function read(string $id): array
    {
        if ($this->unit->active()) {
            $this->unit->lock('demo-engine', $id);
        }
        $row = $this->sql->one('SELECT document FROM demo_engines WHERE id = ?', [$id]) ?? throw new DomainException('Unknown demo engine.');

        return json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function save(string $id, array $data): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('demo-engine', $id);
        $statement = $this->sql->execute('UPDATE demo_engines SET revision = ?, document = ? WHERE id = ? AND revision <= ?',
            [$data['revision'], json_encode($data, JSON_THROW_ON_ERROR), $id, $data['revision']]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Stale or missing demo instance.');
        }
    }
}
