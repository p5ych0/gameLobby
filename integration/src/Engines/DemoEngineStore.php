<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

use DomainException;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Storage\RecordKind;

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

    /** Project spectator fields in PostgreSQL. No participant or controller IDs leave the server. */
    public function listings(string $engine, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $keys = array_map(static fn (InstanceId $id): string => $id->value, $ids);
        $rows = $this->sql->rows("WITH batch AS MATERIALIZED (
                SELECT id, revision, engine_id, document::jsonb AS state FROM demo_engines
                WHERE engine_id = ? AND id IN ($marks)
            )
            SELECT id, revision, (state->>'busy')::boolean AS busy,
            (state->>'closed')::boolean AS closed, (state->>'rounds')::bigint AS rounds,
            (state->>'consentInvalidations')::bigint AS invalidations,
            (state #>> '{spec,spec,fields,pockets}')::integer AS pockets,
            CASE WHEN jsonb_typeof(state->'members') = 'array' THEN jsonb_array_length(state->'members')
                 ELSE (SELECT count(*) FROM jsonb_object_keys(state->'members')) END AS participants
            FROM batch
            WHERE state #>> '{spec,spec,engine}' = engine_id AND (state->>'revision')::bigint = revision", [$engine, ...$keys]);
        $views = [];
        foreach ($rows as $row) {
            $data = ['rounds' => $row['rounds'], 'participants' => $row['participants'],
                'session_id' => null, 'ownParticipation' => null, 'consentInvalidations' => $row['invalidations']];
            if ($row['pockets'] !== null) {
                $data['pockets'] = $row['pockets'];
            }
            $views[$row['id']] = new ItemView(new InstanceId($row['id']), $row['revision'], $row['busy'],
                !$row['closed'] && !$row['busy'], data: $data);
        }
        if (count($views) !== count($keys)) {
            throw new DomainException('Unknown, stale or mismatched demo listing.');
        }

        return $views;
    }

    public function read(string $id, string $engine): array
    {
        if ($this->unit->active()) {
            $this->unit->lock('demo-engine', $id);
        }
        $row = $this->sql->one('SELECT revision, document FROM demo_engines WHERE id = ? AND engine_id = ?', [$id, $engine])
            ?? throw new DomainException('Unknown instance for this demo engine.');
        $state = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        if ($state['spec']['spec']['engine'] !== $engine || $state['revision'] !== $row['revision']) {
            throw new DomainException('Stale or mismatched demo instance.');
        }

        return $state;
    }

    public function requireActive(string $player): void
    {
        $store = new PgPlayerStore($this->unit);
        $store->lock(RecordKind::Profile, [$player]);
        (new ProfileRepository($store))->get(new PlayerId($player))->requireActive();
    }

    public function save(string $id, array $data): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('demo-engine', $id);
        $player = $data['busy'] ? (string) array_key_first($data['members']) : null;
        $statement = $this->sql->execute('UPDATE demo_engines SET revision = ?, document = ?, active_player = ? WHERE id = ? AND revision <= ?',
            [$data['revision'], json_encode($data, JSON_THROW_ON_ERROR), $player, $id, $data['revision']]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Stale or missing demo instance.');
        }
    }
}
