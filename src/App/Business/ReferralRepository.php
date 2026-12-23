<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * One opaque, first-party token per link the agent actually publishes -- no fingerprinting, no
 * cookie, no third-party tracker: the token rides along in the URL itself, straight through to
 * Stripe metadata at the point of sale, on whichever of the three businesses' own checkout
 * flows the visitor completes. recordConversion() is the single attribution hook point, keyed
 * uniquely on ledger_entry_id so re-processing the same sale (a reconciliation retry, a webhook
 * redelivery) is always a safe no-op.
 */
final class ReferralRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{id: int, token: string, url: string} */
    public function create(int $businessId, ?int $campaignId, ?int $discoveryId, ?int $socialPublicationId, string $targetPath): array
    {
        $business = $this->businessWebsite($businessId);
        if ($business === null) {
            throw new DomainException("Business {$businessId} does not exist.");
        }

        $token = bin2hex(random_bytes(12));
        $statement = $this->db->prepare(
            'INSERT INTO referrals (business_id, campaign_id, social_publication_id, discovery_id, token, target_path)
             VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$businessId, $campaignId, $socialPublicationId, $discoveryId, $token, $targetPath]);

        return ['id' => (int) $this->db->lastInsertId(), 'token' => $token, 'url' => $this->buildUrl($business, $targetPath, $token)];
    }

    /** @return array<string, mixed>|null */
    public function findByToken(string $token): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM referrals WHERE token = ?');
        $statement->execute([$token]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** Idempotent: a ledger entry already attributed is never attributed a second time. */
    public function recordConversion(int $referralId, int $ledgerEntryId): void
    {
        $statement = $this->db->prepare('INSERT IGNORE INTO referral_conversions (referral_id, ledger_entry_id) VALUES (?, ?)');
        $statement->execute([$referralId, $ledgerEntryId]);
    }

    /** @return list<array<string, mixed>> recently created referral links for a business, most recent first */
    public function recentForBusiness(int $businessId, int $limit = 10): array
    {
        $statement = $this->db->prepare('SELECT * FROM referrals WHERE business_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
        $statement->execute([$businessId]);
        $business = $this->businessWebsite($businessId);

        return array_map(
            fn (array $row): array => $row + ['url' => $business !== null ? $this->buildUrl($business, $row['target_path'], $row['token']) : null],
            $statement->fetchAll(),
        );
    }

    /** @return array{conversions: int, revenue_cents: int} */
    public function attributionForCampaign(int $campaignId): array
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) AS conversions, COALESCE(SUM(l.amount_cents), 0) AS revenue_cents
             FROM referral_conversions rc
             JOIN referrals r ON r.id = rc.referral_id
             JOIN ledger_entries l ON l.id = rc.ledger_entry_id AND l.entry_type = "revenue"
             WHERE r.campaign_id = ?',
        );
        $statement->execute([$campaignId]);
        $row = $statement->fetch();

        return ['conversions' => (int) $row['conversions'], 'revenue_cents' => (int) $row['revenue_cents']];
    }

    /** @return array{id: int, slug: string, website_url: string}|null */
    private function businessWebsite(int $businessId): ?array
    {
        $statement = $this->db->prepare('SELECT id, slug, website_url FROM businesses WHERE id = ?');
        $statement->execute([$businessId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @param array{website_url: string} $business */
    private function buildUrl(array $business, string $targetPath, string $token): string
    {
        $base = rtrim($business['website_url'], '/');
        $path = '/' . ltrim($targetPath, '/');
        $separator = str_contains($path, '?') ? '&' : '?';

        return $base . $path . $separator . 'ljref=' . $token;
    }
}
