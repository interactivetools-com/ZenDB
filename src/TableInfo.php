<?php
declare(strict_types=1);

namespace Itools\ZenDB;

use InvalidArgumentException;
use RuntimeException;
use mysqli_sql_exception;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function array_column, array_filter, array_map, array_values, count, explode, implode, in_array, preg_grep, preg_match, preg_match_all, preg_replace, preg_replace_callback, preg_split, str_contains, str_replace, str_starts_with, stripos, strlen, strpos, strtolower, strtr, substr, trim, usort;
use const MYSQLI_ASSOC, PREG_OFFSET_CAPTURE;

/**
 * INTERNAL: Method names and return values may change between releases.
 *
 * Reads the MySQL-level facts about a connection's tables: whether a table exists, its columns,
 * its CREATE TABLE statement, its primary key, its indexes, and its FOREIGN KEY constraints.
 * names() and namesFull() list the tables themselves.
 *
 * Every connection has one, bound to its table prefix. Set at connect, null when disconnected.
 * The Table class calls these same methods statically on the default connection; for any
 * other connection, call them on that connection's ->table:
 *
 *     Table::exists('users');                                        // default connection
 *     DB::clone(['tablePrefix' => 'cms_'])->table->exists('pages');  // clone with its own prefix
 *
 * exists() reports whether a table is there, names()/namesFull() list what's there, and
 * the per-table methods expect an existing table: columnDefinitions(), primaryKey(), and
 * indexes() throw MySQL's "table doesn't exist" error for unknown tables, while columns(),
 * hasColumn(), and the FOREIGN KEY methods query information_schema and return [] or false
 * for them.
 *
 * Queries run on raw mysqli, not the query pipeline: results are plain arrays, so behavior
 * never varies with connection settings like `useSmartStrings`, and the pipeline can call
 * these methods without recursing into itself.
 */
class TableInfo
{
    /**
     * Collations that are some server version's built-in default, stripped from normalized output
     * (columnDefinitions() and normalizeCreateTable()): servers disagree on whether the default is
     * printed at all and on which collation it is, so on replay each server applies its own.
     * Deliberate collations like utf8mb4_bin aren't in the list and survive. utf8mb3_* spellings
     * never appear here: rewriteUtf8mb3ToUtf8() runs before the strip.
     */
    private const DEFAULT_COLLATIONS = [
        'utf8_general_ci',       // legacy utf8 (3-byte) default on every server except MariaDB 11.8+
        'utf8_uca1400_ai_ci',    // legacy utf8 default on MariaDB 11.8+
        'utf8mb4_general_ci',    // utf8mb4 default: MySQL/Percona 5.7, MariaDB through 10.11
        'utf8mb4_0900_ai_ci',    // utf8mb4 default: MySQL/Percona 8.0+ (unknown to MariaDB before 11.4)
        'utf8mb4_uca1400_ai_ci', // utf8mb4 default: MariaDB 11.4+ (unknown to MySQL, and MariaDB before 10.10)
        'utf8mb4_unicode_ci',    // no server's default; the usual explicit pin, chosen because every server has it
        'latin1_swedish_ci',     // latin1 default on every server
        'ascii_general_ci',      // ascii default on every server
    ];

    //region Tables

    /**
     * Check whether a table exists and can be queried. An invalid name throws, same as
     * every other method that takes a table name; a missing table, broken view, or
     * missing privilege returns false. A connection failure also throws - there's no
     * answer to report, and every query behaves the same way there.
     *
     *     Table::exists('articles');       // true
     *     Table::exists('no_such_table');  // false
     *     Table::exists('bad`name');       // throws InvalidArgumentException
     *
     * The check probes the table with a zero-row SELECT instead of reading information_schema,
     * so views and this connection's temporary tables count as existing (information_schema
     * hides temporary tables on every supported server except MariaDB 11.4+; the SELECT probe
     * sees them everywhere). Name matching is MySQL's own: case-insensitive on Windows and
     * macOS servers, case-sensitive on most Linux servers (lower_case_table_names).
     * See docs/internal/db-behavior-matrix.md (2026-07).
     *
     * For a name that already includes the prefix use existsFull(). For a name ZenDB
     * couldn't have created (dots, spaces, another database), see existsFull() for the
     * information_schema query.
     *
     * @param string $baseTable Table name without prefix
     * @return bool True when a table, view, or temporary table by that name exists
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function exists(string $baseTable): bool
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        return $this->existsFull($this->db->tablePrefix . $baseTable);
    }

    /**
     * Check whether a table exists under its exact MySQL name - nothing is prepended.
     * Same check as exists(), for names that already include the prefix, e.g. the
     * refTable values foreignKeys() returns.
     *
     *     Table::existsFull('cms_articles');  // true
     *     Table::existsFull('articles');      // false (the real name is cms_articles)
     *
     * An invalid name throws, same as exists(). To check a name ZenDB couldn't have
     * created (a dotted name another tool made, or a table in another database), ask
     * information_schema - it just can't see temporary tables:
     *
     *     $found = DB::queryOne("
     *         SELECT COUNT(*) AS cnt FROM information_schema.TABLES
     *         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
     *     ", 'legacy.dotted_name')->cnt->int() > 0;
     *
     * @param string $fullTable Table name exactly as MySQL knows it
     * @return bool True when a table, view, or temporary table by that name exists
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function existsFull(string $fullTable): bool
    {
        isset(DB::$safeIdentifiers[$fullTable]) || DB::assertIdentifier($fullTable, 'table name'); // guarantees the name is safe between backticks
        try {
            $this->mysqli->query("SELECT 1 FROM `$fullTable` LIMIT 0")->free();
            return true;
        } catch (mysqli_sql_exception $e) {
            // Codes 2000-2999 are the client library's: the exchange with the server never
            // completed, so there's no answer to report. Everything else is the server
            // answering "you can't use that table", which is a "no".
            if (2000 <= $e->getCode() && $e->getCode() <= 2999) {
                throw $e;
            }
            return false;
        }
    }

    /**
     * Get every table's base name (prefix stripped): content tables first, then system
     * tables (leading underscore), each group alphabetical.
     *
     *     Table::names(); // ['accounts', 'articles', ..., '_cron_log', '_error_log', ...]
     *
     * Same list as namesFull(), just without the prefix.
     *
     * @return list<string> Base table names, prefix stripped
     */
    public function names(): array
    {
        $prefixLength = strlen($this->db->tablePrefix);
        return array_map(static fn(string $name) => substr($name, $prefixLength), $this->namesFull());
    }

    /**
     * Get every table's full MySQL name (prefix included): content tables first, then
     * system tables (underscore after the prefix), each group alphabetical.
     *
     *     Table::namesFull(); // ['cms_accounts', 'cms_articles', ..., 'cms__cron_log', ...]
     *
     * Only real tables whose names start with `tablePrefix` are listed; views and temporary
     * tables are not (exists() counts those). The list comes from information_schema rather
     * than SHOW TABLES, whose LIKE pattern MariaDB can ignore while temporary tables exist
     * (MDEV-32973). The TABLE_TYPE filter also keeps out temporary tables on MariaDB 11.4+,
     * the first server to list them in information_schema.
     *
     * @return list<string> Full table names, prefix included
     */
    public function namesFull(): array
    {
        $prefix        = $this->db->tablePrefix;
        $prefixLength  = strlen($prefix); // bytes == characters: the config check limits prefixes to ASCII
        $escapedPrefix = $this->mysqli->real_escape_string($prefix);
        $result        = $this->mysqli->query(
            "SELECT TABLE_NAME
               FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, $prefixLength) = '$escapedPrefix' AND TABLE_TYPE = 'BASE TABLE'",
        );
        $names         = array_column($result->fetch_all(), 0);
        $result->free();

