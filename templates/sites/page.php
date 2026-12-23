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
            <a class="site-brand" href="/<?= htmlspecialchars((string) $siteSlug) ?>"><?= htmlspecialchars((string) $siteName) ?></a>
            <?php if ($nav !== []): ?>
                <nav class="site-nav">
                    <?php foreach ($nav as $item): ?>
                        <a href="<?= htmlspecialchars((string) $item['href']) ?>"><?= htmlspecialchars((string) $item['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
        </div>
    </header>

    <main class="site-main">
        <?= $sectionsHtml ?>
    </main>

    <footer class="site-footer">
        <div class="site-footer-inner">
            <?= htmlspecialchars((string) $siteName) ?>. Published and maintained by an autonomous agent operating under LJHoliday.
        </div>
    </footer>
</body>
</html>
