<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * LIKE helpers for user-supplied search terms.
 *
 * Case-insensitive matching is the query builder's: `whereLike()` compiles to
 * ILIKE on PostgreSQL, where a plain LIKE is case-sensitive. What the framework
 * does not do is escape the term's own wildcards, which is what this is for.
 */
class DatabaseUtil
{
    /**
     * Escape the wildcard characters in a user-supplied search term so they are
     * matched literally.
     *
     * Without this, a search for `_` matches every single character and a search
     * for `%` matches everything — so the "no results" case a user expects
     * becomes "every row in the table". The term is still passed as a bound
     * parameter by the caller, so this is about correctness of the match, not
     * about SQL injection.
     *
     * Backslash is the default LIKE escape character on both PostgreSQL and
     * MySQL, so no explicit ESCAPE clause is needed. Backslash itself is escaped
     * first, otherwise it would escape the escapes added afterwards.
     *
     * @param  string  $term  - the raw search term from the request
     * @return string - the term with LIKE wildcards neutralised
     */
    public static function escapeLikeWildcards(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Build a "contains" pattern from a user-supplied search term, with its
     * wildcards escaped.
     *
     * @param  string  $term  - the raw search term from the request
     * @return string - a `%term%` pattern safe to bind to a LIKE/ILIKE comparison
     */
    public static function containsPattern(string $term): string
    {
        return '%'.self::escapeLikeWildcards($term).'%';
    }
}
