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
        <h2>Acquisition</h2>

        <h3>Activation controls</h3>
        <form class="admin-form" method="post" action="/admin/acquisition/listening">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <input type="hidden" name="enabled" value="<?= $acquisition['social_listening_enabled'] ? 'false' : 'true' ?>">
            <span class="badge <?= $acquisition['social_listening_enabled'] ? 'is-good' : 'is-neutral' ?>">Social listening: <?= $acquisition['social_listening_enabled'] ? 'enabled' : 'disabled' ?></span>
            <button type="submit"><?= $acquisition['social_listening_enabled'] ? 'Disable' : 'Enable' ?></button>
        </form>
        <form class="admin-form" method="post" action="/admin/acquisition/publication">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <input type="hidden" name="enabled" value="<?= $acquisition['social_publication_enabled'] ? 'false' : 'true' ?>">
            <span class="badge <?= $acquisition['social_publication_enabled'] ? 'is-good' : 'is-neutral' ?>">Social publication: <?= $acquisition['social_publication_enabled'] ? 'enabled' : 'disabled' ?></span>
            <button type="submit"><?= $acquisition['social_publication_enabled'] ? 'Disable' : 'Enable' ?></button>
        </form>

        <?php foreach ($acquisition['businesses'] as $row): ?>
            <h3><?= htmlspecialchars($row['business']['name']) ?></h3>

            <h4>Connected accounts</h4>
            <table>
                <thead><tr><th>#</th><th>Platform</th><th>Handle</th><th>Status</th><th>Last verified</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($row['accounts'] as $account): ?>
                        <tr>
                            <td><?= (int) $account['id'] ?></td>
                            <td><?= htmlspecialchars($account['platform_key']) ?></td>
                            <td><?= htmlspecialchars($account['display_handle']) ?></td>
                            <td><span class="badge <?= AdminStatusBadge::cssClass($account['status']) ?>"><?= htmlspecialchars($account['status']) ?></span></td>
                            <td><?= htmlspecialchars(AdminLocalTime::format($account['last_verified_at'] ?? null, $ownerTimezone)) ?></td>
                            <td>
                                <?php if ($account['status'] === 'disabled'): ?>
                                    <form method="post" action="/admin/acquisition/accounts/<?= (int) $account['id'] ?>/resume">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                                        <button type="submit">Resume</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="/admin/acquisition/accounts/<?= (int) $account['id'] ?>/disable">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                                        <button type="submit">Disable</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($row['accounts'] === []): ?>
                        <tr><td colspan="6">No connected accounts.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h4>Campaigns</h4>
            <table>
                <thead><tr><th>#</th><th>Name</th><th>Status</th><th>Allocation</th><th>Conversions</th><th>Revenue</th><th>CAC</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($row['campaigns'] as $campaign): ?>
                        <tr>
                            <td><?= (int) $campaign['id'] ?></td>
                            <td><?= htmlspecialchars($campaign['name']) ?></td>
                            <td><span class="badge <?= AdminStatusBadge::cssClass($campaign['status']) ?>"><?= htmlspecialchars($campaign['status']) ?></span></td>
                            <td>$<?= number_format((int) $campaign['resource_allocation_cents'] / 100, 2) ?></td>
                            <td><?= (int) $campaign['attribution']['conversions'] ?></td>
                            <td>$<?= number_format((int) $campaign['attribution']['revenue_cents'] / 100, 2) ?></td>
                            <td><?= $campaign['cac_cents'] !== null ? '$' . number_format($campaign['cac_cents'] / 100, 2) : '—' ?></td>
                            <td>
                                <?php if ($campaign['status'] === 'active'): ?>
                                    <form method="post" action="/admin/acquisition/campaigns/<?= (int) $campaign['id'] ?>/pause">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                                        <button type="submit">Pause</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($campaign['status'], ['draft', 'active', 'paused'], true)): ?>
                                    <form method="post" action="/admin/acquisition/campaigns/<?= (int) $campaign['id'] ?>/terminate">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                                        <button type="submit">Terminate</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($row['campaigns'] === []): ?>
                        <tr><td colspan="8">No campaigns.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h4>Open discoveries</h4>
            <table>
                <thead><tr><th>#</th><th>Platform</th><th>Commercial relevance</th><th>Purchase intent</th><th>Published</th></tr></thead>
                <tbody>
                    <?php foreach ($row['discoveries_new'] as $discovery): ?>
                        <tr>
                            <td><?= (int) $discovery['id'] ?></td>
                            <td><?= htmlspecialchars($discovery['platform_key']) ?></td>
                            <td><?= htmlspecialchars((string) ($discovery['commercial_relevance'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars((string) ($discovery['purchase_intent'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars(AdminLocalTime::format($discovery['published_at'] ?? null, $ownerTimezone)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($row['discoveries_new'] === []): ?>
                        <tr><td colspan="5">No open discoveries.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h4>Open conversations</h4>
            <table>
                <thead><tr><th>#</th><th>Platform</th><th>Counterpart</th><th>Status</th><th>Last interaction</th></tr></thead>
                <tbody>
                    <?php foreach ($row['conversations_open'] as $conversation): ?>
                        <tr>
                            <td><?= (int) $conversation['id'] ?></td>
                            <td><?= htmlspecialchars($conversation['platform_key']) ?></td>
                            <td><?= htmlspecialchars($conversation['counterpart_handle']) ?></td>
                            <td><span class="badge <?= AdminStatusBadge::cssClass($conversation['status']) ?>"><?= htmlspecialchars($conversation['status']) ?></span></td>
                            <td><?= htmlspecialchars(AdminLocalTime::format($conversation['last_interaction_at'], $ownerTimezone)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($row['conversations_open'] === []): ?>
                        <tr><td colspan="5">No open conversations.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h4>Recent referral links</h4>
            <table>
                <thead><tr><th>#</th><th>Target</th><th>URL</th><th>Created</th></tr></thead>
                <tbody>
                    <?php foreach ($row['referrals'] as $referral): ?>
                        <tr>
                            <td><?= (int) $referral['id'] ?></td>
                            <td><?= htmlspecialchars($referral['target_path']) ?></td>
                            <td><?= htmlspecialchars((string) ($referral['url'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars(AdminLocalTime::format($referral['created_at'], $ownerTimezone)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($row['referrals'] === []): ?>
                        <tr><td colspan="4">No referral links yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        <?php endforeach; ?>

        <h3>Queued publications (all businesses)</h3>
        <table>
            <thead><tr><th>#</th><th>Account</th><th>Type</th><th>Status</th><th>Created</th></tr></thead>
            <tbody>
                <?php foreach ($acquisition['publications_queued'] as $publication): ?>
                    <tr>
                        <td><?= (int) $publication['id'] ?></td>
                        <td><?= (int) $publication['social_account_id'] ?></td>
                        <td><?= htmlspecialchars($publication['content_type']) ?></td>
                        <td><span class="badge <?= AdminStatusBadge::cssClass($publication['status']) ?>"><?= htmlspecialchars($publication['status']) ?></span></td>
                        <td><?= htmlspecialchars(AdminLocalTime::format($publication['created_at'], $ownerTimezone)) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($acquisition['publications_queued'] === []): ?>
                    <tr><td colspan="5">Nothing queued.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
