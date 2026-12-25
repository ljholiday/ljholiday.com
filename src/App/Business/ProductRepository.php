<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/** Owns the product and service registry: slugs, publication state and routing metadata. */
final class ProductRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * $businessId defaults to the LJHoliday business itself -- every product before
     * multi-business support existed was always LJHoliday's own, so every call site that does
     * not yet name a business (every one of them before Phase 12) keeps that exact behavior
     * unchanged.
     *
     * @param array<string, mixed> $metadata
     */
    public function create(string $slug, string $name, string $productType, array $metadata = [], ?int $businessId = null): int
    {
        $this->assertAvailableSlug($slug);

        $statement = $this->db->prepare(
            "INSERT INTO products (slug, name, product_type, metadata, business_id)
             VALUES (?, ?, ?, ?, COALESCE(?, (SELECT id FROM businesses WHERE slug = 'ljholiday')))",
        );
        $statement->execute([$slug, $name, $productType, json_encode($metadata, JSON_THROW_ON_ERROR), $businessId]);

        return (int) $this->db->lastInsertId();
    }

    /** Merges new keys into a product's existing metadata; a draft only (a live product's terms should not shift under buyers). */
    public function updateMetadata(string $slug, array $metadata): void
    {
        $product = $this->find($slug);
        if ($product === null) {
            throw new DomainException("No product is registered at slug: {$slug}");
        }
        if ($product['status'] !== 'draft') {
            throw new DomainException("Only a draft product's metadata can be changed: {$slug}");
        }

        $merged = array_merge($product['metadata'], $metadata);
        $statement = $this->db->prepare('UPDATE products SET metadata = ? WHERE slug = ?');
        $statement->execute([json_encode($merged, JSON_THROW_ON_ERROR), $slug]);
    }

    public function publish(string $slug): void
    {
        $statement = $this->db->prepare(
            "UPDATE products SET status = 'published', published_at = NOW()
             WHERE slug = ? AND status IN ('draft', 'retired')",
        );
        $statement->execute([$slug]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No draft or retired product is registered at slug: {$slug}");
        }
    }

    public function retire(string $slug): void
    {
        $statement = $this->db->prepare(
            "UPDATE products SET status = 'retired', retired_at = NOW() WHERE slug = ? AND status = 'published'",
        );
        $statement->execute([$slug]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No published product is registered at slug: {$slug}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(string $slug): ?array
    {
        return $this->findOneWhere('slug = ?', [$slug]);
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->findOneWhere('id = ?', [$id]);
    }

    /** @param list<mixed> $parameters */
    private function findOneWhere(string $where, array $parameters): ?array
    {
        $statement = $this->db->prepare("SELECT * FROM products WHERE {$where}");
        $statement->execute($parameters);

        $product = $statement->fetch();
        if ($product === false) {
            return null;
        }

        $product['metadata'] = json_decode((string) $product['metadata'], true, flags: JSON_THROW_ON_ERROR);

        return $product;
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            $rows = $this->db->query('SELECT * FROM products ORDER BY slug')->fetchAll();
        } else {
            $statement = $this->db->prepare('SELECT * FROM products WHERE status = ? ORDER BY slug');
            $statement->execute([$status]);
            $rows = $statement->fetchAll();
        }

        // Decoded here, not left as a raw JSON string, exactly like find()/findById() --
        // otherwise isset($product['metadata']['x']) on a string silently and wrongly
        // evaluates to false for every key, rather than erroring loudly.
        return array_map(static function (array $row): array {
            $row['metadata'] = json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR);

            return $row;
        }, $rows);
    }

    /** Issue #85 corrective action (#86): does this specific business have at least one published product right now. */
    public function existsPublishedForBusiness(int $businessId): bool
    {
        $statement = $this->db->prepare("SELECT 1 FROM products WHERE business_id = ? AND status = 'published' LIMIT 1");
        $statement->execute([$businessId]);

        return $statement->fetchColumn() !== false;
    }

    public function isReservedSlug(string $slug): bool
    {
        return in_array($slug, ReservedSlugs::ALL, true);
    }

    private function assertAvailableSlug(string $slug): void
    {
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
            throw new DomainException('Slug must be lowercase letters, digits and hyphens.');
        }
        if ($this->isReservedSlug($slug)) {
            throw new DomainException("Slug is reserved for application use: {$slug}");
        }
        if ($this->find($slug) !== null) {
            throw new DomainException("Slug is already registered: {$slug}");
        }
        // A product and an agent-created site share one slug namespace: either one claiming a
        // name the other already holds would make /{slug} routing ambiguous.
        $statement = $this->db->prepare('SELECT 1 FROM sites WHERE slug = ?');
        $statement->execute([$slug]);
        if ($statement->fetchColumn() !== false) {
            throw new DomainException("Slug is already registered to a site: {$slug}");
        }
    }
}
