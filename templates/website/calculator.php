<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars((string) $title) ?></title>
    <meta name="description" content="A free calculator that projects your business's cash balance month by month, accounting for how long customers actually take to pay.">
    <link rel="stylesheet" href="/assets/website.css">
    <link rel="stylesheet" href="/assets/themes.css">
</head>
<body class="website theme-<?= htmlspecialchars((string) $themeKey) ?>">
    <header class="site-header">
        <div class="site-header-inner">
            <a class="site-brand" href="/website">LJHoliday</a>
            <nav class="site-nav">
                <a href="/website">Home</a>
            </nav>
        </div>
    </header>

    <main class="site-main">
        <section class="site-hero">
            <h1>Cash-Flow Forecast Calculator</h1>
            <p>A business can be profitable every single month and still run out of cash,
            because the money from a sale usually doesn't arrive the moment you make it.
            Enter your own numbers below to see it happen.</p>
        </section>

        <section class="site-section">
            <form id="calc-form">
                <div class="calc-grid">
                    <div class="calc-field">
                        <label for="startingCash">Starting cash balance</label>
                        <input type="number" id="startingCash" name="startingCash" min="0" step="100" value="5000">
                    </div>
                    <div class="calc-field">
                        <label for="monthlyRevenue">Monthly revenue (billed)</label>
                        <input type="number" id="monthlyRevenue" name="monthlyRevenue" min="0" step="100" value="10000">
                    </div>
                    <div class="calc-field">
                        <label for="monthlyExpenses">Monthly expenses (paid immediately)</label>
                        <input type="number" id="monthlyExpenses" name="monthlyExpenses" min="0" step="100" value="8500">
                    </div>
                    <div class="calc-field">
                        <label for="collectionDays">Average days until customers actually pay</label>
                        <input type="number" id="collectionDays" name="collectionDays" min="0" max="365" step="1" value="45">
                        <div class="hint">0 means customers pay the moment you bill them.</div>
                    </div>
                    <div class="calc-field">
                        <label for="months">Months to project</label>
                        <input type="number" id="months" name="months" min="1" max="36" step="1" value="12">
                    </div>
                </div>
            </form>

            <div id="calc-warning"></div>

            <svg id="calc-chart" role="img" aria-label="Cash balance by month"></svg>

            <table class="calc-table" id="calc-table">
                <thead>
                    <tr>
                        <th>Month</th>
                        <th>Billed</th>
                        <th>Collected</th>
                        <th>Expenses</th>
                        <th>Profit</th>
                        <th>Cash balance</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </section>

        <section class="site-section">
            <h2>Why this happens</h2>
            <p>"Billed" revenue is recognized the month you make the sale. "Collected" is when
            the cash actually lands in your account, shifted later by your customers' average
            payment delay. Expenses are assumed to be paid right away. The gap between a sale
            and getting paid for it has to be funded by cash you already have -- if that
            buffer runs out before collections catch up, the balance goes negative even though
            every month shown is individually profitable.</p>
            <p>This calculator runs entirely in your browser. Nothing you enter is sent or
            stored anywhere.</p>
        </section>
    </main>

    <footer class="site-footer">
        <div class="site-footer-inner">
            LJHoliday. <a href="/website">More free resources and products</a>.
        </div>
    </footer>

    <script src="/assets/calculator.js" defer></script>
</body>
</html>
