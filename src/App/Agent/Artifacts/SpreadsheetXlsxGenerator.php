<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

use DomainException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * A real .xlsx workbook: one or more typed, formatted worksheets, with cell formulas limited to
 * FormulaValidator's fixed grammar. The model supplies a structured spec (sheets, columns,
 * rows); this class is the only code that ever turns it into real bytes, and it never
 * interprets any part of that spec as code -- every cell value is classified (literal text,
 * literal number/bool, or a validated formula) and written through PhpSpreadsheet's explicit,
 * typed cell API (setCellValueExplicit), never its value-sniffing setCellValue(), so a literal
 * string that happens to start with '=', '+', '-' or '@' is stored as the inert text it is and
 * can never be auto-promoted to a formula regardless of its content -- the standard defense
 * against spreadsheet "formula injection".
 *
 * After writing, the real saved file is read back with the same library (never trusted from the
 * in-memory object alone) and its sheets, headers, row counts and every formula's calculated
 * value are confirmed to match the spec -- generate() never returns bytes it has not itself
 * re-verified.
 */
final class SpreadsheetXlsxGenerator implements ArtifactGeneratorInterface
{
    public const MAX_SHEETS = 10;

    public const MAX_COLUMNS = 50;

    public const MAX_ROWS = 2000;

    public const MAX_TOTAL_CELLS = 20000;

    public const MAX_SHEET_NAME_CHARS = 31; // Excel's own real limit, not a bound of our own choosing

    public const ALLOWED_COLUMN_TYPES = ['text', 'number', 'currency', 'percent'];

    private const FORBIDDEN_SHEET_NAME_CHARS = [':', '\\', '/', '?', '*', '[', ']'];

    private const NUMERIC_COLUMN_TYPES = ['number', 'currency', 'percent'];

    public function validateSpec(array $spec): void
    {
        $sheets = $spec['sheets'] ?? null;
        if (!is_array($sheets) || $sheets === [] || !array_is_list($sheets)) {
            throw new DomainException('A spreadsheet.xlsx artifact needs a non-empty spec.sheets list.');
        }
        if (count($sheets) > self::MAX_SHEETS) {
            throw new DomainException(sprintf('A spreadsheet cannot have more than %d sheets.', self::MAX_SHEETS));
        }

        $seenNames = [];
        $totalCells = 0;
        foreach ($sheets as $sheetSpec) {
            if (!is_array($sheetSpec)) {
                throw new DomainException('Each sheet must be an object.');
            }

            $name = $this->validatedSheetName($sheetSpec['name'] ?? null, $seenNames);
            $seenNames[] = strtolower($name);

            $columns = $this->validatedColumns($sheetSpec['columns'] ?? null);
            $rows = $this->validatedRows($sheetSpec['rows'] ?? null, $columns);

            $totalCells += (count($rows) + 1) * count($columns); // +1 for the header row
        }

        if ($totalCells > self::MAX_TOTAL_CELLS) {
            throw new DomainException(sprintf(
                'A spreadsheet cannot exceed %d total cells across all sheets (header rows included); this spec needs %d.',
                self::MAX_TOTAL_CELLS,
                $totalCells,
            ));
        }
    }

    private function validatedSheetName(mixed $name, array $seenNames): string
    {
        if (!is_string($name) || trim($name) === '') {
            throw new DomainException('Each sheet needs a non-empty name.');
        }
        if (strlen($name) > self::MAX_SHEET_NAME_CHARS) {
            throw new DomainException(sprintf('A sheet name cannot exceed %d characters: "%s".', self::MAX_SHEET_NAME_CHARS, $name));
        }
        foreach (self::FORBIDDEN_SHEET_NAME_CHARS as $char) {
            if (str_contains($name, $char)) {
                throw new DomainException("A sheet name cannot contain '{$char}': \"{$name}\".");
            }
        }
        if (in_array(strtolower($name), $seenNames, true)) {
            throw new DomainException("Duplicate sheet name (case-insensitive): \"{$name}\".");
        }

        return $name;
    }

    /** @return list<array{header: string, type: string}> */
    private function validatedColumns(mixed $columns): array
    {
        if (!is_array($columns) || $columns === [] || !array_is_list($columns)) {
            throw new DomainException('Each sheet needs a non-empty columns list.');
        }
        if (count($columns) > self::MAX_COLUMNS) {
            throw new DomainException(sprintf('A sheet cannot have more than %d columns.', self::MAX_COLUMNS));
        }

        $validated = [];
        foreach ($columns as $column) {
            if (!is_array($column) || !is_string($column['header'] ?? null) || trim((string) $column['header']) === '') {
                throw new DomainException('Each column needs a non-empty header.');
            }
            $type = $column['type'] ?? 'text';
            if (!is_string($type) || !in_array($type, self::ALLOWED_COLUMN_TYPES, true)) {
                throw new DomainException(sprintf(
                    'Column "%s" has an unsupported type; allowed: %s.',
                    $column['header'],
                    implode(', ', self::ALLOWED_COLUMN_TYPES),
                ));
            }
            $validated[] = ['header' => $column['header'], 'type' => $type];
        }

        return $validated;
    }

