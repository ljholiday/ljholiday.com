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
    <section class="panel">
        <h2>Controls</h2>
        <p class="note">Suspend/resume moved to the header above -- it applies everywhere, not just here.</p>

        <h3>Budgets</h3>
        <form class="admin-form" method="post" action="/admin/controls/budget">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <label>AI daily budget (cents)
                <input type="number" step="1" min="0" name="ai_daily_budget_cents" value="<?= htmlspecialchars((string) $controls['ai_daily_budget_cents']) ?>">
            </label>
            <label>Total operating capital (cents)
                <input type="number" step="1" min="0" name="total_operating_capital_cents" value="<?= htmlspecialchars((string) $controls['total_operating_capital_cents']) ?>">
            </label>
            <button type="submit" class="primary">Save budgets</button>
        </form>

        <h3>Display timezone</h3>
        <p class="note">Every stored time stays UTC; this only changes how a time is shown to you across this dashboard. Currently <?= htmlspecialchars((string) $ownerTimezone) ?>.</p>
        <form class="admin-form" method="post" action="/admin/controls/timezone">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <label>Timezone
                <select name="owner_timezone">
                    <?php foreach ($controls['availableTimezones'] as $timezoneOption): ?>
                        <option value="<?= htmlspecialchars($timezoneOption) ?>" <?= $timezoneOption === $ownerTimezone ? 'selected' : '' ?>><?= htmlspecialchars($timezoneOption) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="primary">Save timezone</button>
        </form>

        <h3>New objective</h3>
        <form class="admin-form" method="post" action="/admin/controls/objectives">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <label>Description
                <input type="text" name="description" required>
            </label>
            <label>Priority
                <input type="number" step="1" name="priority" value="0">
            </label>
            <button type="submit" class="primary">Create objective</button>
        </form>

        <h3>Objectives</h3>
        <?php foreach ($controls['objectives'] as $objective): ?>
            <form class="admin-form objective-form" method="post" action="/admin/controls/objectives/<?= (int) $objective['id'] ?>">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <p class="objective-meta">#<?= (int) $objective['id'] ?>
                    <?php if ((int) $objective['consecutive_failure_count'] > 0): ?>
                        &middot; <?= (int) $objective['consecutive_failure_count'] ?> consecutive reasoning failure(s)
                        <?php if (($objective['last_failure_reason'] ?? null) !== null): ?>
                            : <?= htmlspecialchars((string) $objective['last_failure_reason']) ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
                <label>Description
                    <input type="text" name="description" value="<?= htmlspecialchars($objective['description']) ?>">
                </label>
                <label>Status
                    <select name="status">
                        <?php foreach (['active', 'completed', 'blocked'] as $status): ?>
                            <option value="<?= $status ?>" <?= $objective['status'] === $status ? 'selected' : '' ?>><?= $status ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Priority
                    <input type="number" step="1" name="priority" value="<?= (int) $objective['priority'] ?>">
                </label>
                <button type="submit">Save</button>
            </form>
        <?php endforeach; ?>
        <?php if ($controls['objectives'] === []): ?>
            <p class="note">No objectives yet.</p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
