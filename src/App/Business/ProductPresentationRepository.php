<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * A product's own commercial presentation (headline, description, highlights), insert-only
 * versioned exactly like SitePageRepository's site pages: "current" is always the highest
 * version_number row for that product, and reverting is just appending a new version that
 * copies an older one's spec -- full history always stays on file, nothing is ever rewritten
 * or deleted.
 */
final class ProductPresentationRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @param array<string, mixed> $spec */
    public function addVersion(int $productId, array $spec): int
    {
        $next = $this->nextVersionNumber($productId);

        $statement = $this->db->prepare(
            'INSERT INTO product_presentation_versions (product_id, version_number, spec) VALUES (?, ?, ?)',
        );
        $statement->execute([$productId, $next, json_encode($spec, JSON_THROW_ON_ERROR)]);

        return (int) $this->db->lastInsertId();
    }

    private function nextVersionNumber(int $productId): int
    {
        $statement = $this->db->prepare('SELECT COALESCE(MAX(version_number), 0) + 1 FROM product_presentation_versions WHERE product_id = ?');
        $statement->execute([$productId]);

        return (int) $statement->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function currentVersion(int $productId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM product_presentation_versions WHERE product_id = ? ORDER BY version_number DESC LIMIT 1',
        );
        $statement->execute([$productId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        $row['spec'] = json_decode((string) $row['spec'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function listVersions(int $productId): array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM product_presentation_versions WHERE product_id = ? ORDER BY version_number',
        );
        $statement->execute([$productId]);

        return array_map(static function (array $row): array {
            $row['spec'] = json_decode((string) $row['spec'], true, flags: JSON_THROW_ON_ERROR);

            return $row;
        }, $statement->fetchAll());
    }

    public function revertToVersion(int $productId, int $toVersion): int
    {
        $statement = $this->db->prepare(
            'SELECT spec FROM product_presentation_versions WHERE product_id = ? AND version_number = ?',
        );
        $statement->execute([$productId, $toVersion]);
        $spec = $statement->fetchColumn();
        if ($spec === false) {
            throw new DomainException("Product {$productId} has no presentation version {$toVersion}.");
        }

        return $this->addVersion($productId, json_decode((string) $spec, true, flags: JSON_THROW_ON_ERROR));
    }
}
