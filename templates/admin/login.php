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
        <h1>Admin login</h1>
        <?php if ($error !== null): ?>
            <p role="alert"><?= htmlspecialchars((string) $error) ?></p>
        <?php endif; ?>
        <?php if (!$lockedOut): ?>
            <form method="post" action="/admin/login">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
                <label>
                    Password
                    <input type="password" name="password" autocomplete="current-password" required autofocus>
                </label>
                <button type="submit">Log in</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
