<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
    <main>
        <header>
            <h1>LJHoliday admin</h1>
            <form method="post" action="/admin/logout">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <button type="submit">Log out</button>
            </form>
        </header>

        <section>
            <h2>Financials</h2>
            <dl>
                <dt>Revenue</dt><dd>$<?= number_format($financials['revenue_cents'] / 100, 2) ?></dd>
                <dt>Expenses</dt><dd>$<?= number_format($financials['expense_cents'] / 100, 2) ?></dd>
                <dt>Net profit</dt><dd>$<?= number_format($financials['net_cents'] / 100, 2) ?></dd>
                <dt>Operating capital remaining</dt>
                <dd>$<?= number_format($financials['remaining_capital_cents'] / 100, 4) ?>
                    of $<?= number_format($financials['total_capital_cents'] / 100, 2) ?></dd>
                <dt>AI budget today</dt>
                <dd>$<?= number_format($financials['spent_today_cents'] / 100, 4) ?>
                    of $<?= number_format($financials['daily_budget_cents'] / 100, 2) ?></dd>
                <dt>Administrative/diagnostic calls</dt>
                <dd>$<?= number_format($financials['administrative_summary']['total_cents'] / 100, 4) ?>
                    (<?= (int) $financials['administrative_summary']['estimated_count'] ?> estimated,
                    <?= (int) $financials['administrative_summary']['confirmed_count'] ?> confirmed)</dd>
            </dl>

            <h3>Stripe balance</h3>
            <?php if ($financials['stripe_balance'] === null): ?>
                <p>Not available: checkout is not enabled.</p>
            <?php elseif ($financials['stripe_balance']['error']): ?>
                <p>Could not reach Stripe just now.</p>
            <?php else: ?>
                <ul>
                    <?php foreach ($financials['stripe_balance']['available'] as $entry): ?>
                        <li>Available: <?= number_format($entry['amount_cents'] / 100, 2) ?> <?= htmlspecialchars(strtoupper((string) $entry['currency'])) ?></li>
                    <?php endforeach; ?>
                    <?php foreach ($financials['stripe_balance']['pending'] as $entry): ?>
                        <li>Pending: <?= number_format($entry['amount_cents'] / 100, 2) ?> <?= htmlspecialchars(strtoupper((string) $entry['currency'])) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <h3>By product</h3>
            <table>
                <thead><tr><th>Product</th><th>Revenue</th><th>Expense</th><th>Net</th></tr></thead>
                <tbody>
                    <?php foreach ($financials['by_product'] as $row): ?>
                        <tr>
                            <td><?= htmlspecialchars($row['slug'] ?? '(unattributed)') ?></td>
                            <td>$<?= number_format($row['revenue_cents'] / 100, 2) ?></td>
                            <td>$<?= number_format($row['expense_cents'] / 100, 2) ?></td>
                            <td>$<?= number_format($row['net_cents'] / 100, 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <h3>Recent ledger entries</h3>
            <table>
                <thead><tr><th>When</th><th>Type</th><th>Amount</th><th>Source</th><th>Product</th><th>Description</th></tr></thead>
                <tbody>
                    <?php foreach ($financials['recent_entries'] as $entry): ?>
                        <tr>
                            <td><?= htmlspecialchars($entry['occurred_at']) ?></td>
                            <td><?= htmlspecialchars($entry['entry_type']) ?></td>
                            <td>$<?= number_format($entry['amount_cents'] / 100, 2) ?></td>
                            <td><?= htmlspecialchars($entry['source']) ?></td>
                            <td><?= htmlspecialchars($entry['product_slug'] ?? '-') ?></td>
                            <td><?= htmlspecialchars($entry['description']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($financials['recent_entries'] === []): ?>
                        <tr><td colspan="6">No ledger entries yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </section>
    </main>
</body>
</html>
