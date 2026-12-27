<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Applies the files of database/migrations in name order and records them in the
 * "migrations" table. Each file returns ['up' => [...], 'down' => [...]] and, if
 * it creates a table that holds data, 'table'.
 *
 * MySQL commits every CREATE and ALTER at once, so a transaction cannot undo
 * them. That is why each file makes one change. A single statement happens fully
 * or not at all; if a later statement of a file fails, its 'down' is run. The
 * files before it stay applied and recorded.
 */
final class Migrator
{
    public function __construct(private readonly Database $database, private readonly string $directory)
    {
    }

    /** @return array<string, bool> Migration name => whether it is applied */
    public function status(): array
    {
        $applied = $this->applied();
        $status = [];

        foreach (array_keys($this->files()) as $name) {
            $status[$name] = isset($applied[$name]);
        }

        return $status;
    }

    /** @return list<string> The migrations applied by this run */
    public function migrate(): array
    {
        return $this->exclusively(function (): array {
            $applied = $this->applied();
            $pending = array_diff_key($this->files(), $applied);

            // A table that no migration made belongs to someone else. Check before changing anything.
            $existing = $this->pdo()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($pending as $migration) {
                if (isset($migration['table']) && in_array($migration['table'], $existing, true)) {
                    throw new RuntimeException(
                        "Table {$migration['table']} already exists in {$this->database->name()}, but no migration "
                        . 'created it. Nothing was changed. Use an empty database.',
                    );
                }
            }

            $batch = $applied === [] ? 1 : max($applied) + 1;

            foreach ($pending as $name => $migration) {
                $this->apply($migration);
                $this->pdo()->prepare('INSERT INTO migrations (name, batch) VALUES (?, ?)')->execute([$name, $batch]);
            }

            return array_keys($pending);
        });
    }

    /**
     * Undoes the last batch, newest first.
     *
     * @return list<string> The migrations undone
     * @throws RuntimeException if that would delete rows and $force is false
     */
    public function rollback(bool $force = false): array
    {
        return $this->exclusively(function () use ($force): array {
            $applied = $this->applied();

            if ($applied === []) {
                return [];
            }

            $last = max($applied);
            $names = array_reverse(array_keys(array_filter($applied, static fn (int $batch): bool => $batch === $last)));
            $files = $this->files();
            $filled = [];

            foreach ($names as $name) {
                $migration = $files[$name] ?? throw new RuntimeException("The file of migration $name is missing.");
                $table = $migration['table'] ?? null;

                if ($table !== null && $this->pdo()->query("SELECT 1 FROM `$table` LIMIT 1")->fetch() !== false) {
                    $filled[] = $table;
                }
            }

            if ($filled !== [] && !$force) {
                throw new RuntimeException(
                    'Rolling back would delete the rows of: ' . implode(', ', $filled)
                    . '. Nothing was changed. Back them up, then add --force.',
                );
            }

            foreach ($names as $name) {
                foreach ($files[$name]['down'] as $sql) {
                    $this->pdo()->exec($sql);
                }
                $this->pdo()->prepare('DELETE FROM migrations WHERE name = ?')->execute([$name]);
            }

            return $names;
        });
    }

    /** @param array{up: list<string>, down: list<string>} $migration */
    private function apply(array $migration): void
    {
        foreach ($migration['up'] as $done => $sql) {
            try {
                $this->pdo()->exec($sql);
            } catch (PDOException $e) {
                // Not after the first statement: there is nothing to undo, and 'down'
                // could then drop something this file did not create.
                if ($done > 0) {
                    foreach ($migration['down'] as $undo) {
                        $this->pdo()->exec($undo);
                    }
                }

                throw $e;
            }
        }
    }

    /** @return array<string, array{up: list<string>, down: list<string>, table?: string}> */
    private function files(): array
    {
        $files = [];

        foreach (glob("{$this->directory}/*.php") as $file) {
            $files[basename($file, '.php')] = require $file;
        }

        return $files;
    }

    /** @return array<string, int> Name => batch, in the order applied */
    private function applied(): array
    {
        $this->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS migrations (
                name VARCHAR(190) NOT NULL PRIMARY KEY,
                batch INT NOT NULL,
                appliedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        );

        return $this->pdo()->query('SELECT name, batch FROM migrations ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Stops two runs from changing the schema at the same time. */
    private function exclusively(callable $operation): array
    {
        $name = "migrate:{$this->database->name()}";
        $lock = $this->pdo()->prepare('SELECT GET_LOCK(?, 60)');
        $lock->execute([$name]);

        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration is running.');
        }

        try {
            return $operation();
        } finally {
            $this->pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    private function pdo(): PDO
    {
        return $this->database->pdo();
    }
}
