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

        <h3>Functions</h3>
        <table>
            <thead><tr><th>Function</th><th>Weight</th><th>Today spend</th><th>Today calls</th><th>Today tokens</th><th>Today duration</th><th>All-time spend</th><th>All-time calls</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($acquisition['functions'] as $function): ?>
                    <tr>
                        <td><?= htmlspecialchars($function['label']) ?></td>
                        <td><?= number_format($function['weight_percent'], 1) ?>%</td>
                        <td>$<?= number_format($function['today_cost_cents'] / 100, 4) ?></td>
                        <td><?= (int) $function['today_calls'] ?></td>
                        <td><?= (int) $function['today_tokens'] ?></td>
                        <td><?= number_format($function['today_duration_ms'] / 1000, 1) ?>s</td>
                        <td>$<?= number_format($function['all_time_cost_cents'] / 100, 4) ?></td>
                        <td><?= (int) $function['all_time_calls'] ?></td>
                        <td>
                            <?php if ($function['consecutive_failure_count'] >= 3): ?>
                                <span class="badge is-bad" title="<?= htmlspecialchars((string) $function['last_failure_reason']) ?>">blocked</span>
                            <?php elseif ($function['consecutive_failure_count'] > 0): ?>
                                <span class="badge is-neutral"><?= (int) $function['consecutive_failure_count'] ?> recent failure(s)</span>
                            <?php else: ?>
                                <span class="badge is-good">healthy</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h3>Model tiers</h3>
        <table>
            <thead><tr><th>Tier</th><th>Today spend</th><th>Today calls</th><th>Today tokens</th><th>Today duration</th><th>All-time spend</th><th>All-time calls</th><th>All-time failures</th></tr></thead>
            <tbody>
                <?php foreach ($acquisition['model_tiers']['tiers'] as $tier): ?>
                    <tr>
                        <td><?= htmlspecialchars($tier['tier']) ?></td>
                        <td>$<?= number_format($tier['today_cost_cents'] / 100, 4) ?></td>
                        <td><?= (int) $tier['today_calls'] ?></td>
                        <td><?= (int) $tier['today_tokens'] ?></td>
                        <td><?= number_format($tier['today_duration_ms'] / 1000, 1) ?>s</td>
                        <td>$<?= number_format($tier['all_time_cost_cents'] / 100, 4) ?></td>
                        <td><?= (int) $tier['all_time_calls'] ?></td>
                        <td><?= (int) $tier['all_time_failed_calls'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="note">
            Discovery triage: <?= (int) $acquisition['model_tiers']['discovery_triage']['pending'] ?> pending,
            <?= (int) $acquisition['model_tiers']['discovery_triage']['promising'] ?> promising,
            <?= (int) $acquisition['model_tiers']['discovery_triage']['discarded'] ?> discarded.
            Escalated to frontier: <?= (int) $acquisition['model_tiers']['discovery_triage']['promising_escalated_to_frontier'] ?> (<?= $acquisition['model_tiers']['discovery_triage']['escalation_rate'] !== null ? number_format($acquisition['model_tiers']['discovery_triage']['escalation_rate'] * 100, 1) . '%' : 'n/a' ?>).
        </p>

        <h3>Commercial funnel</h3>
        <dl class="stat-grid">
            <div><dt>Discoveries found</dt><dd><?= (int) $acquisition['commercial_funnel']['discoveries_found'] ?></dd></div>
            <div><dt>Discoveries qualified</dt><dd><?= (int) $acquisition['commercial_funnel']['discoveries_qualified'] ?></dd></div>
            <div><dt>Open conversations</dt><dd><?= (int) $acquisition['commercial_funnel']['open_conversations'] ?></dd></div>
            <div><dt>Acquisition attempts completed</dt><dd><?= (int) $acquisition['commercial_funnel']['acquisition_attempts_completed'] ?></dd></div>
            <div><dt>Product visitors (7d / all-time)</dt><dd><?= (int) $acquisition['commercial_funnel']['product_visitors_last_7_days'] ?> / <?= (int) $acquisition['commercial_funnel']['product_visitors_all_time'] ?></dd></div>
            <div><dt>Checkout sessions initiated</dt><dd><?= (int) $acquisition['commercial_funnel']['checkout_sessions_initiated'] ?></dd></div>
            <div><dt>Sales completed</dt><dd><?= (int) $acquisition['commercial_funnel']['sales_completed'] ?></dd></div>
            <div><dt>Net profit</dt><dd>$<?= number_format($acquisition['commercial_funnel']['net_profit_cents'] / 100, 2) ?></dd></div>
        </dl>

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
