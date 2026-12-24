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
    <?php use LjHoliday\App\Admin\AdminLocalTime; ?>
    <section class="panel">
        <h2>Infrastructure</h2>

        <h3>Provider health</h3>
        <ul>
            <li>Frontier AI provider: <span class="badge <?= $infrastructure['providers']['frontier_ai'] ? 'is-good' : 'is-bad' ?>"><?= $infrastructure['providers']['frontier_ai'] ? 'configured' : 'not configured' ?></span></li>
            <li>Search provider: <span class="badge <?= $infrastructure['providers']['search'] ? 'is-good' : 'is-bad' ?>"><?= $infrastructure['providers']['search'] ? 'configured' : 'not configured' ?></span></li>
            <li>Outbound mail: <span class="badge <?= $infrastructure['providers']['outbound_mail'] ? 'is-good' : 'is-bad' ?>"><?= $infrastructure['providers']['outbound_mail'] ? 'enabled' : 'disabled' ?></span></li>
            <li>Stripe checkout: <span class="badge <?= $infrastructure['providers']['stripe'] ? 'is-good' : 'is-bad' ?>"><?= $infrastructure['providers']['stripe'] ? 'enabled' : 'disabled' ?></span></li>
            <li>Stripe reachable: <span class="badge <?= $infrastructure['providers']['stripe_reachable'] ? 'is-good' : 'is-bad' ?>"><?= $infrastructure['providers']['stripe_reachable'] ? 'yes' : 'no' ?></span></li>
        </ul>

        <h3>Queue status</h3>
        <dl class="stat-grid">
            <?php foreach ($infrastructure['queue']['counts'] as $status => $count): ?>
                <div><dt><?= htmlspecialchars($status) ?></dt><dd><?= (int) $count ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <p class="note">A failed task here is queue infrastructure failing to run a task at all (a
            worker crash, a stale claim, a database error) -- distinct from an objective's own
            reasoning being rejected, shown under Activity.</p>
        <h3>Recently failed tasks</h3>
        <table>
            <thead><tr><th>#</th><th>Type</th><th>Updated</th><th>Error</th></tr></thead>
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

        <h3>Server utilization</h3>
        <dl class="stat-grid">
            <div><dt>Load average</dt><dd><?= $infrastructure['load'] !== false ? implode(', ', array_map(static fn ($n) => number_format($n, 2), $infrastructure['load'])) : 'unavailable' ?></dd></div>
            <?php if ($infrastructure['memory'] !== null): ?>
                <div><dt>Memory available</dt><dd><?= number_format($infrastructure['memory']['available_bytes'] / 1048576, 0) ?> MB
                    <span class="note">of <?= number_format($infrastructure['memory']['total_bytes'] / 1048576, 0) ?> MB</span></dd></div>
            <?php endif; ?>
            <div><dt>Disk free</dt><dd><?= number_format($infrastructure['disk']['free_bytes'] / 1073741824, 1) ?> GB
                <span class="note">of <?= number_format($infrastructure['disk']['total_bytes'] / 1073741824, 1) ?> GB</span></dd></div>
        </dl>

        <h3>Open engineering tickets</h3>
        <p class="note">The business agent's own report_technical_limitation channel: a technical
            limitation it cannot resolve itself, reported directly rather than relayed by hand.
            Resolve with <code>bin/console engineering:resolve ID "summary"</code>.</p>
        <table>
            <thead><tr><th>#</th><th>Reported</th><th>Description</th></tr></thead>
            <tbody>
                <?php foreach ($infrastructure['engineering_tickets']['open'] as $ticket): ?>
                    <tr>
                        <td><?= (int) $ticket['id'] ?></td>
                        <td><?= htmlspecialchars(AdminLocalTime::format($ticket['created_at'], $ownerTimezone)) ?></td>
                        <td><?= htmlspecialchars($ticket['description']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($infrastructure['engineering_tickets']['open'] === []): ?>
                    <tr><td colspan="3">No open tickets.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Recently resolved</h3>
        <table>
            <thead><tr><th>#</th><th>Resolved</th><th>Description</th><th>Resolution</th></tr></thead>
            <tbody>
                <?php foreach ($infrastructure['engineering_tickets']['recently_resolved'] as $ticket): ?>
                    <tr>
                        <td><?= (int) $ticket['id'] ?></td>
                        <td><?= htmlspecialchars((string) $ticket['resolved_at']) ?></td>
                        <td><?= htmlspecialchars($ticket['description']) ?></td>
                        <td><?= htmlspecialchars((string) ($ticket['resolution_summary'] ?? '-')) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($infrastructure['engineering_tickets']['recently_resolved'] === []): ?>
                    <tr><td colspan="4">None yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
