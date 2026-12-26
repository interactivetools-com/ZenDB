<?php
declare(strict_types=1);

namespace Itools\ZenDB;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function preg_match, str_contains, strlen, strtr, substr;
use const PREG_OFFSET_CAPTURE;

/**
 * INTERNAL: Method names and return values may change between releases.
 *
 * Static wrapper for {@see TableInfo}, which reads the MySQL-level facts about a table:
 * whether it exists, its columns, its CREATE TABLE statement, its primary key, its indexes,
 * and its FOREIGN KEY constraints. Every method that queries the server runs on the default
 * connection; for any other connection call the same methods on its own instance:
 *
 *     Table::exists('users');                                        // default connection
 *     DB::clone(['tablePrefix' => 'cms_'])->table->exists('pages');  // clone with its own prefix
 */
class Table
{
    //region Tables

    /**
     * Wrapper for {@see TableInfo::exists()}
     */
    public static function exists(string $baseTable): bool
    {
        return DB::connection()->table->exists($baseTable);
    }

    /**
     * Wrapper for {@see TableInfo::existsFull()}
     */
    public static function existsFull(string $fullTable): bool
    {
        return DB::connection()->table->existsFull($fullTable);
    }

    /**
     * Wrapper for {@see TableInfo::names()}
     */
    public static function names(): array
    {
        return DB::connection()->table->names();
    }

    /**
     * Wrapper for {@see TableInfo::namesFull()}
     */
    public static function namesFull(): array
    {
        return DB::connection()->table->namesFull();
    }

    //endregion
    //region Columns

    /**
     * Wrapper for {@see TableInfo::hasColumn()}
     */
    public static function hasColumn(string $baseTable, string $columnName): bool
    {
        return DB::connection()->table->hasColumn($baseTable, $columnName);
    }

    /**
     * Wrapper for {@see TableInfo::columns()}
     */
    public static function columns(string $baseTable): array
    {
        return DB::connection()->table->columns($baseTable);
    }

    /**
     * Wrapper for {@see TableInfo::columnNames()}
     */
    public static function columnNames(string $baseTable): array
    {
        return DB::connection()->table->columnNames($baseTable);
    }

    /**
     * Wrapper for {@see TableInfo::columnDefinitions()}
     */
    public static function columnDefinitions(string $baseTable): array
    {
        return DB::connection()->table->columnDefinitions($baseTable);
    }

