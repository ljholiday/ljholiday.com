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
        <h2>Activity</h2>

        <h3>Decision history</h3>
        <p class="note">Every proposed action, in order, with its real rationale, cost and --
            for anything not executed -- the exact reason why, expandable per entry.</p>
        <ul class="decision-list">
            <?php foreach ($activity['proposals'] as $proposal): ?>
                <details>
                    <summary>
                        <span class="when"><?= htmlspecialchars(AdminLocalTime::format((string) $proposal['created_at'], $ownerTimezone)) ?></span>
                        <span class="badge <?= AdminStatusBadge::cssClass($proposal['status']) ?>"><?= htmlspecialchars($proposal['status']) ?></span>
                        <span class="action"><?= htmlspecialchars((string) ($proposal['action_type'] ?? $proposal['task_type'])) ?></span>
                        <span class="cost">$<?= number_format($proposal['cost_cents'] / 100, 4) ?></span>
                    </summary>
                    <div class="detail">
                        <p><strong>Task:</strong> <?= htmlspecialchars($proposal['task_type']) ?></p>
                        <?php if (($proposal['rationale'] ?? '') !== ''): ?>
                            <p><strong>Rationale:</strong> <?= htmlspecialchars((string) $proposal['rationale']) ?></p>
                        <?php endif; ?>
                        <?php if (($proposal['rejection_reason'] ?? null) !== null): ?>
                            <p><strong>Reason:</strong> <?= htmlspecialchars((string) $proposal['rejection_reason']) ?></p>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endforeach; ?>
            <?php if ($activity['proposals'] === []): ?>
                <li>No decisions yet.</li>
            <?php endif; ?>
        </ul>

        <h3>Objectives</h3>
        <p class="note">"Consecutive reasoning failures" and "Last reasoning failure" are specific to this
            objective's own scheduled reasoning attempts (a provider/parsing/validation
            problem with its own proposals) -- distinct from queue infrastructure failures,
            shown under Infrastructure &gt; Queue health. An objective reaching 3 consecutive
            reasoning failures is automatically blocked and spends nothing further until
            reactivated under Controls.</p>
        <table>
            <thead><tr><th>#</th><th>Status</th><th>Priority</th><th>Description</th><th>Consecutive reasoning failures</th><th>Last reasoning failure</th></tr></thead>
            <tbody>
                <?php foreach ($activity['objectives'] as $objective): ?>
                    <tr>
                        <td><?= (int) $objective['id'] ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($objective['status']) ?>"><?= htmlspecialchars($objective['status']) ?></span></td>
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
                        <td><span class="badge <?= AdminStatusBadge::cssClass($opportunity['status']) ?>"><?= htmlspecialchars($opportunity['status']) ?></span></td>
                        <td><?= htmlspecialchars((string) ($opportunity['evaluation_score'] ?? '-')) ?></td>
                        <td><?= htmlspecialchars($opportunity['description']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($activity['opportunities'] === []): ?>
                    <tr><td colspan="4">No opportunities yet.</td></tr>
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
                        <td><?= htmlspecialchars(AdminLocalTime::format((string) $event['occurred_at'], $ownerTimezone)) ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($event['level']) ?>"><?= htmlspecialchars($event['level']) ?></span></td>
                        <td><?= htmlspecialchars($event['summary']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($activity['events'] === []): ?>
                    <tr><td colspan="3">No events yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
