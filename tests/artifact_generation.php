<?php

declare(strict_types=1);

/**
 * Exercises the artifact generator registry against the real ljholiday database: the registry
 * itself, markdown.text's backward-compatible create_product payload shape, real spreadsheet.xlsx
 * generation (success and several structural/functional validation failures), the
 * claims-match-before-manufacturing and validated-before-publication gates on both
 * create_product and publish_product, and the full path from a published spreadsheet product
 * through OrderController::download() to a genuine, independently re-loadable .xlsx file. Every
 * row this test creates is tagged and removed again; publication_enabled is captured and
 * restored exactly.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\Artifacts\ArtifactFormatClaimDetector;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\Artifacts\FormulaValidator;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Controller\OrderController;
use LjHoliday\Framework\Http\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$descriptionTag = 'test-artifact-';
$slugs = ['test-artifact-markdown', 'test-artifact-spreadsheet', 'test-artifact-unvalidated'];
$storageDir = dirname(__DIR__) . '/storage/products';

$cleanup = static function () use ($pdo, $descriptionTag, $slugs, $storageDir): void {
    foreach ($slugs as $slug) {
        $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
        $productId->execute([$slug]);
        $id = $productId->fetchColumn();
        if ($id !== false) {
            $pdo->prepare('DELETE FROM orders WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM opportunities WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        }
        foreach ([$storageDir . '/' . $slug . '.txt', $storageDir . '/' . $slug . '.xlsx'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
    $pdo->prepare('DELETE FROM opportunities WHERE description LIKE ?')->execute([$descriptionTag . '%']);
};

$cleanup();

$settings = $app->container()->get(OperationalSettings::class);
$originalPublicationEnabled = $settings->isPublicationEnabled();
$settings->set('publication_enabled', 'true');

try {
    $executor = $app->container()->get(AgentActionExecutor::class);
    $opportunities = $app->container()->get(OpportunityRepository::class);
    $products = $app->container()->get(ProductRepository::class);
    $registry = $app->container()->get(ArtifactGeneratorRegistry::class);

    // --- The registry itself ---
    $check($registry->has('markdown.text'), 'markdown.text is registered');
    $check($registry->has('spreadsheet.xlsx'), 'spreadsheet.xlsx is registered');
    $check(!$registry->has('video.course'), 'an unregistered format is not reported as available');
    $check($registry->find('spreadsheet.xlsx')?->contentType === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'the spreadsheet generator declares the real XLSX content type');

    // --- FormulaValidator's fixed grammar ---
    $check(FormulaValidator::validate('=SUM(B2:B3)') === ['B2', 'B3'], 'a SUM range formula validates and reports both endpoints');
    $check(FormulaValidator::validate('=B2-C2') === ['B2', 'C2'], 'an arithmetic formula reports every cell it references');
    try {
        FormulaValidator::validate('=WEBSERVICE("http://evil")');
        $check(false, 'a formula calling a disallowed function is rejected');
    } catch (DomainException) {
        $check(true, 'a formula calling a disallowed function is rejected');
    }

    // --- ArtifactFormatClaimDetector ---
    $check(ArtifactFormatClaimDetector::detect('Please deliver this as a spreadsheet.') === 'spreadsheet.xlsx', 'the claim detector recognizes "spreadsheet"');
    $check(ArtifactFormatClaimDetector::detect('Just a short written guide.') === null, 'the claim detector finds no claim in plain prose');

    // --- Backward-compatible create_product: the old {content: string} shape, no format/spec ---
    $neutralOpportunityId = $opportunities->propose(null, $descriptionTag . 'a short written guide, no specific format claimed');
    $opportunities->evaluate($neutralOpportunityId, 80, 'test rationale', 'approved');
    $executor->execute('create_product', [
        'opportunity_id' => $neutralOpportunityId,
        'slug' => 'test-artifact-markdown',
        'name' => 'Test Markdown Guide',
        'product_type' => 'digital',
        'content' => str_repeat('A real written guide. ', 20),
    ]);
    $markdownProduct = $products->find('test-artifact-markdown');
    $check($markdownProduct !== null, 'the backward-compatible payload shape still creates a product');
    $check(($markdownProduct['metadata']['artifact_format'] ?? null) === 'markdown.text', 'a payload with no format defaults to markdown.text');
    $check(($markdownProduct['metadata']['artifact_validated'] ?? null) === true, 'the default markdown path is marked validated');
    $check(($markdownProduct['metadata']['download_path'] ?? null) === 'test-artifact-markdown.txt', 'the legacy .txt extension is preserved for markdown.text');
    $check(is_file($storageDir . '/test-artifact-markdown.txt'), 'the markdown deliverable is actually written to storage');

    // --- A claim naming a different format than the one requested is refused before anything is manufactured ---
    $mismatchOpportunityId = $opportunities->propose(null, $descriptionTag . 'deliver this as a real spreadsheet workbook');
    $opportunities->evaluate($mismatchOpportunityId, 80, 'test rationale', 'approved');
    try {
        $executor->execute('create_product', [
            'opportunity_id' => $mismatchOpportunityId,
            'slug' => 'test-artifact-mismatch',
            'name' => 'Test Mismatch',
            'product_type' => 'digital',
            'content' => str_repeat('plain text, not a spreadsheet. ', 20),
        ]);
        $check(false, 'a product whose opportunity claims spreadsheet but is created as markdown.text is refused');
    } catch (DomainException) {
        $check(true, 'a product whose opportunity claims spreadsheet but is created as markdown.text is refused');
    }
    $check($products->find('test-artifact-mismatch') === null, 'no product row exists for the refused mismatched creation');

    // --- An unregistered format is refused outright ---
    try {
        $executor->execute('create_product', [
            'opportunity_id' => $neutralOpportunityId,
            'slug' => 'test-artifact-unknown-format',
            'name' => 'Test Unknown Format',
            'product_type' => 'digital',
            'format' => 'video.course',
            'spec' => [],
        ]);
        $check(false, 'an unregistered artifact format is refused');
    } catch (DomainException) {
        $check(true, 'an unregistered artifact format is refused');
    }
    $check($products->find('test-artifact-unknown-format') === null, 'no product row exists for the refused unknown format');

    // --- Real XLSX generation: a cash-flow workbook with working formulas ---
    $validSpec = [
        'sheets' => [[
            'name' => 'Cash Flow',
            'columns' => [
                ['header' => 'Month', 'type' => 'text'],
                ['header' => 'Income', 'type' => 'currency'],
                ['header' => 'Expenses', 'type' => 'currency'],
                ['header' => 'Net', 'type' => 'currency'],
            ],
            'rows' => [
                ['January', 1000, 400, '=B2-C2'],
                ['February', 1200, 500, '=B3-C3'],
                ['Total', '=SUM(B2:B3)', '=SUM(C2:C3)', '=SUM(D2:D3)'],
            ],
        ]],
    ];
    $spreadsheetOpportunityId = $opportunities->propose(null, $descriptionTag . 'deliver a cash flow spreadsheet with working formulas');
    $opportunities->evaluate($spreadsheetOpportunityId, 90, 'test rationale', 'approved');
    $executor->execute('create_product', [
        'opportunity_id' => $spreadsheetOpportunityId,
        'slug' => 'test-artifact-spreadsheet',
        'name' => 'Test Cash Flow Spreadsheet',
        'product_type' => 'digital',
        'format' => 'spreadsheet.xlsx',
        'spec' => $validSpec,
    ]);
    $spreadsheetProduct = $products->find('test-artifact-spreadsheet');
    $check($spreadsheetProduct !== null, 'a valid spreadsheet spec creates a product');
    $check(($spreadsheetProduct['metadata']['artifact_format'] ?? null) === 'spreadsheet.xlsx', 'the product records the real artifact format');
    $check(($spreadsheetProduct['metadata']['download_path'] ?? null) === 'test-artifact-spreadsheet.xlsx', 'the spreadsheet is stored with the real .xlsx extension, not .txt');
    $xlsxPath = $storageDir . '/test-artifact-spreadsheet.xlsx';
    $check(is_file($xlsxPath), 'the generated spreadsheet file actually exists on disk');

    $reloaded = IOFactory::load($xlsxPath);
    $sheet = $reloaded->getSheet(0);
    $check($sheet->getTitle() === 'Cash Flow', 'the saved workbook has the spec\'s own sheet name');
    $check($sheet->getCell('D2')->getCalculatedValue() === 600, 'the per-row Net formula actually calculates (1000 - 400 = 600)');
    $totalNet = $sheet->getCell('D4')->getCalculatedValue();
    $check($totalNet == 1300, 'the Total Net formula sums the per-row Net formulas correctly (600 + 700 = 1300)'); // phpcs:ignore -- PhpSpreadsheet may return int or float for the same numeric value

    // --- publish_product, through the same AgentActionExecutor, succeeds for a validated artifact ---
    $executor->execute('publish_product', ['slug' => 'test-artifact-spreadsheet']);
    $spreadsheetProduct = $products->find('test-artifact-spreadsheet');
    $check($spreadsheetProduct['status'] === 'published', 'publish_product actually publishes a validated spreadsheet product');

    // --- End to end: a paid order downloads the real, correctly content-typed spreadsheet ---
    $orders = $app->container()->get(OrderRepository::class);
    $order = $orders->create((int) $spreadsheetProduct['id']);
    $orders->markPaid('test-sess', 'test-pi', 'buyer@example.test', 1234, 'usd', $order['id']);
    $orderController = $app->container()->get(OrderController::class);
    $download = $orderController->download(new Request('GET', "/orders/{$order['access_key']}/download"), $order['access_key']);
    $check($download->status() === 200, 'a paid order can download the generated spreadsheet');
    $check($download->headers()['Content-Type'] === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'the download is served with the real XLSX content type, not application/octet-stream');
    $check($download->body() === file_get_contents($xlsxPath), 'the bytes served to the buyer are exactly the generated file');

    $downloadedTempPath = tempnam(sys_get_temp_dir(), 'ljholiday-xlsx-download-test-');
    file_put_contents($downloadedTempPath, $download->body());
    try {
        $downloadedWorkbook = IOFactory::load($downloadedTempPath);
        $check($downloadedWorkbook->getSheet(0)->getTitle() === 'Cash Flow', 'the exact bytes served to the buyer are themselves a genuine, independently reloadable .xlsx workbook');
    } finally {
        unlink($downloadedTempPath);
    }

    // --- Structural validation: a row with the wrong number of cells is refused before generation ---
    try {
        $executor->execute('create_product', [
            'opportunity_id' => $spreadsheetOpportunityId,
            'slug' => 'test-artifact-bad-structure',
            'name' => 'Test Bad Structure',
            'product_type' => 'digital',
            'format' => 'spreadsheet.xlsx',
            'spec' => [
                'sheets' => [[
                    'name' => 'Bad',
                    'columns' => [['header' => 'Name', 'type' => 'text'], ['header' => 'Amount', 'type' => 'number']],
                    'rows' => [['Widget', 10, 'extra cell']],
                ]],
            ],
        ]);
        $check(false, 'a row with the wrong number of cells is refused');
    } catch (DomainException) {
        $check(true, 'a row with the wrong number of cells is refused');
    }
    $check($products->find('test-artifact-bad-structure') === null, 'no product row exists for the structurally invalid spec');

    // --- Functional validation: a formula referencing a text-typed column is refused before generation ---
    try {
        $executor->execute('create_product', [
            'opportunity_id' => $spreadsheetOpportunityId,
            'slug' => 'test-artifact-bad-formula',
            'name' => 'Test Bad Formula',
            'product_type' => 'digital',
            'format' => 'spreadsheet.xlsx',
            'spec' => [
                'sheets' => [[
                    'name' => 'Bad',
                    'columns' => [['header' => 'Name', 'type' => 'text'], ['header' => 'Amount', 'type' => 'number']],
                    'rows' => [
                        ['Widget', 10],
                        ['Total', '=SUM(A1:A2)'],
                    ],
                ]],
            ],
        ]);
        $check(false, 'a formula referencing a text-typed column is refused');
    } catch (DomainException) {
        $check(true, 'a formula referencing a text-typed column is refused');
    }
    $check($products->find('test-artifact-bad-formula') === null, 'no product row exists for the functionally invalid formula');

    // --- publish_product refuses a digital product that was never successfully validated ---
    $unvalidatedOpportunityId = $opportunities->propose(null, $descriptionTag . 'a product created directly, bypassing the generator entirely');
    $opportunities->evaluate($unvalidatedOpportunityId, 80, 'test rationale', 'approved');
    $products->create('test-artifact-unvalidated', 'Test Unvalidated', 'digital', ['download_path' => 'test-artifact-unvalidated.txt']);
    file_put_contents($storageDir . '/test-artifact-unvalidated.txt', 'placeholder');
    $opportunities->linkProduct($unvalidatedOpportunityId, (int) $products->find('test-artifact-unvalidated')['id']);
    try {
        $executor->execute('publish_product', ['slug' => 'test-artifact-unvalidated']);
        $check(false, 'publish_product refuses a digital product with no artifact_validated metadata');
    } catch (DomainException) {
        $check(true, 'publish_product refuses a digital product with no artifact_validated metadata');
    }
    $check($products->find('test-artifact-unvalidated')['status'] === 'draft', 'the unvalidated product was never actually published');

    // --- publish_product independently re-checks the claims match, even for an already-validated
    // artifact, against the opportunity's *current* description, not just whatever it was at
    // create_product time ---
    $pdo->prepare('UPDATE opportunities SET description = ? WHERE id = ?')
        ->execute([$descriptionTag . 'now this needs to be delivered as a spreadsheet workbook', $neutralOpportunityId]);
    try {
        $executor->execute('publish_product', ['slug' => 'test-artifact-markdown']);
        $check(false, 'publish_product refuses when the opportunity\'s current description now claims a different format than the product actually is');
    } catch (DomainException) {
        $check(true, 'publish_product refuses when the opportunity\'s current description now claims a different format than the product actually is');
    }
    $check($products->find('test-artifact-markdown')['status'] === 'draft', 'the product with the now-mismatched claim was never actually published');
} finally {
    $settings->set('publication_enabled', $originalPublicationEnabled ? 'true' : 'false');
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Artifact generation tests passed.\n");
