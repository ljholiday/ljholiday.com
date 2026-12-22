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
                <dt>Expenses</dt><dd>$<?= number_format($financials['expense_cents'] / 100, 4) ?>
                    (ledger + AI inference + administrative, excluding Shelfpress)</dd>
                <dt>Net profit</dt><dd>$<?= number_format($financials['net_cents'] / 100, 4) ?></dd>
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

        <section>
            <h2>Activity</h2>

            <h3>Objectives</h3>
            <p>"Consecutive reasoning failures" and "Last reasoning failure" are specific to this
                objective's own scheduled reasoning attempts (a provider/parsing/validation
                problem with its own proposals) -- distinct from queue infrastructure failures,
                shown separately under Infrastructure &gt; Queue health below. An objective
                reaching 3 consecutive reasoning failures is automatically blocked (status
                changes to "blocked") and spends nothing further until reactivated here.</p>
            <table>
                <thead><tr><th>#</th><th>Status</th><th>Priority</th><th>Description</th><th>Consecutive reasoning failures</th><th>Last reasoning failure</th></tr></thead>
                <tbody>
                    <?php foreach ($activity['objectives'] as $objective): ?>
                        <tr>
                            <td><?= (int) $objective['id'] ?></td>
                            <td><?= htmlspecialchars($objective['status']) ?></td>
                            <td><?= (int) $objective['priority'] ?></td>
                            <td><?= htmlspecialchars($objective['description']) ?></td>
                            <td><?= (int) $objective['consecutive_failure_count'] ?></td>
                            <td><?= htmlspecialchars((string) ($objective['last_failure_reason'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($activity['objectives'] === []): ?>
                        <tr><td colspan="6">No objectives set.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Opportunities</h3>
            <table>
                <thead><tr><th>#</th><th>Status</th><th>Score</th><th>Description</th></tr></thead>
                <tbody>
                    <?php foreach ($activity['opportunities'] as $opportunity): ?>
                        <tr>
                            <td><?= (int) $opportunity['id'] ?></td>
                            <td><?= htmlspecialchars($opportunity['status']) ?></td>
                            <td><?= htmlspecialchars((string) ($opportunity['evaluation_score'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars($opportunity['description']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($activity['opportunities'] === []): ?>
                        <tr><td colspan="4">No opportunities yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Recent decisions and actions</h3>
            <table>
                <thead><tr><th>#</th><th>When</th><th>Status</th><th>Task</th><th>Action</th><th>Cost</th></tr></thead>
                <tbody>
                    <?php foreach ($activity['proposals'] as $proposal): ?>
                        <tr>
                            <td><?= (int) $proposal['id'] ?></td>
                            <td><?= htmlspecialchars((string) $proposal['created_at']) ?></td>
                            <td><?= htmlspecialchars($proposal['status']) ?></td>
                            <td><?= htmlspecialchars($proposal['task_type']) ?></td>
                            <td><?= htmlspecialchars((string) ($proposal['action_type'] ?? '-')) ?></td>
                            <td>$<?= number_format($proposal['cost_cents'] / 100, 4) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($activity['proposals'] === []): ?>
                        <tr><td colspan="6">No decisions yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Recent research evidence</h3>
            <table>
                <thead><tr><th>#</th><th>Query</th><th>Source</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($activity['research_evidence'] as $evidence): ?>
                        <tr>
                            <td><?= (int) $evidence['id'] ?></td>
                            <td><?= htmlspecialchars($evidence['query']) ?></td>
                            <td><a href="<?= htmlspecialchars($evidence['source_url']) ?>"><?= htmlspecialchars($evidence['title']) ?></a></td>
                            <td><?= htmlspecialchars((string) ($evidence['retrieval_status'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($activity['research_evidence'] === []): ?>
                        <tr><td colspan="4">No research evidence yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Recent events</h3>
            <table>
                <thead><tr><th>When</th><th>Level</th><th>Summary</th></tr></thead>
                <tbody>
                    <?php foreach ($activity['events'] as $event): ?>
                        <tr>
                            <td><?= htmlspecialchars((string) $event['occurred_at']) ?></td>
                            <td><?= htmlspecialchars($event['level']) ?></td>
                            <td><?= htmlspecialchars($event['summary']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($activity['events'] === []): ?>
                        <tr><td colspan="3">No events yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </section>

        <section>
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
                            <td><?= htmlspecialchars($product['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($commerce['products'] === []): ?>
                        <tr><td colspan="4">No products yet.</td></tr>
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
                            <td><?= htmlspecialchars($prospect['status']) ?></td>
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
                            <td><?= htmlspecialchars((string) $reversal['created_at']) ?></td>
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
                            <td><?= htmlspecialchars((string) $message['occurred_at']) ?></td>
                            <td><?= htmlspecialchars($message['direction']) ?></td>
                            <td><?= htmlspecialchars($message['status']) ?></td>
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

        <section>
            <h2>Infrastructure</h2>

            <dl>
                <dt>System load (1 / 5 / 15 min)</dt>
                <dd><?= implode(' / ', array_map(static fn (float $v): string => number_format($v, 2), $infrastructure['load'])) ?></dd>
                <dt>Memory</dt>
                <dd>
                    <?php if ($infrastructure['memory'] === null): ?>
                        not available
                    <?php else: ?>
                        <?= number_format(($infrastructure['memory']['total_bytes'] - $infrastructure['memory']['available_bytes']) / 1024 / 1024 / 1024, 2) ?> GB used
                        of <?= number_format($infrastructure['memory']['total_bytes'] / 1024 / 1024 / 1024, 2) ?> GB
                    <?php endif; ?>
                </dd>
                <dt>Disk</dt>
                <dd>
                    <?php if ($infrastructure['disk']['free_bytes'] === false): ?>
                        not available
                    <?php else: ?>
                        <?= number_format(($infrastructure['disk']['total_bytes'] - $infrastructure['disk']['free_bytes']) / 1024 / 1024 / 1024, 2) ?> GB used
                        of <?= number_format($infrastructure['disk']['total_bytes'] / 1024 / 1024 / 1024, 2) ?> GB
                    <?php endif; ?>
                </dd>
            </dl>

            <h3>Queue health</h3>
            <dl>
                <?php foreach ($infrastructure['queue']['counts'] as $status => $count): ?>
                    <dt><?= htmlspecialchars($status) ?></dt><dd><?= (int) $count ?></dd>
                <?php endforeach; ?>
            </dl>
            <p>Queue infrastructure failures: a task that failed for any reason at the dispatcher
                level (a missing handler, an unhandled exception in a non-reasoning task) --
                distinct from a reasoning failure specific to one objective's own proposals,
                shown under Activity &gt; Objectives above.</p>
            <table>
                <thead><tr><th>#</th><th>Task</th><th>Updated</th><th>Error</th></tr></thead>
                <tbody>
                    <?php foreach ($infrastructure['queue']['recent_failed'] as $task): ?>
                        <tr>
                            <td><?= (int) $task['id'] ?></td>
                            <td><?= htmlspecialchars($task['task_type']) ?></td>
                            <td><?= htmlspecialchars((string) $task['updated_at']) ?></td>
                            <td><?= htmlspecialchars((string) ($task['last_error'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($infrastructure['queue']['recent_failed'] === []): ?>
                        <tr><td colspan="4">No failed tasks.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Provider configuration</h3>
            <ul>
                <?php foreach ($infrastructure['providers'] as $name => $configured): ?>
                    <li><?= htmlspecialchars(str_replace('_', ' ', $name)) ?>: <?= $configured ? 'yes' : 'no' ?></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section>
            <h2>Controls</h2>

            <p>Autonomous operation is currently
                <strong><?= $controls['suspended'] ? 'suspended' : 'resumed' ?></strong>.</p>
            <form method="post" action="/admin/controls/<?= $controls['suspended'] ? 'resume' : 'suspend' ?>">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <button type="submit"><?= $controls['suspended'] ? 'Resume' : 'Suspend' ?></button>
            </form>

            <h3>Budgets</h3>
            <form method="post" action="/admin/controls/budget">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <label>
                    AI daily budget (cents)
                    <input type="number" step="0.0001" min="0" name="ai_daily_budget_cents"
                        value="<?= htmlspecialchars((string) $controls['ai_daily_budget_cents']) ?>">
                </label>
                <label>
                    Total operating capital (cents)
                    <input type="number" step="0.0001" min="0" name="total_operating_capital_cents"
                        value="<?= htmlspecialchars((string) $controls['total_operating_capital_cents']) ?>">
                </label>
                <button type="submit">Save budgets</button>
            </form>

            <h3>Objectives</h3>
            <?php foreach ($controls['objectives'] as $objective): ?>
                <form method="post" action="/admin/controls/objectives/<?= (int) $objective['id'] ?>">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                    <p>#<?= (int) $objective['id'] ?>
                        <?php if ((int) $objective['consecutive_failure_count'] > 0): ?>
                            -- <?= (int) $objective['consecutive_failure_count'] ?> consecutive reasoning failure(s):
                            <?= htmlspecialchars((string) ($objective['last_failure_reason'] ?? '')) ?>
                        <?php endif; ?>
                    </p>
                    <label>
                        Description
                        <textarea name="description" rows="2"><?= htmlspecialchars($objective['description']) ?></textarea>
                    </label>
                    <label>
                        Status
                        <select name="status">
                            <?php foreach (['active', 'completed', 'blocked'] as $status): ?>
                                <option value="<?= $status ?>" <?= $objective['status'] === $status ? 'selected' : '' ?>><?= $status ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        Priority
                        <input type="number" name="priority" value="<?= (int) $objective['priority'] ?>">
                    </label>
                    <button type="submit">Save</button>
                </form>
            <?php endforeach; ?>

            <h4>New objective</h4>
            <form method="post" action="/admin/controls/objectives">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <label>
                    Description
                    <textarea name="description" rows="3"></textarea>
                </label>
                <label>
                    Priority
                    <input type="number" name="priority" value="0">
                </label>
                <button type="submit">Create objective</button>
            </form>
        </section>
    </main>
</body>
</html>
