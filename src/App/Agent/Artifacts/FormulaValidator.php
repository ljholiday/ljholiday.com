<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

use DomainException;

/**
 * Validates a spreadsheet formula string against a fixed, narrow grammar -- cell references,
 * ranges, arithmetic and a short allow-list of pure spreadsheet functions -- without ever
 * evaluating it. Nothing that can reference anything outside the workbook (external links,
 * WEBSERVICE, macros, another file) is part of this grammar at all, so no such reference can
 * ever validate; this is an allow-list, not a denylist, and there is no code path that
 * interprets a formula as anything other than data written into a cell for the spreadsheet
 * application itself to evaluate when a buyer opens the file -- this validator and the
 * generator that calls it never execute the formula themselves (SpreadsheetXlsxGenerator's own
 * round-trip check does that, deliberately, through the real spreadsheet library's own
 * calculation engine, after writing, as a final confirmation -- see its class docblock).
 */
final class FormulaValidator
{
    public const ALLOWED_FUNCTIONS = ['SUM', 'AVERAGE', 'MIN', 'MAX', 'COUNT', 'ROUND', 'ABS'];

    /** Formulas this deep would not plausibly occur in a real cash-flow/tracker spreadsheet; a bound exists so validation itself cannot be made to recurse unboundedly. */
    private const MAX_DEPTH = 20;

    private const MAX_LENGTH = 500;

    /**
     * @return list<string> every cell reference the formula actually uses, including both
     *     endpoints of a range (never every cell inside it -- enumerating e.g. A1:A100000 would
     *     defeat the point of a bound), so the caller can confirm each one actually falls
     *     within the sheet it belongs to
     * @throws DomainException if the formula does not match the grammar, calls a function
     *     outside the allow-list, or exceeds the length/nesting bounds
     */
    public static function validate(string $formula): array
    {
        if (!str_starts_with($formula, '=')) {
            throw new DomainException('A formula must start with "=".');
        }
        if (strlen($formula) > self::MAX_LENGTH) {
            throw new DomainException(sprintf('A formula cannot exceed %d characters.', self::MAX_LENGTH));
        }

        $tokens = self::tokenize(substr($formula, 1));
        if ($tokens === []) {
            throw new DomainException('A formula cannot be empty.');
        }

        $refs = [];
        $pos = 0;
        self::parseExpr($tokens, $pos, $refs, 0);
        if ($pos !== count($tokens)) {
            throw new DomainException("Formula has unexpected content after '{$tokens[$pos][1]}'.");
        }

        return array_values(array_unique($refs));
    }

    /** @return list<array{0: string, 1: string}> */
    private static function tokenize(string $input): array
    {
        $tokens = [];
        $pos = 0;
        $len = strlen($input);
        while ($pos < $len) {
            $ch = $input[$pos];
            if ($ch === ' ' || $ch === "\t") {
                $pos++;
                continue;
            }
            if (ctype_digit($ch)) {
                $start = $pos;
                while ($pos < $len && (ctype_digit($input[$pos]) || $input[$pos] === '.')) {
                    $pos++;
                }
                $tokens[] = ['NUMBER', substr($input, $start, $pos - $start)];
                continue;
            }
            if (ctype_alpha($ch)) {
                $start = $pos;
                while ($pos < $len && ctype_alpha($input[$pos])) {
                    $pos++;
                }
                while ($pos < $len && ctype_digit($input[$pos])) {
                    $pos++;
                }
                $tokens[] = ['WORD', strtoupper(substr($input, $start, $pos - $start))];
                continue;
            }
            if (in_array($ch, ['+', '-', '*', '/', '(', ')', ',', ':'], true)) {
                $tokens[] = [$ch, $ch];
                $pos++;
                continue;
            }

            throw new DomainException("Formula contains an unsupported character: '{$ch}'.");
        }

        return $tokens;
    }

    /** @param list<array{0: string, 1: string}> $tokens @param list<string> $refs */
    private static function parseExpr(array $tokens, int &$pos, array &$refs, int $depth): void
    {
        self::guardDepth($depth);
        self::parseTerm($tokens, $pos, $refs, $depth + 1);
        while ($pos < count($tokens) && in_array($tokens[$pos][0], ['+', '-'], true)) {
            $pos++;
            self::parseTerm($tokens, $pos, $refs, $depth + 1);
        }
    }

    private static function parseTerm(array $tokens, int &$pos, array &$refs, int $depth): void
    {
        self::guardDepth($depth);
        self::parseUnary($tokens, $pos, $refs, $depth + 1);
        while ($pos < count($tokens) && in_array($tokens[$pos][0], ['*', '/'], true)) {
            $pos++;
            self::parseUnary($tokens, $pos, $refs, $depth + 1);
        }
    }

    private static function parseUnary(array $tokens, int &$pos, array &$refs, int $depth): void
    {
        self::guardDepth($depth);
        if ($pos < count($tokens) && $tokens[$pos][0] === '-') {
            $pos++;
            self::parseUnary($tokens, $pos, $refs, $depth + 1);

            return;
        }

        self::parsePrimary($tokens, $pos, $refs, $depth);
    }

    private static function parsePrimary(array $tokens, int &$pos, array &$refs, int $depth): void
    {
        self::guardDepth($depth);
        if ($pos >= count($tokens)) {
            throw new DomainException('Formula ended unexpectedly.');
        }
        [$type, $value] = $tokens[$pos];

        if ($type === 'NUMBER') {
            $pos++;

            return;
        }

        if ($type === '(') {
            $pos++;
            self::parseExpr($tokens, $pos, $refs, $depth + 1);
            self::expect($tokens, $pos, ')');

            return;
        }

        if ($type === 'WORD') {
            $followedByParen = $pos + 1 < count($tokens) && $tokens[$pos + 1][0] === '(';
            $looksLikeCell = (bool) preg_match('/^[A-Z]{1,3}[0-9]{1,7}$/D', $value);

            if ($looksLikeCell && !$followedByParen) {
                $pos++;
                $refs[] = $value;
                if ($pos < count($tokens) && $tokens[$pos][0] === ':') {
                    $pos++;
                    if ($pos >= count($tokens) || $tokens[$pos][0] !== 'WORD' || !preg_match('/^[A-Z]{1,3}[0-9]{1,7}$/D', $tokens[$pos][1])) {
                        throw new DomainException('A range must end with a cell reference.');
                    }
                    $refs[] = $tokens[$pos][1];
                    $pos++;
                }

                return;
            }

            if (!$followedByParen) {
                throw new DomainException("'{$value}' is not a valid cell reference.");
            }
            if (!in_array($value, self::ALLOWED_FUNCTIONS, true)) {
                throw new DomainException(
                    "Formula uses a function that is not allowed: {$value}. Allowed: " . implode(', ', self::ALLOWED_FUNCTIONS) . '.',
                );
            }
            $pos++;
            self::expect($tokens, $pos, '(');
            self::parseExpr($tokens, $pos, $refs, $depth + 1);
            while ($pos < count($tokens) && $tokens[$pos][0] === ',') {
                $pos++;
                self::parseExpr($tokens, $pos, $refs, $depth + 1);
            }
            self::expect($tokens, $pos, ')');

            return;
        }

        throw new DomainException("Unexpected token in formula: '{$value}'.");
    }

    private static function expect(array $tokens, int &$pos, string $type): void
    {
        if ($pos >= count($tokens) || $tokens[$pos][0] !== $type) {
            throw new DomainException("Formula is missing an expected '{$type}'.");
        }
        $pos++;
    }

    private static function guardDepth(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new DomainException('Formula is nested too deeply.');
        }
    }
}
