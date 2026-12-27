<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Storage\RepositoryInterface;
use App\Core\Storage\StorageException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use PDOStatement;

/**
 * Keeps one collection in one table. It converts between the column types and the
 * PHP types of a record, so services never see how a value is stored.
 *
 * Table and column names come only from the definition given in code; every value
 * is sent as a parameter of a prepared statement.
 */
final class MySqlRepository implements RepositoryInterface
{
    /** Column types. INT and TEXT need no conversion on the way in. */
    public const INT = 'int';
    public const TEXT = 'text';
    public const BOOL = 'bool';
    /** DECIMAL that is read as an int when it has no fraction, such as a number of days. */
    public const DAYS = 'days';
    /** DATETIME in the application's time zone, exchanged as ISO 8601 text. */
    public const DATETIME = 'datetime';

    /**
     * @param array<string, string>       $columns Column => type, without "id"
     * @param array<string, list<string>> $unique  Unique index name => the fields it covers
     * @param array<string, scalar>       $unused  Required columns that are not part of a
     *        record: written with this value on insert, never read or updated
     */
    public function __construct(
        private readonly Database $database,
        private readonly string $table,
        private readonly array $columns,
        private readonly array $unique = [],
        private readonly array $unused = [],
    ) {
    }

    public function findAll(): array
    {
        return array_map($this->toRecord(...), $this->execute($this->select() . ' ORDER BY id')->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $row = $this->execute($this->select() . ' WHERE id = ?', [$id])->fetch();

        return $row === false ? null : $this->toRecord($row);
    }

    public function create(array $data): array
    {
        $values = [...$this->toRow($data), ...array_values($this->unused)];
        $columns = [...array_keys($data), ...array_keys($this->unused)];
        $names = implode(', ', array_map(static fn (string $c): string => "`$c`", $columns));
        $marks = implode(', ', array_fill(0, count($values), '?'));

        $this->execute("INSERT INTO `{$this->table}` ($names) VALUES ($marks)", $values);
        $id = (int) $this->database->pdo()->lastInsertId();

        return $this->findById($id) ?? throw new StorageException("A new {$this->table} row cannot be read back.");
    }

    public function update(int $id, array $data): ?array
    {
        $this->write($id, $data);

        return $this->findById($id);
    }

    public function updateIfMatches(int $id, array $expected, array $data): ?array
    {
        // Also rejects an empty $expected, which would silently be a plain update.
        $this->toRow($expected);
        $this->toRow($data);

        return $this->transaction(function () use ($id, $expected, $data): ?array {
            // FOR UPDATE keeps the row unchanged until this transaction ends.
            $row = $this->execute($this->select() . ' WHERE id = ? FOR UPDATE', [$id])->fetch();

            if ($row === false) {
                return null;
            }

            $current = $this->toRecord($row);

            // Compared in PHP: the database's collation would ignore letter case.
            foreach ($expected as $field => $value) {
                if ($current[$field] !== $value) {
                    throw new ConflictException('The record was changed by another request.');
                }
            }

            return $this->update($id, $data);
        });
    }

    public function delete(int $id): bool
    {
        return $this->execute("DELETE FROM `{$this->table}` WHERE id = ?", [$id])->rowCount() > 0;
    }

    /** @param array<string, scalar|null> $data */
    private function write(int $id, array $data): void
    {
        $values = $this->toRow($data);
        $set = implode(', ', array_map(static fn (string $c): string => "`$c` = ?", array_keys($data)));

        $this->execute("UPDATE `{$this->table}` SET $set WHERE id = ?", [...$values, $id]);
    }

    private function transaction(Closure $operation): mixed
    {
        return (new MySqlIntegrityLock($this->database))->run($operation);
    }

    private function select(): string
    {
        $names = implode(', ', array_map(static fn (string $c): string => "`$c`", array_keys($this->columns)));

        return "SELECT id, $names FROM `{$this->table}`";
    }

    /** @param list<scalar|null> $values */
    private function execute(string $sql, array $values = []): PDOStatement
    {
        try {
            $statement = $this->database->pdo()->prepare($sql);
            $statement->execute($values);

            return $statement;
        } catch (PDOException $e) {
            throw $this->translate($e);
        }
    }

    /** The database's own constraints back up the checks made by the services. */
    private function translate(PDOException $e): ConflictException|StorageException
    {
        [, $code, $message] = $e->errorInfo + [null, null, ''];

        if ($code === 1062 && preg_match("/for key '(?:\w+\.)?(\w+)'/", $message, $found) && isset($this->unique[$found[1]])) {
            return new DuplicateValueException($this->unique[$found[1]]);
        }

        return match ($code) {
            1451 => new ConflictException('This record is still in use.'),
            1452 => new ConflictException('A referenced record does not exist.'),
            default => new StorageException("Query on {$this->table} failed: {$e->getMessage()}", 0, $e),
        };
    }

    /**
     * @param array<mixed> $data
     * @return list<scalar|null> Values in the order of $data, ready for the database
     */
    private function toRow(array $data): array
    {
        if ($data === []) {
            throw new InvalidArgumentException('A record needs at least one field.');
        }

        $values = [];

        foreach ($data as $field => $value) {
            if (!isset($this->columns[$field])) {
                throw new InvalidArgumentException("Unknown field for {$this->table}: $field");
            }

            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException("Invalid value for field: $field");
            }

            $values[] = match (true) {
                $value === null => null,
                is_bool($value) => (int) $value,
                // PDO would keep only 14 significant digits; var_export() keeps them all.
                is_float($value) => var_export($value, true),
                $this->columns[$field] === self::DATETIME => (new DateTimeImmutable($value))
                    ->setTimezone(new DateTimeZone(date_default_timezone_get()))
                    ->format('Y-m-d H:i:s'),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, scalar|null>
     */
    private function toRecord(array $row): array
    {
        $record = ['id' => (int) $row['id']];

        foreach ($this->columns as $column => $type) {
            $value = $row[$column];
            $record[$column] = $value === null ? null : match ($type) {
                self::INT => (int) $value,
                self::BOOL => (bool) $value,
                self::DAYS => (float) $value === floor((float) $value) ? (int) $value : (float) $value,
                self::DATETIME => (new DateTimeImmutable($value))->format(DATE_ATOM),
                default => (string) $value,
            };
        }

        return $record;
    }
}
