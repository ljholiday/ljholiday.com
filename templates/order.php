<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <link rel="stylesheet" href="/assets/website.css">
    <link rel="stylesheet" href="/assets/themes.css">
</head>
<body class="website theme-<?= htmlspecialchars((string) $themeKey) ?>">
    <header class="site-header">
        <div class="site-header-inner">
            <a class="site-brand" href="/website">LJHoliday</a>
        </div>
    </header>

    <main class="site-main">
        <section class="site-hero">
            <h1><?= htmlspecialchars($headline ?? (string) $productName) ?></h1>
            <?php if ($subcopy !== null): ?>
                <p><?= htmlspecialchars($subcopy) ?></p>
            <?php endif; ?>
        </section>

        <section class="site-section">
            <?php if ($status === 'paid'): ?>
                <p>Payment received. <a class="button" href="/orders/<?= htmlspecialchars((string) $accessKey) ?>/download">Download your product</a>.</p>
            <?php elseif ($status === 'refunded' || $status === 'disputed'): ?>
                <p>This order was <?= htmlspecialchars((string) $status) ?> and is no longer available for download.</p>
            <?php else: ?>
                <p>Payment is still processing. This page will update automatically once it's confirmed.</p>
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
