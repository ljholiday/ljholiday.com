<?php

declare(strict_types=1);

namespace LjHoliday\App\Database;

use PDO;

/** Builds the single PDO connection used by business, task-queue and routing code. */
final class Connection
{
    /** @param array{host: string, port: string, name: string, user: string, password: string, charset: string} $config */
    public static function make(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['name'],
            $config['charset'],
        );

        $pdo = new PDO($dsn, $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");

        return $pdo;
    }
}
