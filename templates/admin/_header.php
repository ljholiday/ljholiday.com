<?php
/**
 * Shared on every admin page: the three things the owner needs to see regardless of which
 * section they're on -- is the business operating, when did it last/will it next reason, and a
 * way to suspend/resume it from wherever they already are -- plus the tab navigation between
 * sections. Included via a plain require (this app has no layout/partial engine), so it runs in
 * the including template's own variable scope: $active, $csrfToken, $operating,
 * $lastReasonedAt, $nextReasonedAt are all already set by AdminDashboardController::renderPage().
 */
?>
<header class="admin-topbar">
    <span class="admin-topbar__brand">LJHoliday admin</span>
    <span class="admin-topbar__status">
        <span class="badge <?= $operating ? 'is-good' : 'is-bad' ?>"><?= $operating ? 'Operating' : 'Suspended' ?></span>
        <span class="admin-topbar__cycles">
            <span>Last cycle: <?= htmlspecialchars((string) ($lastReasonedAt ?? 'never')) ?></span>
            <span>Next: <?= htmlspecialchars((string) ($nextReasonedAt ?? 'not scheduled')) ?></span>
        </span>
    </span>
    <form method="post" action="/admin/controls/<?= $operating ? 'suspend' : 'resume' ?>">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
        <input type="hidden" name="redirect_to" value="/admin/<?= htmlspecialchars($active) ?>">
        <button type="submit"><?= $operating ? 'Suspend' : 'Resume' ?></button>
    </form>
    <form method="post" action="/admin/logout">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
        <button type="submit">Log out</button>
    </form>
</header>
<nav class="admin-tabs">
    <?php foreach (['financials' => 'Financials', 'activity' => 'Activity', 'commerce' => 'Commerce', 'acquisition' => 'Acquisition', 'infrastructure' => 'Infrastructure', 'controls' => 'Controls'] as $page => $label): ?>
        <a href="/admin/<?= $page ?>" class="<?= $active === $page ? 'is-active' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</nav>
