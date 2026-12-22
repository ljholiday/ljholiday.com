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
        <h1>LJHoliday admin</h1>
        <p>Authentication is live. Dashboard sections (financials, activity, commerce,
            infrastructure, controls) are being built next.</p>
        <form method="post" action="/admin/logout">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars((string) $csrfToken) ?>">
            <button type="submit">Log out</button>
        </form>
    </main>
</body>
</html>
