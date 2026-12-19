<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Small, pure text edits applied to existing PHP source files.
 *
 * These replace the hard-coded character offsets the generator used previously,
 * which assumed an exact trailing file shape and broke silently when it differed.
 */
class PhpSourceUtil
{
    /**
     * Insert a line immediately before the final closing brace of a class file.
     *
     * The line is separated from the member above it by one blank line and the brace follows it
     * directly, as Pint's laravel preset lays out a class.
     *
     *
     * @return string|null Null when the source has no closing brace.
     */
    public static function insertBeforeClosingBrace(string $source, string $line): ?string
    {
        $closingBracePosition = strrpos($source, '}');

        if ($closingBracePosition === false) {
            return null;
        }

        $body = rtrim(substr($source, 0, $closingBracePosition));
        $tail = substr($source, $closingBracePosition);

        return "{$body}\n\n{$line}\n{$tail}";
    }

    /**
     * Insert a statement at the end of the last route group whose middleware includes a guard.
     *
     * The group is found by PHP's own tokenizer, not by position: a public group or a
     * closure written after the authenticated group must never receive the routes, and
     * the guard's name in a comment or a nested group's braces must not mislead it.
     *
     * @param  string  $guardMiddleware  e.g. auth:api
     * @return string|null Null when no such group exists.
     */
    public static function insertIntoRouteGroupGuardedBy(string $source, string $statement, string $guardMiddleware): ?string
    {
        $closingBraceOffset = null;
        $tokens = token_get_all($source);
        $offsets = [];
        $offset = 0;

        foreach ($tokens as $index => $token) {
            $offsets[$index] = $offset;
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || substr($token[1], 1, -1) !== $guardMiddleware) {
                continue;
            }

            $openingBraceIndex = self::groupClosureOpeningBrace($tokens, $index);

            if ($openingBraceIndex !== null) {
                $matchingBraceIndex = self::matchingClosingBrace($tokens, $openingBraceIndex);
                $closingBraceOffset = $matchingBraceIndex === null ? $closingBraceOffset : $offsets[$matchingBraceIndex];
            }
        }

        if ($closingBraceOffset === null) {
            return null;
        }

        // Insert at the start of the closing brace's line, so the group keeps its indentation.
        $lineStart = strrpos(substr($source, 0, $closingBraceOffset), "\n");
        $insertAt = $lineStart === false ? $closingBraceOffset : $lineStart + 1;

        return substr_replace($source, $statement, $insertAt, 0);
    }

    /**
     * Find the opening brace of the `->group(function ...) {` that follows a token in the same statement.
     *
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private static function groupClosureOpeningBrace(array $tokens, int $from): ?int
    {
        $sawGroupCall = false;
        $sawFunction = false;

        for ($index = $from + 1, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token === ';') {
                return null;
            }

            if (is_array($token) && $token[0] === T_STRING && $token[1] === 'group') {
                $sawGroupCall = true;
            } elseif ($sawGroupCall && is_array($token) && $token[0] === T_FUNCTION) {
                $sawFunction = true;
            } elseif ($sawFunction && $token === '{') {
                return $index;
            }
        }

        return null;
    }

    /**
     * Find the brace that closes the one at an index.
     *
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private static function matchingClosingBrace(array $tokens, int $openingBraceIndex): ?int
    {
        $depth = 0;

        for ($index = $openingBraceIndex, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($token === '}' && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Insert a top-level use statement at its alphabetical position among the existing imports.
     *
     * The comparison is the one Pint's ordered_imports (alpha) uses: case-insensitive, with the
     * namespace separator read as a space, so the result passes `pint --test` as written.
     *
     * @param  string  $useStatement  A complete line, e.g. "use App\\Http\\Controllers\\FooController;\n".
     * @return string The source unchanged when it has no import to order against.
     */
    public static function insertUseStatementInOrder(string $source, string $useStatement): string
    {
        if (preg_match_all('/^use ([^;\n]+);[ \t]*\R/m', $source, $imports, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
            return $source;
        }

        if (preg_match('/^use ([^;\n]+);/', $useStatement, $newImport) !== 1) {
            return $source;
        }

        $sortKey = static fn (string $name): string => str_replace('\\', ' ', $name);

        foreach ($imports as $import) {
            if (strcasecmp($sortKey($import[1][0]), $sortKey($newImport[1])) > 0) {
                return substr_replace($source, $useStatement, $import[0][1], 0);
            }
        }

        [$lastLine, $lastOffset] = end($imports)[0];

        return substr_replace($source, $useStatement, $lastOffset + strlen($lastLine), 0);
    }

    /**
     * Sort the top-level import block alphabetically, as Pint's ordered_imports (alpha) does.
     *
     * A stub's imports are written in one order, but a model name substituted into them can sort
     * anywhere among the others, so the rendered file is sorted rather than the stub.
     *
     * @return string The source unchanged when it has no contiguous import block.
     */
    public static function sortUseStatements(string $source): string
    {
        if (preg_match('/^(?:use [^;\n]+;[ \t]*\R)+/m', $source, $block, PREG_OFFSET_CAPTURE) !== 1) {
            return $source;
        }

        [$importBlock, $offset] = $block[0];
        preg_match_all('/^use [^;\n]+;[ \t]*\R/m', $importBlock, $lines);
        $imports = $lines[0];
        $sortKey = static fn (string $line): string => str_replace('\\', ' ', rtrim(substr(trim($line), 4), ';'));
        usort($imports, static fn (string $first, string $second): int => strcasecmp($sortKey($first), $sortKey($second)));

        return substr_replace($source, implode('', $imports), $offset, strlen($importBlock));
    }

    /**
     * Insert lines after the last case of an enum.
     *
     * @param  string  $lines  Complete lines, each ending in a newline.
     * @return string|null Null when the enum has no case to anchor to.
     */
    public static function insertAfterLastEnumCase(string $source, string $lines): ?string
    {
        // A backed case only (`case NAME = '...';`), so a one-line `case self::X: return ...;`
        // in a method's switch is never taken for one.
        return self::insertAfterLastLineMatching($source, "/^[ \\t]*case [A-Za-z_][A-Za-z0-9_]*[ \\t]*=[ \\t]*'[^'\\n]*';[ \\t]*\\R/m", $lines);
    }

    /**
     * Insert text immediately after the last line matching a pattern.
     *
     * @param  string  $pattern  A multiline pattern that matches a whole line, newline included.
     * @return string|null Null when no line matches.
     */
    private static function insertAfterLastLineMatching(string $source, string $pattern, string $text): ?string
    {
        if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        [$line, $offset] = end($matches[0]);

        return substr_replace($source, $text, $offset + strlen($line), 0);
    }
}
