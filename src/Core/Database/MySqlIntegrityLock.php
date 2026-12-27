<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Storage\IntegrityLock;
use App\Core\Storage\StorageException;
use Closure;
use Throwable;

/**
 * Runs the operation in a transaction that first locks the single row of the
 * IntegrityLock table. Only one such transaction runs at a time, so a check and
 * the write that depends on it cannot be interleaved with another writer.
 * If the operation throws, everything it wrote is rolled back.
 */
final class MySqlIntegrityLock implements IntegrityLock
{
    public function __construct(private readonly Database $database)
    {
    }

    public function run(Closure $operation): mixed
    {
        $pdo = $this->database->pdo();

        // Already inside: join that transaction.
        if ($pdo->inTransaction()) {
            return $operation();
        }

        $pdo->beginTransaction();

        try {
            if ($pdo->query('SELECT id FROM IntegrityLock WHERE id = 1 FOR UPDATE')->fetch() === false) {
                throw new StorageException('The integrity lock row is missing. Run bin/migrate.php.');
            }

            $result = $operation();
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            // The server may already have rolled back, for example after a deadlock.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}