    /**
     * Get a column's default value from its columnDefinitions() SQL, as plain text with no quotes around it.
     *
     *     Table::defaultFromDefinition("varchar(255) NOT NULL DEFAULT 'draft'"); // "draft"
     *
     * Input, and what it returns:
     *
     *     varchar(255) DEFAULT 'draft'           →  draft
     *     varchar(50) DEFAULT 'O''Brien'         →  O'Brien
     *     varchar(50) DEFAULT ''                 →  (an empty string)
     *     int DEFAULT 0                          →  0                  // a string, not an int
     *     timestamp DEFAULT CURRENT_TIMESTAMP    →  CURRENT_TIMESTAMP
     *     varchar(20) DEFAULT (concat('a','b'))  →  (concat('a','b'))  // an expression is returned as its SQL, quotes included
     *     datetime DEFAULT NULL                  →  null               // PHP null, not text
     *     mediumtext NOT NULL                    →  null               // no DEFAULT; MySQL treats it the same as DEFAULT NULL on nullable columns
     *
     * A generated column returns null. It can't have a DEFAULT clause, so any DEFAULT text in its
     * definition is inside the expression. A comma at the end is fine, so a line copied from
     * SHOW CREATE TABLE works.
     *
     * Text and an expression can return the same thing: DEFAULT 'CURRENT_TIMESTAMP' and
     * DEFAULT CURRENT_TIMESTAMP both return CURRENT_TIMESTAMP. To tell them apart, check
     * the definition for the quotes.
     *
     * This is the one cross-server way to read a default: information_schema's COLUMN_DEFAULT reports
     * in incompatible forms (MariaDB returns DDL text, MySQL raw values), while SHOW CREATE TABLE is
     * identical in meaning everywhere.
     *
     * DEFAULT only counts as the keyword outside quotes: comment text, enum values, and defaults can
     * all contain it as plain text.
     *
     * Defined here rather than on TableInfo because it only parses the string you pass it:
     * no connection involved.
     *
     * @param string $definitionSql One column's definition SQL, as returned by columnDefinitions()
     * @return string|null The default value without quotes around it, or null when the column has none
     */
    public static function defaultFromDefinition(string $definitionSql): ?string
    {
        // hide quoted text (enum values, comment text) so only structural keywords can match
        [$masked, $literals] = TableInfo::maskStringLiterals($definitionSql);

        if (str_contains($masked, 'GENERATED ALWAYS AS')) { // generated columns can't have a DEFAULT clause
            return null;
        }
        if (!preg_match('/\bDEFAULT /', $masked, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $valueOffset = (int)$match[0][1] + strlen('DEFAULT ');

        // the value is a parenthesized expression (parens in quoted text are masked, so a simple
        // paren count finds the closing one) or a single token: a masked string literal, 0,
        // NULL, current_timestamp()
        if (($masked[$valueOffset] ?? '') === '(') {
            $close = TableInfo::matchingParenPos($masked, $valueOffset);
            if ($close === null) {
                return null;
            }
            $value = substr($masked, $valueOffset, $close - $valueOffset + 1);
        } elseif (preg_match('/\G[^\s,]+/', $masked, $valueMatch, 0, $valueOffset)) { // the value up to the next whitespace or comma (column separator); quoted spaces and commas are masked
            $value = $valueMatch[0];
        } else {
            return null; // nothing after DEFAULT: not a shape any server prints
        }

        $default = strtr($value, $literals); // restore the original quoted text
        if ($default === 'NULL') {
            return null;
        }
        return $default[0] === "'" ? TableInfo::unquoteString($default) : $default;
    }

    //endregion
    //region Create Table

    /**
     * Wrapper for {@see TableInfo::showCreateTable()}
     */
    public static function showCreateTable(string $baseTable): string
    {
        return DB::connection()->table->showCreateTable($baseTable);
    }

    /**
     * Wrapper for {@see TableInfo::normalizeCreateTable()}. Like defaultFromDefinition(),
     * it only transforms the string you pass it: no connection involved.
     */
    public static function normalizeCreateTable(string $createTableSql): string
    {
        return TableInfo::normalizeCreateTable($createTableSql);
    }

    /**
     * Wrapper for {@see TableInfo::maskStringLiterals()}, for callers writing their own
     * transforms over CREATE TABLE text. Pure string transform: no connection involved.
     */
    public static function maskStringLiterals(string $sql): array
    {
        return TableInfo::maskStringLiterals($sql);
    }

    //endregion
    //region Indexes

    /**
     * Wrapper for {@see TableInfo::primaryKey()}
     */
    public static function primaryKey(string $baseTable): string
    {
        return DB::connection()->table->primaryKey($baseTable);
    }

    /**
     * Wrapper for {@see TableInfo::indexes()}
     */
    public static function indexes(string $baseTable, ?string $columnName = null): array
    {
        return DB::connection()->table->indexes($baseTable, $columnName);
    }

    /**
     * Wrapper for {@see TableInfo::parseIndexes()}. Like defaultFromDefinition(), it only
     * reads the string you pass it: no connection involved.
     */
    public static function parseIndexes(string $sql): array
    {
        return TableInfo::parseIndexes($sql);
    }

    //endregion
    //region Foreign Keys

    /**
     * Wrapper for {@see TableInfo::foreignKeys()}
     */
    public static function foreignKeys(string $baseTable, ?string $columnName = null): array
    {
        return DB::connection()->table->foreignKeys($baseTable, $columnName);
    }

    /**
     * Wrapper for {@see TableInfo::foreignKeysReferencing()}
     */
    public static function foreignKeysReferencing(string $baseTable): array
    {
        return DB::connection()->table->foreignKeysReferencing($baseTable);
    }

    //endregion
}
