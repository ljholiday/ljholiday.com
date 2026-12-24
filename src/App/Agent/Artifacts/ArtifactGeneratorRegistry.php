<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

/**
 * The closed set of artifact formats this business can actually manufacture -- the same
 * "fixed, enumerable list, not an open one" discipline AgentActionExecutor::ACTION_TYPES
 * already holds the action grammar to. A format is readable by the reasoning agent, acceptable
 * to create_product, and real, if and only if it is registered here; there is no fourth place
 * that could silently disagree.
 *
 * Every entry here is a real, fully implemented, fully tested generator -- nothing speculative.
 * Extend this list only by adding a new generator class and one new entry here; nothing else in
 * AgentActionExecutor, ProductDevelopmentReasoningHandler or OrderController needs to change to support it.
 */
final class ArtifactGeneratorRegistry
{
    /** @var array<string, ArtifactGeneratorSpec> */
    private readonly array $specs;

    public function __construct()
    {
        $this->specs = [
            'markdown.text' => new ArtifactGeneratorSpec(
                key: 'markdown.text',
                format: 'text',
                extension: 'txt',
                contentType: 'text/plain; charset=utf-8',
                description: 'Plain text or markdown written directly by the reasoning model -- '
                    . 'guides, instructions, email courses, reference material. No tables, '
                    . 'formulas or formatting beyond markdown syntax.',
                limitations: [
                    'min_chars' => MarkdownTextGenerator::MIN_CHARS,
                    'max_chars' => MarkdownTextGenerator::MAX_CHARS,
                ],
                generator: new MarkdownTextGenerator(),
            ),
            'spreadsheet.xlsx' => new ArtifactGeneratorSpec(
                key: 'spreadsheet.xlsx',
                format: 'spreadsheet',
                extension: 'xlsx',
                contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                description: 'A real Excel (.xlsx) workbook with one or more worksheets, typed '
                    . 'columns (text, number, currency or percent, each formatted accordingly), '
                    . 'and cell formulas limited to a fixed, safe set of spreadsheet functions '
                    . '(SUM, AVERAGE, MIN, MAX, COUNT, ROUND, ABS) over cells already present in '
                    . 'the same worksheet -- no external references, macros or arbitrary code.',
                limitations: [
                    'max_sheets' => SpreadsheetXlsxGenerator::MAX_SHEETS,
                    'max_columns_per_sheet' => SpreadsheetXlsxGenerator::MAX_COLUMNS,
                    'max_rows_per_sheet' => SpreadsheetXlsxGenerator::MAX_ROWS,
                    'max_total_cells' => SpreadsheetXlsxGenerator::MAX_TOTAL_CELLS,
                    'sheet_name_max_chars' => SpreadsheetXlsxGenerator::MAX_SHEET_NAME_CHARS,
                    'allowed_formula_functions' => FormulaValidator::ALLOWED_FUNCTIONS,
                    'allowed_column_types' => SpreadsheetXlsxGenerator::ALLOWED_COLUMN_TYPES,
                    'formulas_may_only_reference_numeric_columns' => true,
                ],
                generator: new SpreadsheetXlsxGenerator(),
            ),
        ];
    }

    public function find(string $key): ?ArtifactGeneratorSpec
    {
        return $this->specs[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->specs[$key]);
    }

    /** @return list<ArtifactGeneratorSpec> */
    public function all(): array
    {
        return array_values($this->specs);
    }

    /**
     * The create_product section of the reasoning contract, generated from this exact list --
     * never a second, hand-written copy of it. Adding, changing or removing a registered format
     * changes this text and nothing else needs to be kept in step with it by hand.
     */
    public function promptInstructions(): string
    {
        return implode("\n", array_map(
            static fn (ArtifactGeneratorSpec $spec): string => "- {$spec->key}: {$spec->generator->promptInstructions()}",
            $this->all(),
        ));
    }
}