    /**
     * @param list<array{header: string, type: string}> $columns
     * @return list<list<mixed>>
     */
    private function validatedRows(mixed $rows, array $columns): array
    {
        if (!is_array($rows) || $rows === [] || !array_is_list($rows)) {
            throw new DomainException('Each sheet needs a non-empty rows list.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new DomainException(sprintf('A sheet cannot have more than %d rows.', self::MAX_ROWS));
        }

        $columnCount = count($columns);
        foreach ($rows as $rowIndex => $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== $columnCount) {
                throw new DomainException(sprintf('Row %d must have exactly %d cells, one per column.', $rowIndex + 1, $columnCount));
            }
            foreach ($row as $cellIndex => $value) {
                $this->validatedCell($value, $cellIndex, $rowIndex, $columns, count($rows));
            }
        }

        return $rows;
    }

    /** @param list<array{header: string, type: string}> $columns */
    private function validatedCell(mixed $value, int $cellIndex, int $rowIndex, array $columns, int $rowCount): void
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            $refs = FormulaValidator::validate($value);
            foreach ($refs as $ref) {
                [$columnLetters, $rowNumber] = Coordinate::coordinateFromString($ref);
                $refColumnIndex = Coordinate::columnIndexFromString($columnLetters); // 1-based
                if ($refColumnIndex > count($columns)) {
                    throw new DomainException("Formula in row " . ($rowIndex + 2) . ", column " . ($cellIndex + 1) . " references column {$columnLetters}, which this sheet does not have.");
                }
                if ($rowNumber < 1 || $rowNumber > $rowCount + 1) {
                    throw new DomainException("Formula in row " . ($rowIndex + 2) . ", column " . ($cellIndex + 1) . " references row {$rowNumber}, which is outside this sheet's own rows.");
                }
                $referencedType = $columns[$refColumnIndex - 1]['type'];
                if (!in_array($referencedType, self::NUMERIC_COLUMN_TYPES, true)) {
                    throw new DomainException("Formula in row " . ($rowIndex + 2) . ", column " . ($cellIndex + 1) . " references {$ref}, a text column; formulas may only reference number/currency/percent columns.");
                }
            }

