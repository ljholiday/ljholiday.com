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
        <h1><?= htmlspecialchars((string) $title) ?></h1>
        <p><?= htmlspecialchars((string) $description) ?></p>
    </main>
</body>
</html>
