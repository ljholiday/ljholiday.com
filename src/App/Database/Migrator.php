<?php

declare(strict_types=1);

namespace LjHoliday\App\Database;

use PDO;
use RuntimeException;

/**
 * Applies numbered SQL files from migrations/ and records them in schema_migrations.
 * Refuses to run against a database outside the dedicated LJHoliday schema; the caller
 * supplies the expected name pattern from configuration, since what a deployment's
 * database is actually named (e.g. shared-hosting account prefixes) is environment-specific.
 */
final class Migrator
{
    private const LOCK_NAME = 'ljholiday:migrate';

    public function __construct(
        private readonly PDO $db,
        private readonly string $migrationsPath,
        private readonly string $expectedDatabasePattern,
    ) {
    }

    /** @return list<array{migration: string, applied: bool}> */
    public function status(): array
    {
        $applied = $this->appliedChecksums();
        $result = [];
        foreach ($this->migrationFiles() as $file) {
            $result[] = ['migration' => basename($file), 'applied' => isset($applied[basename($file)])];
        }

        return $result;
    }

    public function up(): int
    {
        $this->assertExpectedDatabase();

        $lockStatement = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $lockStatement->execute([self::LOCK_NAME]);
        $locked = (int) $lockStatement->fetchColumn() === 1;
        if (!$locked) {
            throw new RuntimeException('Another migration run holds the LJHoliday migration lock.');
        }

        try {
            $this->ensureLedgerTable();
            $applied = $this->appliedChecksums();
            $ran = 0;

            foreach ($this->migrationFiles() as $file) {
                $name = basename($file);
                $sql = file_get_contents($file);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException("Cannot read migration {$name} or it is empty.");
                }

                $checksum = hash('sha256', $sql);
                if (isset($applied[$name]) && $applied[$name] !== $checksum) {
                    throw new RuntimeException("Checksum mismatch for applied migration: {$name}");
                }
                if (isset($applied[$name])) {
                    continue;
                }

                $this->runMultiStatement($sql);
                $this->db->prepare('INSERT INTO schema_migrations (migration, checksum) VALUES (?, ?)')
                    ->execute([$name, $checksum]);
                $ran++;
            }

            return $ran;
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([self::LOCK_NAME]);
        }
    }

    private function runMultiStatement(string $sql): void
    {
        // Native prepares cannot run multiple ;-separated statements; emulate for this query only.
        $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        try {
            $result = $this->db->query($sql);
            while ($result->nextRowset()) {
                // Drain every statement result before the connection can be reused.
            }
            $result->closeCursor();
        } finally {
            $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
    }

    private function assertExpectedDatabase(): void
    {
        $name = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!preg_match($this->expectedDatabasePattern, $name)) {
            throw new RuntimeException("Refusing to migrate unexpected database: {$name}");
        }
    }

    private function ensureLedgerTable(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(255) NOT NULL UNIQUE,
            checksum CHAR(64) NOT NULL,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** @return array<string, string> migration filename => checksum */
    private function appliedChecksums(): array
    {
        $tables = $this->db->query('SHOW TABLES LIKE ' . $this->db->quote('schema_migrations'))->fetchColumn();
        if (!$tables) {
            return [];
        }

        return $this->db->query('SELECT migration, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return list<string> */
    private function migrationFiles(): array
    {
        $files = glob($this->migrationsPath . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        return $files;
    }
}
