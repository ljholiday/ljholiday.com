<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/** Deterministic, auditable record of revenue and expense, attributed to a product where known. */
final class LedgerRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Records one entry. When $externalReference is given and already recorded, the entry is
     * skipped and null is returned, so callers can safely replay the same payment notification.
     */
    public function record(
        string $entryType,
        int $amountCents,
        string $description,
        ?int $productId = null,
        string $currency = 'usd',
        string $source = 'manual',
        ?string $externalReference = null,
        ?string $occurredAt = null,
    ): ?int {
        if (!in_array($entryType, ['revenue', 'expense'], true)) {
            throw new DomainException("Unknown ledger entry type: {$entryType}");
        }
        if ($amountCents <= 0) {
            throw new DomainException('Ledger amounts must be a positive number of cents.');
        }

        $verb = $externalReference === null ? 'INSERT' : 'INSERT IGNORE';
        $statement = $this->db->prepare(
            "{$verb} INTO ledger_entries
                (product_id, entry_type, amount_cents, currency, description, source, external_reference, occurred_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()))",
        );
        $statement->execute([
            $productId, $entryType, $amountCents, $currency, $description, $source, $externalReference, $occurredAt,
        ]);

        return $statement->rowCount() === 1 ? (int) $this->db->lastInsertId() : null;
    }

    /** @return list<array{slug: string|null, revenue_cents: int, expense_cents: int, net_cents: int}> */
    public function totalsByProduct(): array
    {
        $rows = $this->db->query(
            "SELECT p.slug AS slug,
                    SUM(CASE WHEN l.entry_type = 'revenue' THEN l.amount_cents ELSE 0 END) AS revenue_cents,
                    SUM(CASE WHEN l.entry_type = 'expense' THEN l.amount_cents ELSE 0 END) AS expense_cents
             FROM ledger_entries l
             LEFT JOIN products p ON p.id = l.product_id
             GROUP BY p.slug
             ORDER BY p.slug",
        )->fetchAll();

        return array_map(static function (array $row): array {
            $revenue = (int) $row['revenue_cents'];
            $expense = (int) $row['expense_cents'];

            return ['slug' => $row['slug'], 'revenue_cents' => $revenue, 'expense_cents' => $expense, 'net_cents' => $revenue - $expense];
        }, $rows);
    }

    /** @return array{revenue_cents: int, expense_cents: int, net_cents: int} */
    public function totals(): array
    {
        $row = $this->db->query(
            "SELECT
                SUM(CASE WHEN entry_type = 'revenue' THEN amount_cents ELSE 0 END) AS revenue_cents,
                SUM(CASE WHEN entry_type = 'expense' THEN amount_cents ELSE 0 END) AS expense_cents
             FROM ledger_entries",
        )->fetch();

        $revenue = (int) ($row['revenue_cents'] ?? 0);
        $expense = (int) ($row['expense_cents'] ?? 0);

        return ['revenue_cents' => $revenue, 'expense_cents' => $expense, 'net_cents' => $revenue - $expense];
    }

    /**
     * Same shape as totals(), with one or more sources' entries left out. Used to keep every
     * pre-existing, independently-run business's reconciled history (source='shelfpress',
     * source='provenance_disclosure') out of the autonomous agent's own $100 operating-capital
     * ceiling -- that cap bounds what the agent itself spends, not a storefront it does not
     * control and never fulfills for.
     *
     * @param list<string> $sources
     * @return array{revenue_cents: int, expense_cents: int, net_cents: int}
     */
    public function totalsExcludingSources(array $sources): array
    {
        $placeholders = implode(',', array_fill(0, count($sources), '?'));
        $statement = $this->db->prepare(
            "SELECT
                SUM(CASE WHEN entry_type = 'revenue' THEN amount_cents ELSE 0 END) AS revenue_cents,
                SUM(CASE WHEN entry_type = 'expense' THEN amount_cents ELSE 0 END) AS expense_cents
             FROM ledger_entries WHERE source NOT IN ({$placeholders})",
        );
        $statement->execute($sources);
        $row = $statement->fetch();

        $revenue = (int) ($row['revenue_cents'] ?? 0);
        $expense = (int) ($row['expense_cents'] ?? 0);

        return ['revenue_cents' => $revenue, 'expense_cents' => $expense, 'net_cents' => $revenue - $expense];
    }

    /**
     * External references of revenue entries from one source, recorded within a lookback
     * window -- used to find transactions worth re-checking for a refund or dispute that
     * happened after the transaction was first discovered and recorded, not only within its
     * original discovery window.
     *
     * @return list<string>
     */
    public function recentRevenueReferences(string $source, int $lookbackDays, int $limit = 50): array
    {
        $statement = $this->db->prepare(
            "SELECT external_reference FROM ledger_entries
             WHERE source = ? AND entry_type = 'revenue' AND external_reference IS NOT NULL
               AND occurred_at >= NOW() - INTERVAL ? DAY
             ORDER BY occurred_at DESC LIMIT ?",
        );
        $statement->bindValue(1, $source);
        $statement->bindValue(2, $lookbackDays, PDO::PARAM_INT);
        $statement->bindValue(3, $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(static fn (array $row): string => (string) $row['external_reference'], $statement->fetchAll());
    }

    /** Call only right after recording a new revenue entry: true exactly when that was the first one ever. */
    public function isFirstEverRevenue(): bool
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM ledger_entries WHERE entry_type = 'revenue'")->fetchColumn() === 1;
    }

    /** @return list<array{id: int, entry_type: string, amount_cents: int, description: string, source: string, product_slug: string|null, occurred_at: string}> */
    public function recent(int $limit = 25): array
    {
        $statement = $this->db->prepare(
            "SELECT l.id, l.entry_type, l.amount_cents, l.description, l.source, p.slug AS product_slug, l.occurred_at
             FROM ledger_entries l
             LEFT JOIN products p ON p.id = l.product_id
             ORDER BY l.occurred_at DESC, l.id DESC
             LIMIT ?",
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Sum already recorded under external references starting with this prefix -- used to compute a delta against a provider's current cumulative figure (e.g. total refunded) without double-counting what a prior sweep already recorded. */
    public function sumByReferencePrefix(string $prefix): int
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(SUM(amount_cents), 0) FROM ledger_entries WHERE external_reference LIKE ?",
        );
        $statement->execute([$prefix . '%']);

        return (int) $statement->fetchColumn();
    }
}
