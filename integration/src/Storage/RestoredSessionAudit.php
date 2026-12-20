<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\GameIntegration\Cards\CardView;
use Throwable;

/** Only the current session is needed to resume play. Detached historical rows are retained. */
final readonly class RestoredSessionAudit
{
    private const string SESSION = 'Current table session or checkpoint is inconsistent.';
    private const string METADATA = 'Restored table metadata differs from its document.';

    private SessionRows $sessions;
    private TableCodec $codec;

    public function __construct(private PgUnit $unit)
    {
        $this->sessions = new SessionRows($unit);
        $this->codec = RestoredCardWork::tableCodec();
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $sql->execute(<<<'SQL'
                DECLARE restored_sessions NO SCROLL CURSOR FOR
                SELECT t.id AS table_key, t.owner_id, t.bank_id, t.revision AS table_revision, t.status,
                    t.match_id AS table_match, t.session_id, t.listing,
                    CASE WHEN t.document IS JSON OBJECT WITH UNIQUE KEYS THEN t.document END AS document,
                    s.id, s.table_id, s.match_id, s.revision,
                    CASE WHEN s.checkpoint IS JSON OBJECT WITH UNIQUE KEYS THEN s.checkpoint END AS checkpoint
                FROM game_tables t LEFT JOIN game_sessions s ON s.id = t.session_id
                SQL);
            while (($rows = $sql->rows('FETCH FORWARD 32 FROM restored_sessions')) !== []) {
                foreach ($rows as $row) {
                    $this->metadata($row, $this->restore($row));
                }
            }
        });
    }

    private function restore(array $row): Table
    {
        $document = json_decode($row['document'] ?? '', true, 64);
        if (!is_array($document) || !is_array($document['invitations'] ?? null) || !array_key_exists('match', $document)
            || !is_array($document['history'] ?? null) || !array_all($document['history'], RestoredCardWork::validScores(...))
            || (isset($document['settlement']) && !RestoredCardWork::validScores($document['settlement']))) {
            throw new DomainException(self::SESSION);
        }
        $match = $document['match'];
        $context = $match['context'] ?? null;
        if (($match !== null && (!is_array($context) || !isset($context['session_id'], $context['match_id'], $document['id'])
                || array_key_exists('session', $match) || $row['checkpoint'] === null))
            || $row['session_id'] !== ($context['session_id'] ?? null) || $row['table_match'] !== ($context['match_id'] ?? null)) {
            throw new DomainException(self::SESSION);
        }
        try {
            return $this->codec->decode($this->sessions->restore($document, $row));
        } catch (Throwable $error) {
            throw new DomainException(self::SESSION, previous: $error);
        }
    }

    private function metadata(array $row, Table $table): void
    {
        $listing = json_decode($row['listing'], true, 16);
        if ($row['table_key'] !== $table->id || $row['owner_id'] !== $table->ownerId
            || $row['bank_id'] !== PgTableStore::bankId($table) || $row['table_revision'] !== $table->revision()
            || $row['status'] !== $table->status()->value || !is_array($listing)
            || !RestoredFields::match((new CardView())->listing($table)->toArray(), $listing)) {
            throw new DomainException(self::METADATA);
        }
    }
}
