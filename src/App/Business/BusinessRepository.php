<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * The business registry: every business this engine operates for or measures acquisition on
 * behalf of (LJHoliday itself, plus any other business whose products, audiences and
 * acquisition performance it tracks independently). New businesses are added as rows here, not
 * as application code changes.
 */
final class BusinessRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function create(string $slug, string $name, string $websiteUrl, bool $hasLocalIntegration = false): int
    {
        if (!preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/D', $slug)) {
            throw new DomainException('Business slug must be lowercase letters, digits and underscores.');
        }
        if ($this->findBySlug($slug) !== null) {
            throw new DomainException("A business is already registered at slug: {$slug}");
        }

        $statement = $this->db->prepare(
            'INSERT INTO businesses (slug, name, website_url, has_local_integration) VALUES (?, ?, ?, ?)',
        );
        $statement->execute([$slug, $name, $websiteUrl, $hasLocalIntegration ? 1 : 0]);

        return (int) $this->db->lastInsertId();
    }

    public function updateProfile(int $id, ?string $brandVoice = null, ?string $valueProposition = null): void
    {
        if ($this->findById($id) === null) {
            throw new DomainException("No business is registered with id: {$id}");
        }

        $statement = $this->db->prepare('UPDATE businesses SET brand_voice = ?, value_proposition = ? WHERE id = ?');
        $statement->execute([$brandVoice, $valueProposition, $id]);
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->findOneWhere('slug = ?', [$slug]);
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->findOneWhere('id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            return $this->db->query('SELECT * FROM businesses ORDER BY slug')->fetchAll();
        }

        $statement = $this->db->prepare('SELECT * FROM businesses WHERE status = ? ORDER BY slug');
        $statement->execute([$status]);

        return $statement->fetchAll();
    }

    /** @param list<mixed> $parameters */
    private function findOneWhere(string $where, array $parameters): ?array
    {
        $statement = $this->db->prepare("SELECT * FROM businesses WHERE {$where}");
        $statement->execute($parameters);

        $business = $statement->fetch();

        return $business === false ? null : $business;
    }
}
