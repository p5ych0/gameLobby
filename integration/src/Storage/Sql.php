<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use PDO;
use PDOStatement;
use SensitiveParameter;

final readonly class Sql
{
    public function __construct(private PgUnit $unit)
    {
    }

    public function execute(string $query, #[SensitiveParameter] array $parameters = []): PDOStatement
    {
        $statement = $this->unit->connection()->prepare($query);
        $statement->execute($parameters);

        return $statement;
    }

    public function one(string $query, #[SensitiveParameter] array $parameters = []): ?array
    {
        $row = $this->execute($query, $parameters)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function rows(string $query, #[SensitiveParameter] array $parameters = []): array
    {
        return $this->execute($query, $parameters)->fetchAll(PDO::FETCH_ASSOC);
    }
}