            return;
        }

        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
            throw new DomainException(sprintf('Cell value in row %d, column %d must be a string, number or boolean.', $rowIndex + 2, $cellIndex + 1));
        }
    }

    public function generate(array $spec): GeneratedArtifact
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0); // the default blank sheet; every sheet below is one this spec actually asked for

        foreach ($spec['sheets'] as $sheetIndex => $sheetSpec) {
            $worksheet = $spreadsheet->createSheet($sheetIndex);
            $worksheet->setTitle($sheetSpec['name']);
            $this->writeSheet($worksheet, $sheetSpec['columns'], $sheetSpec['rows']);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'ljholiday-xlsx-');
        if ($tempPath === false) {
            throw new RuntimeException('Could not create a temporary file to generate the spreadsheet.');
        }

        try {
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tempPath);
            $bytes = file_get_contents($tempPath);
            if ($bytes === false) {
                throw new RuntimeException('Could not read back the generated spreadsheet file.');
            }

            $this->confirmRoundTrip($tempPath, $spec['sheets']);

            return new GeneratedArtifact($bytes);
        } finally {
            @unlink($tempPath);
        }
    }

    /** @param list<array{header: string, type: string}> $columns @param list<list<mixed>> $rows */
    private function writeSheet(Worksheet $worksheet, array $columns, array $rows): void
    {
        foreach ($columns as $columnIndex => $column) {
            $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1) . '1';
            $worksheet->setCellValueExplicit($coordinate, $column['header'], DataType::TYPE_STRING);
        }
        $headerRange = 'A1:' . Coordinate::stringFromColumnIndex(count($columns)) . '1';
        $worksheet->getStyle($headerRange)->getFont()->setBold(true);

        foreach ($rows as $rowIndex => $row) {
            $rowNumber = $rowIndex + 2; // row 1 is the header
            foreach ($row as $cellIndex => $value) {
                $coordinate = Coordinate::stringFromColumnIndex($cellIndex + 1) . $rowNumber;
                $this->writeCell($worksheet, $coordinate, $value);
            }
        }

        foreach ($columns as $columnIndex => $column) {
            $format = match ($column['type']) {
                'currency' => NumberFormat::FORMAT_CURRENCY_USD,
                'percent' => NumberFormat::FORMAT_PERCENTAGE_00,
                'number' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
                default => null,
            };
            if ($format === null) {
                continue;
            }
            $columnLetter = Coordinate::stringFromColumnIndex($columnIndex + 1);
            $dataRange = $columnLetter . '2:' . $columnLetter . (count($rows) + 1);
            $worksheet->getStyle($dataRange)->getNumberFormat()->setFormatCode($format);
        }
    }

    private function writeCell(Worksheet $worksheet, string $coordinate, mixed $value): void
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            // Already validated (validateSpec() always runs before generate()): a fixed-grammar
            // formula, explicitly typed as one -- never auto-detected from a leading character.
            $worksheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_FORMULA);

            return;
        }
        if (is_bool($value)) {
            $worksheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_BOOL);

            return;
        }
        if (is_int($value) || is_float($value)) {
            $worksheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);

            return;
        }

        // A literal string -- including one that happens to start with '=', '+', '-' or '@' --
        // explicitly typed as text, which PhpSpreadsheet never reinterprets as a formula
        // regardless of its content. This is the formula-injection defense: it does not depend
        // on inspecting or escaping the string's content, only on never calling the
        // value-sniffing setCellValue() for untrusted text at all.
        $worksheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
    }

    public function promptInstructions(): string
    {
        return sprintf(
            'spec = {"sheets": [{"name": string, "columns": [{"header": string, "type": '
            . '"text"|"number"|"currency"|"percent"}, ...], "rows": [[cell, cell, ...], ...]}, '
            . '...]}. Up to %d sheets, each up to %d columns and %d rows (%d cells total across '
            . 'every sheet, header rows included). Each row needs exactly one cell per column, '
            . 'in column order. A cell is a literal string/number/boolean, or a formula string '
            . 'starting with "=" using only +, -, *, /, parentheses, a cell reference like B2 or '
            . 'a range like B2:B3, and these functions: %s -- no other function, and a formula '
            . 'may only reference a number/currency/percent column, never a text column. '
            . 'Example, a small priced itemization with a working formula: '
            . '{"sheets":[{"name":"Example","columns":[{"header":"Item","type":"text"},'
            . '{"header":"Quantity","type":"number"},{"header":"Unit Price","type":"currency"},'
            . '{"header":"Total","type":"currency"}],"rows":[["Widget",3,9.99,"=B2*C2"],'
            . '["Gadget",2,14.50,"=B3*C3"]]}]}.',
            self::MAX_SHEETS,
            self::MAX_COLUMNS,
            self::MAX_ROWS,
            self::MAX_TOTAL_CELLS,
            implode(', ', FormulaValidator::ALLOWED_FUNCTIONS),
        );
    }

    /** @param list<array{name: string, columns: list<array{header: string, type: string}>, rows: list<list<mixed>>}> $sheets */
    private function confirmRoundTrip(string $path, array $sheets): void
    {
        $reloaded = IOFactory::load($path);
        if ($reloaded->getSheetCount() !== count($sheets)) {
            throw new RuntimeException('The generated spreadsheet does not have the expected number of sheets.');
        }

        foreach ($sheets as $sheetIndex => $sheetSpec) {
            $worksheet = $reloaded->getSheet($sheetIndex);
            if ($worksheet->getTitle() !== $sheetSpec['name']) {
                throw new RuntimeException("Sheet {$sheetIndex} was saved with the wrong title.");
            }

            foreach ($sheetSpec['columns'] as $columnIndex => $column) {
                $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1) . '1';
                if ($worksheet->getCell($coordinate)->getValue() !== $column['header']) {
                    throw new RuntimeException("Sheet \"{$sheetSpec['name']}\" header at {$coordinate} does not match the spec after saving.");
                }
            }

            foreach ($sheetSpec['rows'] as $rowIndex => $row) {
                $rowNumber = $rowIndex + 2;
                foreach ($row as $cellIndex => $value) {
                    $coordinate = Coordinate::stringFromColumnIndex($cellIndex + 1) . $rowNumber;
                    $cell = $worksheet->getCell($coordinate);

                    if (is_string($value) && str_starts_with($value, '=')) {
                        if (!$cell->isFormula()) {
                            throw new RuntimeException("Cell {$coordinate} was expected to be a formula after saving.");
                        }
                        $calculated = $cell->getCalculatedValue();
                        if (is_string($calculated) && str_starts_with($calculated, '#')) {
                            throw new RuntimeException("Formula at {$coordinate} evaluates to an error ({$calculated}) once actually calculated.");
                        }
                        if (!is_int($calculated) && !is_float($calculated)) {
                            throw new RuntimeException("Formula at {$coordinate} did not calculate to a number.");
                        }

                        continue;
                    }

                    if ($cell->isFormula()) {
                        throw new RuntimeException("Cell {$coordinate} was stored as a formula but the spec gave it a literal value -- formula injection would have occurred here.");
                    }
                    if ($cell->getValue() != $value) { // phpcs:ignore -- PhpSpreadsheet may return int/float/string interchangeably for the same numeric value
                        throw new RuntimeException("Cell {$coordinate} does not match the spec's literal value after saving.");
                    }
                }
            }
        }
    }
}
