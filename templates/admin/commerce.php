<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body class="admin">
<?php require __DIR__ . '/_header.php'; ?>
<main class="admin-main">
    <?php
    use LjHoliday\App\Admin\AdminStatusBadge;
    use LjHoliday\App\Admin\AdminLocalTime;
    ?>
    <section class="panel">
        <h2>Commerce</h2>

        <h3>Products</h3>
        <table>
            <thead><tr><th>Slug</th><th>Name</th><th>Type</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['products'] as $product): ?>
                    <tr>
                        <td><?= htmlspecialchars($product['slug']) ?></td>
                        <td><?= htmlspecialchars($product['name']) ?></td>
                        <td><?= htmlspecialchars($product['product_type']) ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($product['status']) ?>"><?= htmlspecialchars($product['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['products'] === []): ?>
                    <tr><td colspan="4">No products yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Acquisition</h3>
        <table>
            <thead><tr><th>Slug</th><th>Views (7d)</th><th>Views (all time)</th><th>Paid orders</th><th>Conversion</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['acquisition_by_product'] as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['slug']) ?></td>
                        <td><?= (int) $row['views_last_7_days'] ?></td>
                        <td><?= (int) $row['views_all_time'] ?></td>
                        <td><?= (int) $row['paid_orders_all_time'] ?></td>
                        <td><?= $row['views_all_time'] > 0 ? number_format($row['paid_orders_all_time'] / $row['views_all_time'] * 100, 1) . '%' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['acquisition_by_product'] === []): ?>
                    <tr><td colspan="5">No products yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Prospects</h3>
        <table>
            <thead><tr><th>#</th><th>Email</th><th>Status</th><th>Channel</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['prospects'] as $prospect): ?>
                    <tr>
                        <td><?= (int) $prospect['id'] ?></td>
                        <td><?= htmlspecialchars($prospect['email']) ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($prospect['status']) ?>"><?= htmlspecialchars($prospect['status']) ?></span></td>
                        <td><?= htmlspecialchars($prospect['channel']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['prospects'] === []): ?>
                    <tr><td colspan="4">No prospects yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Orders</h3>
        <table>
            <thead><tr><th>#</th><th>Paid</th><th>Product</th><th>Email</th><th>Amount</th><th>Downloads</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['orders'] as $order): ?>
                    <tr>
                        <td><?= (int) $order['id'] ?></td>
                        <td><?= htmlspecialchars((string) $order['paid_at']) ?></td>
                        <td><?= htmlspecialchars($order['product_slug']) ?></td>
                        <td><?= htmlspecialchars((string) ($order['email'] ?? '-')) ?></td>
                        <td>$<?= number_format((int) $order['amount_total_cents'] / 100, 2) ?></td>
                        <td><?= (int) $order['downloads'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['orders'] === []): ?>
                    <tr><td colspan="6">No paid orders yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Refunds</h3>
        <table>
            <thead><tr><th>When</th><th>Product</th><th>Email</th><th>Amount</th><th>Reason</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['reversals'] as $reversal): ?>
                    <tr>
                        <td><?= htmlspecialchars(AdminLocalTime::format($reversal['created_at'], $ownerTimezone)) ?></td>
                        <td><?= htmlspecialchars($reversal['product_slug']) ?></td>
                        <td><?= htmlspecialchars((string) ($reversal['email'] ?? '-')) ?></td>
                        <td>$<?= number_format($reversal['amount_cents'] / 100, 2) ?></td>
                        <td><?= htmlspecialchars($reversal['reason']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['reversals'] === []): ?>
                    <tr><td colspan="5">No refunds.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Correspondence</h3>
        <table>
            <thead><tr><th>When</th><th>Direction</th><th>Status</th><th>From</th><th>To</th><th>Subject</th></tr></thead>
            <tbody>
                <?php foreach ($commerce['messages'] as $message): ?>
                    <tr>
                        <td><?= htmlspecialchars(AdminLocalTime::format($message['occurred_at'], $ownerTimezone)) ?></td>
                        <td><?= htmlspecialchars($message['direction']) ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($message['status']) ?>"><?= htmlspecialchars($message['status']) ?></span></td>
                        <td><?= htmlspecialchars($message['email_from']) ?></td>
                        <td><?= htmlspecialchars($message['email_to']) ?></td>
                        <td><?= htmlspecialchars($message['subject']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($commerce['messages'] === []): ?>
                    <tr><td colspan="6">No correspondence yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
