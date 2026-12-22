<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
    <main>
        <h1><?= htmlspecialchars((string) $productName) ?></h1>
        <?php if ($status === 'paid'): ?>
            <p>Payment received. <a href="/orders/<?= htmlspecialchars((string) $accessKey) ?>/download">Download your product</a>.</p>
        <?php elseif ($status === 'refunded' || $status === 'disputed'): ?>
            <p>This order was <?= htmlspecialchars((string) $status) ?> and is no longer available for download.</p>
        <?php else: ?>
            <p>Payment is still processing. This page will update automatically once it's confirmed.</p>
        <?php endif; ?>
    </main>
</body>
</html>
