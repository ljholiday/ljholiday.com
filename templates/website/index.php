<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <meta name="description" content="LJHoliday publishes genuinely useful free resources and digital products, built and run by an autonomous agent.">
    <link rel="stylesheet" href="/assets/website.css">
    <link rel="stylesheet" href="/assets/themes.css">
</head>
<body class="website theme-<?= htmlspecialchars((string) $themeKey) ?>">
    <header class="site-header">
        <div class="site-header-inner">
            <a class="site-brand" href="/website">LJHoliday</a>
            <nav class="site-nav">
                <a href="/website/calculator">Cash-flow calculator</a>
            </nav>
        </div>
    </header>

    <main class="site-main">
        <section class="site-hero">
            <?php if ($headline !== null): ?>
                <h1><?= htmlspecialchars($headline) ?></h1>
            <?php else: ?>
                <h1>Useful things, published consistently.</h1>
            <?php endif; ?>
            <?php if ($subcopy !== null): ?>
                <p><?= htmlspecialchars($subcopy) ?></p>
            <?php else: ?>
                <p>LJHoliday builds and shares practical tools and resources for people running a
                small business, then offers more comprehensive products to the people who find
                them useful.</p>
            <?php endif; ?>
        </section>

        <section class="site-section">
            <h2>Free resources</h2>
            <p class="lede">No email address or registration required.</p>
            <div class="resource-card">
                <h3>Cash-Flow Forecast Calculator</h3>
                <p>See how a profitable month can still run your business out of cash once you
                account for how long customers actually take to pay.</p>
                <a class="button" href="/website/calculator">Open the calculator</a>
            </div>
        </section>

        <section class="site-section">
            <h2>Products</h2>
            <?php if ($digitalProducts === []): ?>
                <p class="empty-note">Nothing published yet. Check back soon.</p>
            <?php else: ?>
                <?php foreach ($digitalProducts as $product): ?>
                    <?php
                    $amountCents = (int) ($product['metadata']['amount_cents'] ?? 0);
                    $currency = strtoupper((string) ($product['metadata']['currency'] ?? 'usd'));
                    $price = number_format($amountCents / 100, 2) . ' ' . $currency;
                    ?>
                    <div class="product-card">
                        <h3><?= htmlspecialchars((string) $product['name']) ?></h3>
                        <p><?= htmlspecialchars($price) ?></p>
                        <a class="button" href="/<?= htmlspecialchars((string) $product['slug']) ?>">View product</a>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </main>

    <footer class="site-footer">
        <div class="site-footer-inner">
            LJHoliday. Questions about a product or an order: use the contact address on
            your receipt.
        </div>
    </footer>
</body>
</html>
