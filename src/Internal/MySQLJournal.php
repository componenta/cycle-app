<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Internal;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\StatementInterface;
use RuntimeException;

/** @internal Resolve once per writer and journal during a command's preflight. */
final readonly class MySQLJournal
{
    private string $charset;
    private string $collation;

    public function __construct(private DriverInterface $writer, string $table)
    {
        // A new migration table inherits the database defaults. An existing
        // column may use a different charset and collation from the connection.
        $statement = $writer->query(<<<'SQL'
            SELECT COALESCE(c.CHARACTER_SET_NAME, s.DEFAULT_CHARACTER_SET_NAME),
                   COALESCE(c.COLLATION_NAME, s.DEFAULT_COLLATION_NAME)
            FROM information_schema.SCHEMATA s
            LEFT JOIN information_schema.COLUMNS c
              ON c.TABLE_SCHEMA = s.SCHEMA_NAME AND c.TABLE_NAME = ? AND c.COLUMN_NAME = 'migration'
            WHERE s.SCHEMA_NAME = DATABASE()
            SQL, [$table]);
        try {
            $row = $statement->fetch(StatementInterface::FETCH_NUM);
        } finally {
            $statement->close();
        }
        if (!is_array($row) || !is_string($row[0] ?? null) || !is_string($row[1] ?? null)
            || !preg_match('/\A[a-zA-Z0-9_]+\z/', $row[0]) || !preg_match('/\A[a-zA-Z0-9_]+\z/', $row[1])
        ) {
            throw new RuntimeException('Cannot determine the MySQL migration journal collation.');
        }
        [$this->charset, $this->collation] = $row;
    }

    /**
     * Compare all names from the same second in one read-only query.
     * @param non-empty-list<string> $names
     * @return array{int, int}|null
     */
    public function duplicate(array $names): ?array
    {
        $rows = [];
        foreach (array_keys($names) as $index) {
            $rows[] = "SELECT $index AS pos, CONVERT(? USING $this->charset) COLLATE $this->collation AS label";
        }
        $statement = $this->writer->query(
            'SELECT MIN(pos), MAX(pos) FROM (' . implode(' UNION ALL ', $rows)
            . ') AS candidates GROUP BY label HAVING COUNT(*) > 1 LIMIT 1',
            $names,
        );
        try {
            $pair = $statement->fetch(StatementInterface::FETCH_NUM);
            if ($pair === false) {
                return null;
            }
            if (!is_array($pair) || !is_numeric($pair[0] ?? null) || !is_numeric($pair[1] ?? null)) {
                throw new RuntimeException('Invalid migration journal comparison result.');
            }
            return [(int) $pair[0], (int) $pair[1]];
        } finally {
            $statement->close();
        }
    }
}
