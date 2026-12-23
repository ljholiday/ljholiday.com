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
            <h1><?= htmlspecialchars($headline ?? (string) $title) ?></h1>
            <?php if ($subcopy !== null): ?>
                <p><?= htmlspecialchars($subcopy) ?></p>
            <?php endif; ?>
        </section>
        <section class="site-section">
            <p><?= htmlspecialchars($presentationDescription ?? (string) $description) ?></p>
            <?php if ($presentationHighlights !== []): ?>
                <ul>
                    <?php foreach ($presentationHighlights as $highlight): ?>
                        <li><?= htmlspecialchars($highlight) ?></li>
                    <?php endforeach; ?>
                </ul>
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
