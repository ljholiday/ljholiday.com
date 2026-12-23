<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use PDO;

/** Owns order rows: the Checkout-to-fulfillment state for one purchase attempt. */
final class OrderRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function create(int $productId): array
    {
        $key = bin2hex(random_bytes(32));
        $this->db->prepare('INSERT INTO orders (access_key, product_id) VALUES (?, ?)')->execute([$key, $productId]);

        return ['id' => (int) $this->db->lastInsertId(), 'access_key' => $key];
    }

    public function attachSession(int $orderId, string $sessionId): void
    {
        $this->db->prepare('UPDATE orders SET session_id = ?, reconcile_at = NOW() + INTERVAL 10 MINUTE WHERE id = ?')
            ->execute([$sessionId, $orderId]);
    }

    /** Idempotent: a second call with the same session for an already-paid order changes nothing. */
    public function markPaid(string $sessionId, string $paymentIntent, string $email, int $amountTotalCents, string $currency, int $orderId): bool
    {
        $statement = $this->db->prepare(
            'UPDATE orders SET session_id = ?, payment_intent = ?, email = ?, amount_total_cents = ?, currency = ?, paid_at = NOW()
             WHERE id = ? AND (session_id = ? OR session_id IS NULL) AND paid_at IS NULL',
        );
        $statement->execute([$sessionId, $paymentIntent, $email, $amountTotalCents, $currency, $orderId, $sessionId]);

        return $statement->rowCount() === 1;
    }

    public function recordReversal(int $orderId, string $paymentIntent, string $reason, int $amountCents): void
    {
        $this->db->prepare(
            'INSERT IGNORE INTO order_reversals (payment_intent, order_id, reason, amount_cents) VALUES (?, ?, ?, ?)',
        )->execute([$paymentIntent, $orderId, $reason, $amountCents]);
    }

    public function rescheduleReconcile(int $orderId, ?string $reconcileAt): void
    {
        $this->db->prepare('UPDATE orders SET reconcile_at = ? WHERE id = ? AND paid_at IS NULL')->execute([$reconcileAt, $orderId]);
    }

    public function recordDownload(int $orderId): void
    {
        $this->db->prepare('UPDATE orders SET downloads = downloads + 1 WHERE id = ?')->execute([$orderId]);
    }

    /** @return array<string, mixed>|null */
    public function findByAccessKey(string $accessKey): ?array
    {
        return $this->findOneWhere('o.access_key = ?', [$accessKey]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->findOneWhere('o.id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByPaymentIntent(string $paymentIntent): ?array
    {
        return $this->findOneWhere('o.payment_intent = ?', [$paymentIntent]);
    }

    /** @return list<array<string, mixed>> */
    public function dueForReconciliation(int $limit = 5): array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM orders WHERE paid_at IS NULL AND session_id IS NOT NULL
             AND reconcile_at <= NOW() AND created_at >= NOW() - INTERVAL 2 DAY
             ORDER BY reconcile_at LIMIT ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function recentPaid(int $limit = 25): array
    {
        $statement = $this->db->prepare(
            'SELECT o.id, o.access_key, o.email, o.amount_total_cents, o.currency, o.paid_at, o.downloads, p.slug AS product_slug
             FROM orders o
             JOIN products p ON p.id = o.product_id
             WHERE o.paid_at IS NOT NULL
             ORDER BY o.paid_at DESC LIMIT ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * How many of each product's orders actually completed, successfully paid and never
     * reversed -- the numerator the business agent needs to compute a real conversion rate
     * against PageViewRepository's visit counts (Section 13 of the owner's mandate), as
     * opposed to amount_cents, which answers how much, not how many.
     *
     * @return array<string, int> keyed by product slug
     */
    public function paidCountsByProduct(): array
    {
        $rows = $this->db->query(
            'SELECT p.slug AS slug, COUNT(*) AS paid_count
             FROM orders o
             JOIN products p ON p.id = o.product_id
             LEFT JOIN order_reversals r ON r.order_id = o.id
             WHERE o.paid_at IS NOT NULL AND r.order_id IS NULL
             GROUP BY p.slug',
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['slug']] = (int) $row['paid_count'];
        }

        return $counts;
    }

    /** @return list<array<string, mixed>> */
    public function recentReversals(int $limit = 25): array
    {
        $statement = $this->db->prepare(
            'SELECT r.payment_intent, r.reason, r.amount_cents, r.created_at, o.email, p.slug AS product_slug
             FROM order_reversals r
             JOIN orders o ON o.id = r.order_id
             JOIN products p ON p.id = o.product_id
             ORDER BY r.created_at DESC LIMIT ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** @param list<mixed> $parameters */
    private function findOneWhere(string $where, array $parameters): ?array
    {
        $statement = $this->db->prepare(
            "SELECT o.*, r.reason AS reversal_reason FROM orders o
             LEFT JOIN order_reversals r ON r.order_id = o.id
             WHERE {$where}",
        );
        $statement->execute($parameters);
        $order = $statement->fetch();

        return $order === false ? null : $order;
    }
}
