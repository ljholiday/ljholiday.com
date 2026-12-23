<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use LjHoliday\App\Agent\SitePresentationSchema;
use PDO;

/**
 * Owns the site registry: agent-created public presences under their own directory, plus the
 * one permanent storefront site ('website') whose pages hold a presentation skin for the
 * already-existing, already-working public pages and purchase flow rather than full sections.
 */
final class SiteRepository
{
    public const PERMANENT_SLUG = 'website';

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param list<array{label: string, href: string}> $nav */
    public function create(string $slug, string $name, string $themeKey, array $nav): int
    {
        $this->assertAvailableSlug($slug);
        if (!in_array($themeKey, SitePresentationSchema::THEMES, true)) {
            throw new DomainException("Unknown theme_key: {$themeKey}");
        }

        $existing = (int) $this->db->query(
            "SELECT COUNT(*) FROM sites WHERE status != 'retired'",
        )->fetchColumn();
        if ($existing >= SitePresentationSchema::MAX_SITES) {
            throw new DomainException('Maximum number of active sites (' . SitePresentationSchema::MAX_SITES . ') already reached; retire one before creating another.');
        }

        $statement = $this->db->prepare(
            'INSERT INTO sites (slug, name, theme_key, nav, status) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->execute([$slug, $name, $themeKey, json_encode($nav, JSON_THROW_ON_ERROR), 'draft']);

        return (int) $this->db->lastInsertId();
    }

    /** Idempotent: creates the permanent storefront site row on first use, otherwise returns it unchanged. */
    public function findOrCreatePermanentWebsiteSite(): array
    {
        $site = $this->find(self::PERMANENT_SLUG);
        if ($site !== null) {
            return $site;
        }

        $statement = $this->db->prepare(
            'INSERT INTO sites (slug, name, theme_key, nav, status, is_permanent) VALUES (?, ?, ?, ?, ?, 1)',
        );
        $statement->execute([self::PERMANENT_SLUG, 'LJHoliday', 'minimal', json_encode([], JSON_THROW_ON_ERROR), 'published']);

        return (array) $this->find(self::PERMANENT_SLUG);
    }

    /** @param ?list<array{label: string, href: string}> $nav */
    public function updatePresentation(int $siteId, ?string $themeKey, ?array $nav): void
    {
        if ($themeKey === null && $nav === null) {
            return;
        }
        if ($themeKey !== null && !in_array($themeKey, SitePresentationSchema::THEMES, true)) {
            throw new DomainException("Unknown theme_key: {$themeKey}");
        }

        $sets = [];
        $params = [];
        if ($themeKey !== null) {
            $sets[] = 'theme_key = ?';
            $params[] = $themeKey;
        }
        if ($nav !== null) {
            $sets[] = 'nav = ?';
            $params[] = json_encode($nav, JSON_THROW_ON_ERROR);
        }
        $params[] = $siteId;

        $statement = $this->db->prepare('UPDATE sites SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $statement->execute($params);
    }

    public function publish(string $slug): void
    {
        $statement = $this->db->prepare(
            "UPDATE sites SET status = 'published' WHERE slug = ? AND status IN ('draft', 'retired')",
        );
        $statement->execute([$slug]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No draft or retired site is registered at slug: {$slug}");
        }
    }

    public function retire(string $slug): void
    {
        $site = $this->find($slug);
        if ($site === null) {
            throw new DomainException("No site is registered at slug: {$slug}");
        }
        if ((bool) $site['is_permanent']) {
            throw new DomainException("The permanent storefront site cannot be retired: {$slug}");
        }

        $statement = $this->db->prepare("UPDATE sites SET status = 'retired' WHERE slug = ? AND status = 'published'");
        $statement->execute([$slug]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No published site is registered at slug: {$slug}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(string $slug): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM sites WHERE slug = ?');
        $statement->execute([$slug]);

        return $this->decodeOrNull($statement->fetch());
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM sites WHERE id = ?');
        $statement->execute([$id]);

        return $this->decodeOrNull($statement->fetch());
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            $rows = $this->db->query('SELECT * FROM sites ORDER BY slug')->fetchAll();
        } else {
            $statement = $this->db->prepare('SELECT * FROM sites WHERE status = ? ORDER BY slug');
            $statement->execute([$status]);
            $rows = $statement->fetchAll();
        }

        return array_map(fn (array $row): array => $this->decode($row), $rows);
    }

    /** @param array<string, mixed>|false $row */
    private function decodeOrNull($row): ?array
    {
        return $row === false ? null : $this->decode($row);
    }

    /** @param array<string, mixed> $row */
    private function decode(array $row): array
    {
        $row['nav'] = json_decode((string) $row['nav'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    private function assertAvailableSlug(string $slug): void
    {
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
            throw new DomainException('Slug must be lowercase letters, digits and hyphens.');
        }
        if (in_array($slug, ReservedSlugs::ALL, true)) {
            throw new DomainException("Slug is reserved for application use: {$slug}");
        }
        if ($this->find($slug) !== null) {
            throw new DomainException("Slug is already registered: {$slug}");
        }
        $statement = $this->db->prepare('SELECT 1 FROM products WHERE slug = ?');
        $statement->execute([$slug]);
        if ($statement->fetchColumn() !== false) {
            throw new DomainException("Slug is already registered to a product: {$slug}");
        }
    }
}