        // content tables first, system tables (underscore after the prefix) last, alphabetical within each group
        $isSystemTable = static fn(string $name) => ($name[$prefixLength] ?? '') === '_';
        usort($names, static fn($a, $b) => ($isSystemTable($a) <=> $isSystemTable($b)) ?: ($a <=> $b));

        return $names;
    }

    //endregion
    //region Columns

    /**
     * Check whether a table has a column. Case-insensitive, like MySQL column names.
     * Returns false for an unknown table: no table, no column.
     *
     *     Table::hasColumn('articles', 'title');           // true
     *     Table::hasColumn('articles', 'TITLE');           // true (case-insensitive)
     *     Table::hasColumn('articles', 'no_such_column');  // false
     *
     * @param string $baseTable  Table name without prefix
     * @param string $columnName Column to look for
     * @return bool True when the column exists on the table
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function hasColumn(string $baseTable, string $columnName): bool
    {
        $namesLower = array_map('strtolower', $this->columnNames($baseTable));
        return in_array(strtolower($columnName), $namesLower, true);
    }

    /**
     * Get every column on a table, keyed by column name, in table order.
     *
     *     Table::columns('articles');
     *     // [
     *     //     'num'   => ['name' => 'num',   'type' => 'int unsigned', 'isNullable' => false, 'extra' => 'auto_increment', 'charset' => null],
     *     //     'title' => ['name' => 'title', 'type' => 'varchar(255)', 'isNullable' => true,  'extra' => '',               'charset' => 'utf8mb4'],
     *     // ]
     *
     * For just the names use columnNames(); for a name => type map use array_column($columns, 'type', 'name').
     *
     * Fields:
     *
     *     type      // the full column type, e.g. 'varchar(255)' or 'decimal(10,2) unsigned'
     *     extra     // e.g. 'auto_increment', 'on update CURRENT_TIMESTAMP', 'VIRTUAL GENERATED', 'STORED GENERATED'
     *     charset   // null for non-text columns
     *
     * type reads the same on every server, because deprecated display widths are cropped the way MySQL 8
     * prints them:
     *
     *     int(11)                    →  int                        // also the other int types and year(4)
     *     tinyint(1)                 →  tinyint(1)                 // the boolean marker keeps its width
     *     int(5) unsigned zerofill   →  int(5) unsigned zerofill   // the width sets the zero padding
     *
     * Default values are deliberately not returned: servers report information_schema's COLUMN_DEFAULT in
     * incompatible forms (MariaDB returns DDL text, MySQL raw values). Use columnDefinitions() with
     * defaultFromDefinition() instead.
     *
     * All-digit column names: PHP converts the key to an int ('2024' → 2024). $columns['2024'] still works,
     * but the key fails === and string type checks: cast it with (string) before passing it on.
     *
     * @param string $baseTable Table name without prefix
     * @return array<int|string, array{name: string, type: string, isNullable: bool, extra: string, charset: ?string}> columnName => column details
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function columns(string $baseTable): array
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $escapedFullTable = $this->mysqli->real_escape_string($this->db->tablePrefix . $baseTable);

        // SELECT * because not every server has every field (e.g. no GENERATION_EXPRESSION before MariaDB 10.2)
        $result = $this->mysqli->query(
            "SELECT *
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$escapedFullTable'
              ORDER BY ORDINAL_POSITION",
        );
        $rows   = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row['COLUMN_NAME']] = [
                'name'       => $row['COLUMN_NAME'],
                'type'       => self::cropIntDisplayWidth($row['COLUMN_TYPE']),
                'isNullable' => $row['IS_NULLABLE'] === 'YES',
                'extra'      => $row['EXTRA'],
                'charset'    => $row['CHARACTER_SET_NAME'],
                // no 'default' on purpose: COLUMN_DEFAULT is inconsistent across servers, use
                // columnDefinitions() with defaultFromDefinition() instead
                // no callers need these yet; uncomment when one does
                //'key'                  => $row['COLUMN_KEY'],                             // 'PRI', 'UNI', 'MUL', or ''
                //'collation'            => $row['COLLATION_NAME'],
                //'comment'              => $row['COLUMN_COMMENT'],
                //'generationExpression' => (string) ($row['GENERATION_EXPRESSION'] ?? ''), // informational only, not valid DDL
            ];
        }

        return $columns;
    }

    /**
     * Get a table's column names, in table order.
     *
     *     Table::columnNames('articles'); // ['num', 'createdDate', 'title', ...]
     *
     * To check for a single column use hasColumn().
     *
     * @param string $baseTable Table name without prefix
     * @return list<string> Column names
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function columnNames(string $baseTable): array
    {
        // array_column(), not array_keys(): PHP turns the array key '2024' into int(2024)
        return array_column($this->columns($baseTable), 'name');
    }

    /**
     * Get every column's definition SQL, keyed by column name, in table order.
     *
     *     Table::columnDefinitions('articles');
     *     // [
     *     //     'num'       => 'int NOT NULL AUTO_INCREMENT',
     *     //     'title'     => "varchar(255) NOT NULL DEFAULT ''",
     *     //     'full_name' => "varchar(101) GENERATED ALWAYS AS (concat(`last_name`,', ',`first_name`)) STORED",
     *     // ]
     *
     * Every string works in ALTER TABLE ... MODIFY COLUMN, and the same schema returns the same strings
     * on MySQL and MariaDB. Definitions are read from SHOW CREATE TABLE, the only place a server reports
     * a whole column as valid SQL (a generated column's expression, for example, is valid SQL nowhere
     * else), then the server differences are spelled one way:
     *
     *     int(11)                      →  int                        // deprecated display width; MySQL 8.0.19+ doesn't print it
     *     year(4)                      →  year                       // same, for YEAR columns
     *     CHARACTER SET utf8mb3        →  CHARACTER SET utf8         // same charset; MySQL 5.7 rejects the utf8mb3 spelling
     *     COLLATE utf8mb3_general_ci   →  COLLATE utf8_general_ci    // same rename, in collation names
     *     DEFAULT current_timestamp()  →  DEFAULT CURRENT_TIMESTAMP  // MariaDB prints the call form, MySQL the keyword; every server accepts the keyword
     *     DEFAULT uuid()               →  DEFAULT (uuid())           // MySQL requires parens around an expression default; MariaDB prints it without
     *     DEFAULT 0                    →  DEFAULT '0'                // MySQL quotes numbers, MariaDB prints them bare; same value, every server accepts quoted
     *     mediumtext DEFAULT NULL      →  mediumtext                 // text and blob only: MariaDB prints it, MySQL doesn't; NULL is the default either way
     *     AS ((`num` * 2))             →  AS (`num` * 2)             // generated columns: MySQL prints an extra pair; every server accepts one
     *
     * CHARACTER SET and COLLATE clauses:
     *   - one that repeats the table's own default is removed: the column inherits it anyway
     *   - a vendor default COLLATE ({@see self::DEFAULT_COLLATIONS}) is removed: MySQL and MariaDB don't
     *     agree on which collation is the default, and don't always accept each other's
     *   - except in a table with its own chosen collation, e.g. utf8mb4_bin: there the column comes back
     *     as CHARACTER SET utf8mb4, because with neither clause it would mean utf8mb4_bin
     *   - anything chosen on purpose stays: a different charset, or a collation such as utf8mb4_bin
     *
     * Not changed:
     *
     *     tinyint(1)                  // the boolean marker keeps its width; tinyint(1) unsigned loses it
     *     int(5) unsigned zerofill    // the width sets the zero padding
     *     DEFAULT CURRENT_TIMESTAMP   // never gains parens: (CURRENT_TIMESTAMP) is a syntax error on MySQL 5.7
     *     mediumtext DEFAULT 'abc'    // a real text default stays, in MySQL's form DEFAULT ('abc') too
     *     COMMENT 'was int(11)'       // quoted text is returned as printed: COMMENT, DEFAULT and enum values
     *     CHECK (`num` > 0)           // MariaDB only (on the column line); MySQL 8.0+ prints CONSTRAINT lines, 5.7 keeps none
     *
     * On MariaDB, MODIFY COLUMN drops a CHECK that the new definition doesn't repeat.
     * See docs/internal/db-behavior-matrix.md (2026-07).
     *
     * normalizeCreateTable() applies the same rules to a whole statement; showCreateTable() returns the
     * server's own text.
     *
     * All-digit column names: PHP converts the key to an int ('2024' → 2024). $definitions['2024'] still works,
     * but the key fails === and string type checks: cast it with (string) before passing it on.
     *
     * @param string $baseTable Table name without prefix
     * @return array<int|string, string> columnName => definition SQL
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function columnDefinitions(string $baseTable): array
    {
        return self::parseCreateTableColumns($this->showCreateTable($baseTable));
    }

    /**
     * Extract column definitions from SHOW CREATE TABLE output.
     * Separate from columnDefinitions() so tests can feed it fixture DDL without a database.
     *
     * @param string $createTableSql Full SHOW CREATE TABLE statement
     * @return array<int|string, string> columnName => definition SQL
     */
    private static function parseCreateTableColumns(string $createTableSql): array
    {
        $createTableSql = self::stripRedundantCharsetCollate($createTableSql);

        // column lines start with a backtick-quoted name; PRIMARY KEY, KEY, and CONSTRAINT lines don't
        $definitions = [];
        foreach (explode("\n", $createTableSql) as $line) {
            if (!preg_match('/^\s*`([^`]+)` (.*?),?$/', $line, $match)) {
                continue;
            }
            [, $columnName, $definition] = $match;
            [$definition, $literals]     = self::maskStringLiterals($definition);

            $definitions[$columnName] = strtr(self::normalizeColumnDefinition($definition), $literals);
        }

        return $definitions;
    }

    //endregion
    //region Create Table

    /**
     * Get a table's CREATE TABLE statement, verbatim as SHOW CREATE TABLE returns it.
     *
     *     Table::showCreateTable('articles');
     *     // CREATE TABLE `cms_articles` (
     *     //   `num` int NOT NULL AUTO_INCREMENT,
     *     //   ...
     *     // ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
     *
     * The output is this server's own formatting, so the same schema prints differently
     * across servers (int display widths, default collations, default spellings). For text
     * that reads the same everywhere and replays cleanly on any supported server, pass the
     * result through normalizeCreateTable().
     *
     * Expects an existing table: unknown tables throw MySQL's "table doesn't exist" error,
     * like columnDefinitions().
     *
     * @param string $baseTable Table name without prefix
     * @return string The CREATE TABLE statement
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function showCreateTable(string $baseTable): string
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $fullTable        = $this->db->tablePrefix . $baseTable;
        $escapedFullTable = $this->mysqli->real_escape_string($fullTable);

        $result = $this->mysqli->query("SHOW CREATE TABLE `$escapedFullTable`");
        $row    = $result->fetch_row();
        $result->free();

        return $row[1] ?? ''; // column 1: 'Create Table'
    }

    /**
     * Normalize a CREATE TABLE statement for cross-server portability. String in, string out:
     * no queries run, and quoted text on column lines (COMMENT, DEFAULT, enum values)
     * is never modified.
     *
     *     $sql = Table::normalizeCreateTable(Table::showCreateTable('articles'));
     *
     * Servers print the same schema differently, and some print DDL other servers reject, so
     * statements saved for replay elsewhere (backups, schema exports) are normalized first.
     * Column lines get the same rules as columnDefinitions():
     *
     *     int(11)                      →  int                        // deprecated display width; MySQL 8.0.19+ doesn't print it
     *     year(4)                      →  year                       // same, for YEAR columns
     *     CHARACTER SET utf8mb3        →  CHARACTER SET utf8         // same charset; MySQL 5.7 rejects the utf8mb3 spelling
     *     COLLATE utf8mb3_general_ci   →  COLLATE utf8_general_ci    // same rename, in collation names
     *     DEFAULT current_timestamp()  →  DEFAULT CURRENT_TIMESTAMP  // MariaDB prints the call form, MySQL the keyword; every server accepts the keyword
     *     DEFAULT uuid()               →  DEFAULT (uuid())           // MySQL requires parens around an expression default; MariaDB prints it without
     *     DEFAULT 0                    →  DEFAULT '0'                // MySQL quotes numbers, MariaDB prints them bare; same value, every server accepts quoted
     *     mediumtext DEFAULT NULL      →  mediumtext                 // text and blob only: MariaDB prints it, MySQL doesn't; NULL is the default either way
     *     AS ((`num` * 2))             →  AS (`num` * 2)             // generated columns: MySQL prints an extra pair; every server accepts one
     *
     * CHARACTER SET and COLLATE clauses on column lines:
     *   - one that repeats the table's own default is removed: the column inherits it anyway
     *   - a vendor default COLLATE ({@see self::DEFAULT_COLLATIONS}) is removed: MySQL and MariaDB don't
     *     agree on which collation is the default, and don't always accept each other's
     *   - except in a table with its own chosen collation, e.g. utf8mb4_bin: there the column comes back
     *     as CHARACTER SET utf8mb4, because with neither clause it would mean utf8mb4_bin
     *   - anything chosen on purpose stays: a different charset, or a collation such as utf8mb4_bin
     *
     * The table options line gets two of these rules: CHARSET=utf8mb3 → CHARSET=utf8 (and
     * COLLATE=utf8mb3_* → utf8_*), and a vendor default COLLATE= is removed, so each server applies its
     * own default on replay.
     *
     * Not changed:
     *
     *     tinyint(1)                  // the boolean marker keeps its width; tinyint(1) unsigned loses it
     *     int(5) unsigned zerofill    // the width sets the zero padding
     *     DEFAULT CURRENT_TIMESTAMP   // never gains parens: (CURRENT_TIMESTAMP) is a syntax error on MySQL 5.7
     *     mediumtext DEFAULT 'abc'    // a real text default stays, in MySQL's form DEFAULT ('abc') too
     *     COMMENT 'was int(11)'       // quoted text is returned as printed: COMMENT, DEFAULT and enum values
     *     CHECK (`num` > 0)           // on a column line (MariaDB) or as a CONSTRAINT line (MySQL 8.0+)
     *     KEY `title` (`title`)       // PRIMARY KEY, KEY and CONSTRAINT lines
     *
     * Engine, charset, and everything else replay as-is: this removes differences between server
     * versions, it doesn't upgrade schemas. See docs/internal/db-behavior-matrix.md (2026-07).
     *
     * @param string $createTableSql Full CREATE TABLE statement, as returned by showCreateTable()
     * @return string The normalized statement
     */
    public static function normalizeCreateTable(string $createTableSql): string
    {
        // COLUMN CHARSET/COLLATE NOISE - drop clauses that just restate the table's own defaults
        $createTableSql = self::stripRedundantCharsetCollate($createTableSql);

        // SERVER-DEFAULT COLLATIONS - stripped from the table options here (columns strip theirs
        // in normalizeColumnDefinition()), so each server applies its own default on replay and
        // a statement never names a collation the target doesn't have
        $defaultCollationsRx = '(?:' . implode('|', self::DEFAULT_COLLATIONS) . ')';

        $lines = explode("\n", $createTableSql);
        foreach ($lines as &$line) {
            // TABLE OPTIONS LINE ") ENGINE=... CHARSET=... COLLATE=..." - rewrite the charset
            // spelling and drop a server-default COLLATE=, keep everything else
            if (str_starts_with($line, ')')) {
                $line = self::rewriteUtf8mb3ToUtf8($line);
                $line = preg_replace("/\s*COLLATE=$defaultCollationsRx\b/", '', $line);
                continue;
            }

            // COLUMN LINES "`name` ..." - KEY, CONSTRAINT, and CREATE lines pass through untouched
            if (!preg_match('/^(\s*`[^`]+` )(.*)$/', $line, $match)) {
                continue;
            }
            [, $namePart, $definition] = $match;
            [$definition, $literals]   = self::maskStringLiterals($definition); // COMMENT/DEFAULT/enum text stays byte-identical

            $line = $namePart . strtr(self::normalizeColumnDefinition($definition), $literals);
        }
        unset($line);

        return implode("\n", $lines);
    }

    /**
     * Normalize one column definition so it reads the same from every supported server and
     * replays on every supported server. columnDefinitions() and
     * normalizeCreateTable() both call it, so they always agree on what a column looks like.
     * Their docblocks show these rules in the same table: a rule added here goes in both.
     *
     *     int(11) NOT NULL DEFAULT 0                      →  int NOT NULL DEFAULT '0'
     *     mediumtext DEFAULT NULL                         →  mediumtext
     *     varchar(50) CHARACTER SET utf8mb3 NOT NULL      →  varchar(50) CHARACTER SET utf8 NOT NULL
     *     timestamp NOT NULL DEFAULT current_timestamp()  →  timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
     *
     * Callers mask string literals first, so quoted text (COMMENT, DEFAULT, enum values) can
     * never match a rewrite here.
     *
     * @param string $maskedDefinition Column definition with string literals already masked
     * @return string The normalized definition, literals still masked
     */
    private static function normalizeColumnDefinition(string $maskedDefinition): string
    {
        $definition = self::rewriteUtf8mb3ToUtf8($maskedDefinition);

        // server-default collations are noise: servers disagree on whether they're printed at
        // all and on which collation is the default, so on replay each server applies its own
        $defaultCollationsRx = '(?:' . implode('|', self::DEFAULT_COLLATIONS) . ')';
        $definition          = preg_replace("/ COLLATE $defaultCollationsRx\\b/", '', $definition);

        $definition = self::cropIntDisplayWidth($definition);

        // MariaDB 10.2+ spells defaults current_timestamp(); MySQL spells them CURRENT_TIMESTAMP
        $definition = preg_replace('/\b(DEFAULT|ON UPDATE) current_timestamp(?:\(\))?(\(\d+\))?/i', '$1 CURRENT_TIMESTAMP$2', $definition);

        // vendors disagree on expression parens both ways: MySQL wraps generated-column
        // expressions in a redundant extra pair, and MariaDB prints expression defaults
        // without the parens MySQL's DDL grammar requires
        $definition = self::stripRedundantGeneratedParens($definition);
        $definition = self::parenthesizeExpressionDefault($definition);

        // Last two cleanups in one call, one pass each (TableTest pins all of these):
        //
        //     mediumtext DEFAULT NULL  →  mediumtext    // MariaDB prints it on nullable text/blob columns, MySQL prints nothing
        //     DEFAULT 0                →  DEFAULT '0'   // the way MySQL prints numeric defaults
        //
        // DEFAULT NULL: a nullable column defaults to NULL either way. Only text/blob, because on every
        // other type both vendors print DEFAULT NULL, so it's already identical and stays. Real text
        // defaults can't match: MariaDB's are quoted (masked by the caller), MySQL's keep their
        // expression parens.
        // Numeric defaults: numbers only, since NULL, CURRENT_TIMESTAMP and uuid() must stay bare to keep
        // their meaning, and string defaults are masked so they can't match.
        return preg_replace(
            ['/^((?:tiny|medium|long)?(?:text|blob)\b.*?) DEFAULT NULL\b/', "/\bDEFAULT (-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=,| |$)/"],
            ['$1',                                                          "DEFAULT '$1'"],
            $definition,
        );
    }

    /**
     * Replace quoted text with placeholders so normalization regexes can't match it, then
     * restore it afterward with strtr():
     *
     *     [$sql, $literals] = self::maskStringLiterals("varchar(255) DEFAULT 'a, b' COMMENT 'not int(11)'");
     *     // $sql:      "varchar(255) DEFAULT \x000\x00 COMMENT \x001\x00"
     *     // $literals: ["\x000\x00" => "'a, b'", "\x001\x00" => "'not int(11)'"]
     *
     *     // ... run regexes on $sql; the int(11) in the COMMENT can't match ...
     *
     *     $sql = strtr($sql, $literals);  // puts the original quoted text back
     *
     * Each placeholder is a counter wrapped in NUL bytes: the counter keeps placeholders
     * unique, and NUL never appears in SHOW CREATE output or matches a word/digit pattern,
     * so no transform can touch the token. Quotes inside a literal are handled in both
     * forms: doubled ('') and backslash-escaped.
     *
     * @return array{string, array<string, string>} [masked SQL, placeholder => original literal]
     */
    public static function maskStringLiterals(string $sql): array
    {
        $literals = [];
        $masked   = preg_replace_callback("/'(?:[^'\\\\]++|\\\\.|'')*+'/", static function (array $match) use (&$literals): string {
            $placeholder            = "\x00" . count($literals) . "\x00"; // counter wrapped in NULs to ensure it's unique
            $literals[$placeholder] = $match[0];
            return $placeholder;
        }, $sql);
        return [$masked, $literals];
    }

    /**
     * Remove column-level CHARACTER SET / COLLATE clauses that are redundant: ones spelling
     * out exactly what the column would inherit from the table's own defaults anyway.
     *
     *     `body` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL   // before
     *     `body` mediumtext NOT NULL                                             // after: same column
     *     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin            // the defaults they restate
     *
     * A column with a DIFFERENT charset or collation keeps it, and the table-options line
     * itself is never modified.
     *
     * One exception, for a table with its own chosen collation (anything but a vendor default, e.g.
     * utf8mb4_bin). There `varchar(80)` with no clause means utf8mb4_bin, so a column on the server's
     * default collation keeps CHARACTER SET, and each server gives it its own default on replay:
     *
     *     CHARACTER SET utf8mb4 COLLATE utf8mb4_bin             →  (both removed)                  // the table's own default
     *     CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci  →  COLLATE utf8mb4_unicode_520_ci  // a chosen collation needs no CHARACTER SET
     *     CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci      →  unchanged                       // a later step removes the vendor default COLLATE, CHARACTER SET utf8mb4 is left
     *     CHARACTER SET utf8mb4                                 →  unchanged                       // how MySQL 5.7 prints the row above
     *
     * Details:
     *   - the ") ENGINE=..." line is found by prefix, not position: partitioned tables append
     *     PARTITION lines after it
     *   - CHARSET and COLLATE are handled separately, because COLLATE is often omitted
     *   - the \w+ captures can't pick up regex syntax from a mangled line
     *   - the trailing \b stops a utf8 default from matching the utf8 at the start of a column's utf8mb4
     *
     * @param string $createTableSql Full CREATE TABLE statement
     * @return string The statement with redundant column charset/collate clauses removed
     */
    private static function stripRedundantCharsetCollate(string $createTableSql): string
    {
        $lines = explode("\n", $createTableSql);

        $tableLine = implode('', preg_grep('/^\)/', $lines));
        preg_match('/\bCHARSET=(\w+)/', $tableLine, $charsetMatch);
        preg_match('/\bCOLLATE=(\w+)/', $tableLine, $collateMatch);

        // In a table with its own chosen collation (the exception above), CHARACTER SET is removed
        // only when a COLLATE that stays follows it
        $vendorDefaultsRx           = str_replace('utf8_', 'utf8(?:mb3)?_', implode('|', self::DEFAULT_COLLATIONS)); // either spelling of legacy utf8
        $tableHasChosenCollation    = isset($collateMatch[1]) && !preg_match("/^(?:$vendorDefaultsRx)\$/", $collateMatch[1]);
        $onlyBeforeCollateThatStays = $tableHasChosenCollation ? "(?= COLLATE (?!(?:$vendorDefaultsRx)\\b))" : '';

        $redundantRxs = [];
        if (isset($charsetMatch[1])) {
            $redundantRxs[] = "/ CHARACTER SET $charsetMatch[1]\\b$onlyBeforeCollateThatStays/";
        }
        if (isset($collateMatch[1])) {
            $redundantRxs[] = "/ COLLATE $collateMatch[1]\\b/";
        }
        if (!$redundantRxs) {
            return $createTableSql;
        }

        // strip from column lines only (they start with a backtick-quoted name), with quoted
        // text masked so a COMMENT mentioning a charset can't match
        foreach ($lines as &$line) {
            if (!preg_match('/^(\s*`[^`]+` )(.*)$/', $line, $match)) {
                continue;
            }
            [$definition, $literals] = self::maskStringLiterals($match[2]);
            $definition              = preg_replace($redundantRxs, '', $definition);
            $line                    = $match[1] . strtr($definition, $literals);
        }
        unset($line);

        return implode("\n", $lines);
    }

    /**
     * Rewrite the utf8mb3 spelling to utf8 in masked DDL text: CHARACTER SET / CHARSET= clauses
     * and utf8mb3_* collation names. utf8mb4 can never match, and callers mask string literals
     * first so quoted text is untouched.
     *
     *     CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci  →  CHARACTER SET utf8 COLLATE utf8_general_ci
     *     CHARSET=utf8mb3 COLLATE=utf8mb3_uca1400_ai_ci     →  CHARSET=utf8 COLLATE=utf8_uca1400_ai_ci
     *     CHARACTER SET utf8mb4 COLLATE utf8mb4_bin         →  (unchanged: utf8mb4 is a different charset)
     *
     * At a glance (utf8 and utf8mb3 are the same charset, two spellings):
     *
     *   spelling   printed in SHOW CREATE by            accepted in DDL by
     *   utf8       MySQL/Percona 5.7, MariaDB <= 10.5   every supported server  <- we write this
     *   utf8mb3    MySQL/Percona 8.0+, MariaDB 10.6+    everything EXCEPT MySQL/Percona 5.7, MariaDB <= 10.5
     *   utf8mb4    (different charset - never touched by this rewrite)
     *
     * Nobody types utf8mb3 - newer servers print it for any column still on legacy 3-byte utf8.
     * Those columns come from pre-utf8mb4 installs and old backups, so without the rewrite the
     * same column reads differently per server and DDL from new servers fails to replay on old ones.
     *
     * TODO-MYSQL80: dropping MySQL 5.7 doesn't remove the need for this - the renamed servers
     * still print utf8mb3 while older DDL says utf8, so one canonical spelling is still needed.
     * Re-evaluate anyway when the minimum is raised to MySQL 8.0.
     *
     * @param string $maskedSql DDL text with string literals already masked
     * @return string The text with utf8mb3 spellings rewritten to utf8
     */
    private static function rewriteUtf8mb3ToUtf8(string $maskedSql): string
    {
        // One pattern covers both spellings: $1 keeps the clause, and the lookahead accepts a
        // collation's '_' suffix or a charset clause's word boundary without consuming either.
        // A bare 'COLLATE utf8mb3' would also match; no server prints one (collation names
        // always have a suffix), and rewriting it would be correct anyway
        return preg_replace('/\b(CHARACTER SET |CHARSET=|COLLATE[ =])utf8mb3(?=_|\b)/', '$1utf8', $maskedSql);
    }

    /**
     * Strip the redundant outer paren pair MySQL prints around generated-column expressions.
     * MySQL/Percona print 'GENERATED ALWAYS AS ((`num` * 2))' while MariaDB prints the
     * expression in single parens, and every supported server accepts the single-paren form
     * in DDL, so the extra layer is noise:
     *
     *     int GENERATED ALWAYS AS ((`num` * 2)) VIRTUAL  →  int GENERATED ALWAYS AS (`num` * 2) VIRTUAL
     *
     * Only a pair wrapping the ENTIRE expression is redundant: in AS ((`a` + 1) * (`b` + 2))
     * the leading paren closes mid-expression, so the code counts paren depth instead of using
     * a regex. Callers mask string literals first, so parens in quoted text can't miscount.
     *
     * @param string $maskedDefinition Column definition with string literals already masked
     * @return string The definition with redundant expression parens removed
     */
    private static function stripRedundantGeneratedParens(string $maskedDefinition): string
    {
        $marker   = 'GENERATED ALWAYS AS (';
        $position = strpos($maskedDefinition, $marker);
        if ($position === false) {
            return $maskedDefinition;
        }

        $open  = $position + strlen($marker) - 1;
        $close = self::matchingParenPos($maskedDefinition, $open);
        if ($close === null) {
            return $maskedDefinition;
        }

        $expression = substr($maskedDefinition, $open + 1, $close - $open - 1);
        while (str_starts_with($expression, '(') && self::matchingParenPos($expression, 0) === strlen($expression) - 1) {
            $expression = substr($expression, 1, -1);
        }

        return substr($maskedDefinition, 0, $open + 1) . $expression . substr($maskedDefinition, $close);
    }

    /**
     * Wrap a bare expression default in the parens MySQL requires. MariaDB prints
     * 'DEFAULT uuid()' while MySQL 8.0+ prints 'DEFAULT (uuid())', and MySQL's DDL grammar
     * rejects the bare spelling, so parenthesized is the one form every server that supports
     * expression defaults replays (MySQL 5.7 supports none, whatever the spelling):
     *
     *     varchar(36) NOT NULL DEFAULT uuid()  →  varchar(36) NOT NULL DEFAULT (uuid())
     *
     * current_timestamp defaults never gain parens: every server prints and accepts them
     * bare, and they're the one function default MySQL 5.7 allows, where the parenthesized
     * form is a syntax error. Callers mask string literals first, so parens in quoted
     * arguments can't miscount.
     *
     * @param string $maskedDefinition Column definition with string literals already masked
     * @return string The definition with a bare expression default parenthesized
     */
    private static function parenthesizeExpressionDefault(string $maskedDefinition): string
    {
        if (!preg_match('/\bDEFAULT (?!CURRENT_TIMESTAMP\b)[a-z_]\w*\(/i', $maskedDefinition, $match, PREG_OFFSET_CAPTURE)) {
            return $maskedDefinition;
        }
        // PREG_OFFSET_CAPTURE: each match slot is [matched text, byte offset]; the (int) cast is
        // for PhpStorm's stubs, which type every slot as string
        $matchedText = $match[0][0];
        $matchOffset = (int)$match[0][1];

        $open  = $matchOffset + strlen($matchedText) - 1;
        $close = self::matchingParenPos($maskedDefinition, $open);
        if ($close === null) {
            return $maskedDefinition;
        }

        $callStart = $matchOffset + strlen('DEFAULT ');
        return substr($maskedDefinition, 0, $callStart)
            . '(' . substr($maskedDefinition, $callStart, $close - $callStart + 1) . ')'
            . substr($maskedDefinition, $close + 1);
    }

    /**
     * Find the ')' that closes the '(' at $openPos, or null if it never closes.
     * Callers pass masked text, so parens inside string literals can't miscount.
     */
    public static function matchingParenPos(string $maskedText, int $openPos): ?int
    {
        $depth = 0;
        for ($pos = $openPos, $length = strlen($maskedText); $pos < $length; $pos++) {
            if ($maskedText[$pos] === '(') {
                $depth++;
            } elseif ($maskedText[$pos] === ')' && --$depth === 0) {
                return $pos;
            }
        }
        return null;
    }

    //endregion
    //region Indexes

    /**
     * Get the name of a table's PRIMARY KEY column, or '' when the table has no primary key.
     *
     *     Table::primaryKey('articles'); // 'num'
     *
     * A composite primary key spans multiple columns; this returns the first one in key order
     * (Seq_in_index = 1), which isn't always the first in column order. If we ever need the
     * full list, add a primaryKeys() method that returns them all in key order.
     *
     * @param string $baseTable Table name without prefix
     * @return string The first PRIMARY KEY column name, or '' when there's none
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function primaryKey(string $baseTable): string
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $fullTable        = $this->db->tablePrefix . $baseTable;
        $escapedFullTable = $this->mysqli->real_escape_string($fullTable);

        $result = $this->mysqli->query("SHOW INDEX FROM `$escapedFullTable` WHERE Key_name = 'PRIMARY' AND Seq_in_index = 1");
        $pkRow  = $result->fetch_assoc();
        $result->free();

        return $pkRow['Column_name'] ?? '';
    }

    /**
     * Get every index on a table, with the columns it spans and how it's classified.
     * Pass a column name to get only the indexes that include that column (case-insensitive, like MySQL).
     *
     *     Table::indexes('articles');
     *     // [
     *     //     ['name' => '_auto_title',    'cols' => ['title'],                 'isAuto' => true,  'isPrimary' => false, 'isUnique' => false, 'indexType' => 'BTREE', 'isVisible' => true, 'comment' => '', 'colsCsv' => 'title',                        'isFk' => false, 'isCustom' => false, 'definition' => 'KEY `_auto_title` (`title`)'],
     *     //     ['name' => 'idx_title_date', 'cols' => ['title', 'publish_date'], 'isAuto' => false, 'isPrimary' => false, 'isUnique' => true,  'indexType' => 'BTREE', 'isVisible' => true, 'comment' => '', 'colsCsv' => 'title(50), publish_date DESC', 'isFk' => false, 'isCustom' => true,  'definition' => 'UNIQUE KEY `idx_title_date` (`title`(50),`publish_date` DESC)'],
     *     // ]
     *     Table::indexes('articles', 'publish_date'); // just the second one
     *
     * The result is a plain list because a name doesn't work as an array key: PHP converts an all-digit
     * key to an int ('2024' → 2024). name is always a string. To read one index by name use
     * array_column($indexes, null, 'name')['idx_title_date'].
     *
     * Fields:
     *
     *     cols        // plain column names
     *     colsCsv     // the display form of cols, with prefix lengths and DESC, e.g. 'email(10), date DESC'
     *     isAuto      // named with the `_auto_` prefix: the indexes CMS Builder's field editor manages
     *     isFk        // the index MySQL creates automatically to back a FOREIGN KEY constraint
     *     isCustom    // everything else except PRIMARY: added manually, e.g. straight through MySQL
     *     indexType   // FULLTEXT, SPATIAL or VECTOR, HASH when the definition says USING HASH, otherwise BTREE
     *     isVisible   // false when the index is INVISIBLE (MySQL 8) or IGNORED (MariaDB)
     *     comment     // the index's COMMENT text, '' when none
     *     definition  // the index's line from SHOW CREATE TABLE, for ALTER TABLE ... ADD
     *
     * isFk: the constrained columns need an index, and MySQL won't let you drop it while the constraint
     * exists. A UNIQUE index is never isFk, even when its columns match a constraint's: MySQL never
     * auto-creates a UNIQUE one, so the admin added it on purpose and it counts as isCustom.
     *
     * A functional index part (MySQL 8) has no column name, so cols holds the parenthesized expression,
     * e.g. '(lower(`name`))'. The columnName filter can't match one: an index on (lower(`name`)) is NOT
     * returned when filtering by 'name', so callers cleaning up a column's indexes won't see it.
     *
     * An index on a MEMORY table is HASH unless it says otherwise, but SHOW CREATE TABLE doesn't print
     * that, so its indexType is BTREE.
     *
     * @param string      $baseTable  Table name without prefix
     * @param string|null $columnName Only return indexes that include this column
     * @return list<array{name: string, cols: list<string>, isAuto: bool, isPrimary: bool, isUnique: bool, indexType: string, isVisible: bool, comment: string, colsCsv: string, isFk: bool, isCustom: bool, definition: string}>
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     * @throws RuntimeException When the server doesn't print names in backticks, e.g. sql_mode has ANSI_QUOTES
     */
    public function indexes(string $baseTable, ?string $columnName = null): array
    {
        $indexes = self::parseIndexes($this->showCreateTable($baseTable));

        if ($columnName !== null) {
            $colLower = strtolower($columnName);
            $indexes  = array_filter($indexes, static fn($index) => in_array($colLower, array_map('strtolower', $index['cols']), true));
        }

        return array_values($indexes); // a plain list: each index's name is in its row
    }

    /**
     * Read the index lines in SQL text, one row per index with the same fields as indexes(). No queries run.
     * Pass a whole CREATE TABLE statement, or only index lines, one per line, with or without the comma
     * at the end:
     *
     *     Table::parseIndexes(Table::showCreateTable('articles')); // same as Table::indexes('articles')
     *
     *     Table::parseIndexes("KEY `idx_date` (`date` DESC,`title`(50))\nUNIQUE KEY `idx_email` (`email`)");
     *     // [
     *     //     ['name' => 'idx_date',  'cols' => ['date', 'title'], ..., 'colsCsv' => 'date DESC, title(50)', ..., 'definition' => 'KEY `idx_date` (`date` DESC,`title`(50))'],
     *     //     ['name' => 'idx_email', 'cols' => ['email'],         ..., 'colsCsv' => 'email',                ..., 'definition' => 'UNIQUE KEY `idx_email` (`email`)'],
     *     // ]
     *
     * Every other line is skipped, so text with no index lines returns []. isFk compares an index with the
     * FOREIGN KEY lines in the same text, so it's always false when you pass only index lines.
     *
     * @param string $sql Full CREATE TABLE statement, or index lines the way SHOW CREATE TABLE prints them
     * @return list<array{name: string, cols: list<string>, isAuto: bool, isPrimary: bool, isUnique: bool, indexType: string, isVisible: bool, comment: string, colsCsv: string, isFk: bool, isCustom: bool, definition: string}>
     * @throws RuntimeException When an index line has no name or columns that can be read, e.g. one edited by hand
     */
    public static function parseIndexes(string $sql): array
    {
        // Swap every `name` and 'string' for a number in the same quotes, since both can hold commas, parens and
        // words like KEY: "KEY `x, y` (`a`) COMMENT 'b'" → "KEY `0` (`1`) COMMENT '2'".
        // A name can have a line break in it. On these lines a string can't (servers print \n), so a stray ' stays on its own line
        $originals = [];
        $masked    = preg_replace_callback(
            "/`(?:[^`]++|``)*+`|'(?:[^'\\\\\r\n]++|\\\\.|'')*+'/",
            static function (array $match) use (&$originals): string {
                $quote                   = $match[0][0];
                $placeholder             = $quote . count($originals) . $quote;
                $originals[$placeholder] = $match[0];
                return $placeholder;
            },
            $sql,
        ) ?? throw new RuntimeException("parseIndexes(): a quoted name or string is too long to read"); // null at pcre.backtrack_limit
        $nameFrom  = static fn(string $placeholder): string => str_replace('``', '`', substr($originals[$placeholder], 1, -1));

        // The line that starts with ")" ends the indexes. Partitions come after it, and MySQL prints a line break in
        // a partition's COMMENT as is, so text in one could look like an index line
        $masked = preg_split('/^\)/m', $masked, 2)[0];

        // columns of each FOREIGN KEY constraint, for isFk
        $fkColumnSets = [];
        preg_match_all('/^\s*(?:CONSTRAINT `\d+` )?FOREIGN KEY \(([^)]*)\)/m', $masked, $fkLines);
        foreach ($fkLines[1] as $columnList) {
            preg_match_all('/`\d+`/', $columnList, $names);
            $fkColumnSets[] = array_map(static fn($name) => strtolower($nameFrom($name)), $names[0]);
        }

        $indexes = [];
        foreach (preg_split('/\r?\n/', $masked) as $line) {
            // an index line starts with KEY, or any one word and then KEY, so a new kind of index is still found
            if (!preg_match('/^\s*(?:(?!FOREIGN )\w+ )?KEY /', $line)) {
                continue;
            }
            $definition = strtr(trim($line, " \t,"), $originals);
            $unreadable = "parseIndexes(): can't read the name or columns in this index line: $definition";

            // the word before KEY, the name (only PRIMARY KEY has none), the column list in its parens, then the rest of the line
            preg_match('/^\s*(?:(\w+) )?KEY (?:(`\d+`) |(?<=PRIMARY KEY ))(\((?:[^()]++|(?3))*+\))(.*)$/', $line, $match) || throw new RuntimeException($unreadable);
            [, $kind, $maskedName, $columnList, $options] = $match;

            $cols        = [];
            $displayCols = []; // cols with prefix lengths and DESC, e.g. 'email(10)'; joined into colsCsv below
            $columns     = preg_split('/(\((?:[^()]++|(?1))*+\))(*SKIP)(*FAIL)|,/', substr($columnList, 1, -1)); // split on commas that aren't inside parens
            foreach ($columns as $column) {
                // a name, or an expression in parens (MySQL 8), then any length, DESC or other text
                preg_match('/^\s*(?:(`\d+`)|(\((?:[^()]++|(?2))*+\)))(.*?)\s*$/', $column, $match) || throw new RuntimeException($unreadable);
                [, $maskedCol, $expression, $suffix] = $match;

                $col           = $expression === '' ? $nameFrom($maskedCol) : strtr($expression, $originals);
                $cols[]        = $col;
                $displayCols[] = $col . strtr($suffix, $originals);
            }

            // classify the index:
            //   - isFk: non-UNIQUE, and columns exactly match an FK constraint's (case-insensitive, like MySQL)
            //   - UNIQUE never counts as isFk: MySQL doesn't auto-create UNIQUE indexes for FKs, so those are the admin's own
            //   - exact match only, no leftmost-prefix, by design: a composite index that merely starts with the
            //     FK columns was added by the admin (MySQL just reuses it), so it stays visible as isCustom.
            //     Don't "fix" this into a leftmost-prefix match; TableTest pins it
            $isPrimary = $kind === 'PRIMARY';
            $name      = $isPrimary ? 'PRIMARY' : $nameFrom($maskedName);
            $isAuto    = str_starts_with($name, '_auto_');
            $isUnique  = $isPrimary || $kind === 'UNIQUE';
            $isFk      = !$isUnique && in_array(array_map('strtolower', $cols), $fkColumnSets, true);

            $indexes[] = [
                'name'       => $name,
                'cols'       => $cols,
                'isAuto'     => $isAuto,
                'isPrimary'  => $isPrimary,
                'isUnique'   => $isUnique,
                'indexType'  => match (true) {
                    in_array($kind, ['FULLTEXT', 'SPATIAL', 'VECTOR'], true) => $kind,
                    str_contains($options, 'USING HASH')                     => 'HASH',
                    default                                                  => 'BTREE',
                },
                'isVisible'  => !preg_match('/INVISIBLE|IGNORED/', $options), // MySQL 8 INVISIBLE / MariaDB IGNORED
                'comment'    => preg_match("/COMMENT ('\d+')/", $options, $match) ? self::unquoteString($originals[$match[1]]) : '',
                'colsCsv'    => implode(', ', $displayCols),
                'isFk'       => $isFk,
                'isCustom'   => !$isAuto && !$isPrimary && !$isFk,
                'definition' => $definition,
            ];
        }

        return $indexes;
    }

    //endregion
    //region Foreign Keys

    /**
     * List every FOREIGN KEY constraint on a table, ordered by name.
     * Pass a column name to get only the constraints that include that column (case-insensitive, like MySQL).
     *
     *     Table::foreignKeys('articles');
     *     // [
     *     //     ['name' => 'cmsb_articles_ibfk_1', 'cols' => ['author_num'], 'refDatabase' => 'cms', 'refTable' => 'cmsb_accounts', 'refCols' => ['num'], 'onDelete' => 'SET NULL', 'onUpdate' => 'RESTRICT'],
     *     // ]
     *     Table::foreignKeys('articles', 'author_num'); // just that one
     *
     * The result is a plain list because a name doesn't work as an array key: MariaDB 12.1+ names
     * constraints 1, 2, 3, and PHP converts an all-digit key to an int ('1' → 1). name is always a string.
     *
     * refDatabase and refTable say where the referenced table is: a constraint can reference any table
     * in any database on the server, so refTable is its real MySQL name, prefix included.
     * cols and refCols align by position: cols[0] references refCols[0].
     * onDelete/onUpdate are MySQL's rules: RESTRICT, CASCADE, SET NULL, or NO ACTION.
     *
     * @param string      $baseTable  Table name without prefix
     * @param string|null $columnName Only return constraints that include this column
     * @return list<array{name: string, cols: list<string>, refDatabase: string, refTable: string, refCols: list<string>, onDelete: string, onUpdate: string}>
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function foreignKeys(string $baseTable, ?string $columnName = null): array
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $escapedFullTable = $this->mysqli->real_escape_string($this->db->tablePrefix . $baseTable);

        // Two queries, not a KEY_COLUMN_USAGE JOIN REFERENTIAL_CONSTRAINTS: MariaDB only applies
        // schema/table filters to an information_schema table queried on its own, so the join reads
        // every foreign key on the server (~460ms on a 1,600-table dev box vs ~1ms for two queries).
        $result = $this->mysqli->query(
            "SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$escapedFullTable' AND REFERENCED_TABLE_NAME IS NOT NULL
              ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION",
        );
        $rows   = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        $onDeleteUpdateRules = []; // constraintName => [DELETE_RULE, UPDATE_RULE]
        if ($rows) {
            $result = $this->mysqli->query(
                "SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE
                   FROM information_schema.REFERENTIAL_CONSTRAINTS
                  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '$escapedFullTable'",
            );
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $rule) {
                $onDeleteUpdateRules[$rule['CONSTRAINT_NAME']] = $rule;
            }
            $result->free();
        }

        $foreignKeys = [];
        foreach ($rows as $row) {
            $name                            = $row['CONSTRAINT_NAME'];
            $foreignKeys[$name]              ??= [
                'name'        => $name,
                'cols'        => [],
                'refDatabase' => $row['REFERENCED_TABLE_SCHEMA'],
                'refTable'    => $row['REFERENCED_TABLE_NAME'],
                'refCols'     => [],
                'onDelete'    => $onDeleteUpdateRules[$name]['DELETE_RULE'],
                'onUpdate'    => $onDeleteUpdateRules[$name]['UPDATE_RULE'],
            ];
            $foreignKeys[$name]['cols'][]    = $row['COLUMN_NAME'];
            $foreignKeys[$name]['refCols'][] = $row['REFERENCED_COLUMN_NAME'];
        }

        if ($columnName !== null) {
            $colLower    = strtolower($columnName);
            $foreignKeys = array_filter($foreignKeys, static fn($fk) => in_array($colLower, array_map('strtolower', $fk['cols']), true));
        }

        return array_values($foreignKeys);
    }

    /**
     * List every FOREIGN KEY constraint that references a table, ordered by database, table, then name.
     * The reverse of foreignKeys(): which tables point at this one.
     *
     *     Table::foreignKeysReferencing('accounts');
     *     // [
     *     //     ['name' => 'cmsb_articles_ibfk_1', 'database' => 'cms', 'fullTable' => 'cmsb_articles', 'cols' => ['author_num'], 'refCols' => ['num']],
     *     //     ['name' => 'cmsb_comments_ibfk_1', 'database' => 'cms', 'fullTable' => 'cmsb_comments', 'cols' => ['account_num'], 'refCols' => ['num']],
     *     // ]
     *
     * The result is a plain list because a name doesn't identify one constraint: MariaDB 12.1+
     * names them 1, 2, 3 in every table, and a table in another database can reuse a name on any
     * server. name, database, and fullTable together identify one.
     *
     * database and fullTable say where the referencing table is: any table in any database on the
     * server can hold the constraint, so fullTable is its real MySQL name, prefix included. cols are
     * the referencing table's columns; refCols are this table's columns they point at, aligned by
     * position: cols[0] references refCols[0].
     *
     * @param string $baseTable Table name without prefix
     * @return list<array{name: string, database: string, fullTable: string, cols: list<string>, refCols: list<string>}>
     * @throws InvalidArgumentException For names with characters outside a-z, A-Z, 0-9, _, -
     */
    public function foreignKeysReferencing(string $baseTable): array
    {
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $escapedFullTable = $this->mysqli->real_escape_string($this->db->tablePrefix . $baseTable);
        $result           = $this->mysqli->query(
            "SELECT TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = '$escapedFullTable'
              ORDER BY TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION",
        );
        $rows             = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        $foreignKeys = [];
        foreach ($rows as $row) {
            $key                            = "$row[TABLE_SCHEMA]\0$row[TABLE_NAME]\0$row[CONSTRAINT_NAME]"; // \0 can't be in a name; a dot can
            $foreignKeys[$key]              ??= [
                'name'      => $row['CONSTRAINT_NAME'],
                'database'  => $row['TABLE_SCHEMA'],
                'fullTable' => $row['TABLE_NAME'],
                'cols'      => [],
                'refCols'   => [],
            ];
            $foreignKeys[$key]['cols'][]    = $row['COLUMN_NAME'];
            $foreignKeys[$key]['refCols'][] = $row['REFERENCED_COLUMN_NAME'];
        }

        return array_values($foreignKeys);
    }

    //endregion
    //region Internal Helpers

    /**
     * Crop the deprecated display width from the start of a column type or definition. Widths never
     * affected storage or range, and MySQL 8.0.19+ omits them from its output, so cropping makes
     * types read the same on every server:
     *
     *     int(11) unsigned NOT NULL  →  int unsigned NOT NULL
     *     year(4)                    →  year
     *     tinyint(1) unsigned        →  tinyint unsigned           // unsigned loses the width (MySQL bugs #100309/#105667)
     *     tinyint(1)                 →  tinyint(1)                 // kept: connectors treat plain signed tinyint(1) as boolean
     *     int(5) unsigned zerofill   →  int(5) unsigned zerofill   // kept: the width sets the zero-padding amount
     *
     * The two kept forms match MySQL 8's own output. \w*int matches the five int types;
     * point/multipoint never take parens.
     */
    private static function cropIntDisplayWidth(string $typeSql): string
    {
        if (stripos($typeSql, 'zerofill') !== false) {
            return $typeSql;
        }
        return preg_replace('/^(?!tinyint\(1\)(?! unsigned))(\w*int|year)\(\d+\)/i', '$1', $typeSql);
    }

    /**
     * Turn a single-quoted MySQL string, e.g. from SHOW CREATE TABLE, back into plain text:
     * removes the quotes around it and unescapes what's inside. Doesn't support double-quoted
     * strings, which SHOW CREATE TABLE never prints.
     *
     *     TableInfo::unquoteString("'draft'"); // "draft"
     *
     * Input, and the text it returns:
     *
     *     'it''s'       →  it's              // SHOW CREATE TABLE prints a quote this way
     *     'it\'s'       →  it's              // the other way to write one in SQL
     *     'say "hi"'    →  say "hi"          // double quotes don't need an escape
     *     'say \"hi\"'  →  say "hi"
     *     'a\\b'        →  a\b
     *     'a\nb'        →  a, line break, b  // \r, \t, \0 and \Z are converted too
     *     'a\\nb'       →  a\nb              // a backslash and the letter n, not a line break
     *
     * @param string $quotedString One single-quoted string, with its quotes
     * @return string The plain text, without quotes around it
     */
    public static function unquoteString(string $quotedString): string
    {
        return strtr(substr($quotedString, 1, -1), [
            "''"   => "'",
            "\\\\" => "\\",
            "\\'"  => "'",
            '\\"'  => '"',
            '\\n'  => "\n",
            '\\r'  => "\r",
            '\\t'  => "\t",
            '\\0'  => "\0",
            '\\Z'  => "\x1a",
        ]);
    }

    //endregion
    //region Internals

    /** The connection whose tablePrefix applies */
    private Connection $db;

    /** Raw handle for this class's queries: plain-array results, unaffected by connection settings */
    private MysqliWrapper|MysqliWrapperReplay $mysqli;

    public function __construct(Connection $db)
    {
        $this->db     = $db;
        $this->mysqli = $db->mysqli ?? throw new RuntimeException("TableInfo requires a connected Connection.");
    }

    //endregion
}
