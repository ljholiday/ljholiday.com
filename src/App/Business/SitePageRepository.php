<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * A site's pages and their version history. A version row is never updated or deleted: the
 * current content is simply the highest version_number for a page, and reverting is nothing
 * more than inserting a new version whose spec copies an earlier one's -- full history always
 * stays on file, with no separate "current" flag that could fall out of sync.
 */
final class SitePageRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findPage(int $siteId, string $pageSlug): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM site_pages WHERE site_id = ? AND slug = ?');
        $statement->execute([$siteId, $pageSlug]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function allPages(int $siteId): array
    {
        $statement = $this->db->prepare('SELECT * FROM site_pages WHERE site_id = ? ORDER BY slug');
        $statement->execute([$siteId]);

        return $statement->fetchAll();
    }

    private function createPage(int $siteId, string $pageSlug): int
    {
        $statement = $this->db->prepare('INSERT INTO site_pages (site_id, slug) VALUES (?, ?)');
        $statement->execute([$siteId, $pageSlug]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array{version_number: int, spec: array<string, mixed>}|null */
    public function currentVersion(int $pageId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT version_number, spec FROM site_page_versions WHERE site_page_id = ? ORDER BY version_number DESC LIMIT 1',
        );
        $statement->execute([$pageId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return ['version_number' => (int) $row['version_number'], 'spec' => json_decode((string) $row['spec'], true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @return list<array{version_number: int, spec: array<string, mixed>, created_at: string}> */
    public function listVersions(int $pageId): array
    {
        $statement = $this->db->prepare(
            'SELECT version_number, spec, created_at FROM site_page_versions WHERE site_page_id = ? ORDER BY version_number DESC',
        );
        $statement->execute([$pageId]);

        return array_map(static fn (array $row): array => [
            'version_number' => (int) $row['version_number'],
            'spec' => json_decode((string) $row['spec'], true, flags: JSON_THROW_ON_ERROR),
            'created_at' => $row['created_at'],
        ], $statement->fetchAll());
    }

    /**
     * Finds the page (creating it, within $maxPagesPerSite, if this is its first version) and
     * appends a new version, never overwriting or deleting the one before it.
     *
     * @param array<string, mixed> $spec
     */
    public function addVersion(int $siteId, string $pageSlug, array $spec, int $maxPagesPerSite): int
    {
        $page = $this->findPage($siteId, $pageSlug);
        if ($page === null) {
            $existingPages = count($this->allPages($siteId));
            if ($existingPages >= $maxPagesPerSite) {
                throw new DomainException("Maximum number of pages per site ({$maxPagesPerSite}) already reached for this site.");
            }
            $pageId = $this->createPage($siteId, $pageSlug);
            $nextVersion = 1;
        } else {
            $pageId = (int) $page['id'];
            $current = $this->currentVersion($pageId);
            $nextVersion = $current === null ? 1 : $current['version_number'] + 1;
        }

        $statement = $this->db->prepare(
            'INSERT INTO site_page_versions (site_page_id, version_number, spec) VALUES (?, ?, ?)',
        );
        $statement->execute([$pageId, $nextVersion, json_encode($spec, JSON_THROW_ON_ERROR)]);

        return $pageId;
    }

    /** Reverting is an ordinary new version whose spec copies an earlier one's -- never a destructive rewrite. */
    public function revertToVersion(int $siteId, string $pageSlug, int $targetVersionNumber): int
    {
        $page = $this->findPage($siteId, $pageSlug);
        if ($page === null) {
            throw new DomainException("No page '{$pageSlug}' exists for this site.");
        }
        $pageId = (int) $page['id'];

        $statement = $this->db->prepare(
            'SELECT spec FROM site_page_versions WHERE site_page_id = ? AND version_number = ?',
        );
        $statement->execute([$pageId, $targetVersionNumber]);
        $row = $statement->fetch();
        if ($row === false) {
            throw new DomainException("Page '{$pageSlug}' has no version {$targetVersionNumber} to revert to.");
        }

        $spec = json_decode((string) $row['spec'], true, flags: JSON_THROW_ON_ERROR);
        $current = $this->currentVersion($pageId);
        $nextVersion = $current === null ? 1 : $current['version_number'] + 1;

        $insert = $this->db->prepare(
            'INSERT INTO site_page_versions (site_page_id, version_number, spec) VALUES (?, ?, ?)',
        );
        $insert->execute([$pageId, $nextVersion, json_encode($spec, JSON_THROW_ON_ERROR)]);

        return $pageId;
    }
}
