<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Storage\StorageException;
use PDO;
use PDOException;
use SensitiveParameter;

/**
 * The application's one MySQL connection. It opens on first use, so that routes
 * without data, such as health, work while the database is down.
 */
final class Database
{
    private ?PDO $pdo = null;

    /** @param array{host: ?string, port: int, name: ?string, user: ?string, password: ?string} $config */
    public function __construct(#[SensitiveParameter] private readonly array $config)
    {
    }

    public function name(): string
    {
        return (string) $this->config['name'];
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    private function connect(): PDO
    {
        ['host' => $host, 'port' => $port, 'name' => $name, 'user' => $user, 'password' => $password] = $this->config;

        foreach (['DB_HOST' => $host, 'DB_NAME' => $name, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $password] as $key => $value) {
            if ($value === null || $value === '') {
                throw new StorageException("The setting $key is missing.");
            }
        }

        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Real prepared statements: values never become part of the SQL text.
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            // After waiting for a lock, a transaction must see what the holder committed.
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        } catch (PDOException $e) {
            // Logged, never sent to a client. PDO's message names the user and host, not the password.
            throw new StorageException("Cannot connect to the database: {$e->getMessage()}");
        }

        return $pdo;
    }
}
