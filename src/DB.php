<?php
declare(strict_types=1);

namespace Itools\ZenDB;

use InvalidArgumentException;
use Itools\SmartArray\SmartArrayBase;
use Itools\SmartString\SmartString;
use RuntimeException;
use Throwable;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function abs, count, explode, intdiv, is_float, is_null, min, str_replace;
use const PHP_INT_MAX;

/**
 * DB is a static facade for ZenDB that provides convenient static methods for database access.
 *
 * For the common case (single connection), use the static methods:
 *     DB::connect(['hostname' => 'localhost', ...]);
 *     $users = DB::select('users');
 *
 * For multiple connections or different settings, use Connection instances directly:
 *     $remote = new Connection(['hostname' => 'remote.example.com', ...]);
 *     $rows = $remote->select('legacy_table');
 */
class DB
{
    use DBInternals;
    use DBDeprecations;

    //region Constants

    /**
     * Format string for MySQL DATETIME columns: '2026-03-16 14:30:00'
     */
    public const DATETIME = 'Y-m-d H:i:s';

    /**
     * Format string for MySQL DATE columns: '2026-03-16'
     */
    public const DATE = 'Y-m-d';

    /**
     * Format string for MySQL TIME columns: '14:30:00'
     */
    public const TIME = 'H:i:s';

    //endregion
    //region Public Properties

    /**
     * The raw mysqli connection instance for direct database access.
     */
    public static MysqliWrapper|MysqliWrapperReplay|null $mysqli = null;

    /**
     * Version, vendor, TLS, and query-log facts about the connected database server.
     * Set at connect, null when disconnected.
     *
     *     DB::$server->version();  // "10.6.27"
     *
     * @undocumented
     */
    public static ?Server $server = null;

    /**
     * Table prefix prepended to table names (e.g., 'cms_'), copied from the default connection
     * at connect. Assigning it doesn't change the prefix queries use.
     */
    public static string $tablePrefix = '';

    /**
     * Queries sent since the request started, across all connections. Each query,
     * prepared-statement execute, and multi_query call counts as one, including
     * ZenDB's own connection-setup queries; connects don't count. Failed queries
     * count too. Assign 0 to restart the count.
     *
     * @internal API may change between releases
     */
    public static int $queryCount = 0;

    //endregion
    //region Connection

    /**
     * Connect to the database and set as the default connection.
     * Throws if already connected. To reconnect, call disconnect() first.
     *
     *     DB::connect(['hostname' => 'localhost', 'database' => 'my_db', ...]);
     *     DB::select('users');  // Uses the default connection
     *
     * @param array{
     *     hostname:               string,      // Database server hostname
     *     username:               string,      // Database username
     *     password:               string,      // Database password (use '' for none)
     *     database:               string,      // Database name
     *     tablePrefix?:           string,      // Prefix for table names (default: '')
     *     useSmartJoins?:         bool,        // Add `table.column` keys to JOIN results, first-wins on duplicate columns (default: true)
     *     useSmartStrings?:       bool,        // Wrap values in SmartString objects (default: true)
     *     usePhpTimezone?:        bool,        // Sync MySQL timezone with PHP (default: true)
     *     loadHandler?:           callable,    // @undocumented Custom result loading handler
     *     versionRequired?:       string,      // Minimum MySQL version or compatible (default: '5.7.32')
     *     requireSSL?:            bool,        // Encrypt the connection; no certificate verification (default: false)
     *     databaseAutoCreate?:    bool,        // Create database if missing (default: false)
     *     connectTimeout?:        int,         // Connection timeout in seconds (default: 3)
     *     readTimeout?:           int,         // Read timeout in seconds (default: 60)
     *     queryLogger?:           callable,    // @undocumented fn(string $query, float $secs, ?Throwable $exception) - logged queries have values inlined, so redacting sensitive data is the callback's job; don't run queries from inside the callback
     *     sqlMode?:               string,      // Session sql_mode; '' keeps the server's (default: 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')
     *     encryptionKey?:         string,      // AES encryption key, sets MySQL @ek session variable on first use
     * } $config
     * @throws RuntimeException If already connected, a required key is missing, or the connection fails
     * @throws InvalidArgumentException If $config has an unknown key or an invalid tablePrefix
     * @see Connection::__construct()
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public static function connect(#[\SensitiveParameter] array $config = []): void
    {
        if (self::isConnected()) {
            throw new RuntimeException("Already connected. To reconnect, call disconnect() first.");
        }

        $conn = new Connection($config);

        self::$db          = $conn;
        self::$mysqli      = $conn->mysqli;
        self::$server      = $conn->server;
        self::$tablePrefix = $conn->tablePrefix;
    }

    /**
     * Check if connected to the database.
     *
     * @param bool $ping Whether to ping the server to verify connection
     */
    public static function isConnected(bool $ping = false): bool
    {
        return self::$db !== null && self::$db->isConnected($ping);
    }

    /**
     * Disconnect from the database.
     *
     * @throws RuntimeException Inside transaction(), because MySQL would roll the transaction back
     * @throws RuntimeException Until releaseLock() is called for each lock the connection took with getLock(), because a new connection wouldn't hold it
     */
    public static function disconnect(): void
    {
        if (self::$db !== null) {
            self::$db->disconnect();
            self::$db          = null;
            self::$mysqli      = null;
            self::$server      = null;
            self::$tablePrefix = '';
        }
    }

    /**
     * Wrapper for {@see Connection::clone()}
     *
     * @param array{
     *     tablePrefix?:     string,    // Prefix for table names
     *     useSmartJoins?:   bool,      // Add `table.column` keys to JOIN results, first-wins on duplicate columns
     *     useSmartStrings?: bool,      // Wrap values in SmartString objects
     * } $config Configuration overrides
     */
    public static function clone(array $config = []): Connection
    {
        return self::connection()->clone($config);
    }

    //endregion
    //region Query Methods

    /**
     * Wrapper for {@see Connection::query()}
     */
    public static function query(string $sqlTemplate, ...$params): SmartArrayBase
    {
        return self::connection()->query($sqlTemplate, ...$params);
    }

    /**
     * Wrapper for {@see Connection::queryOne()}
     */
    public static function queryOne(string $sqlTemplate, ...$params): SmartArrayBase
    {
        return self::connection()->queryOne($sqlTemplate, ...$params);
    }

    /**
     * Wrapper for {@see Connection::select()}
     */
    public static function select(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): SmartArrayBase
    {
        return self::connection()->select($baseTable, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::selectOne()}
     */
    public static function selectOne(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): SmartArrayBase
    {
        return self::connection()->selectOne($baseTable, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::insert()}
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public static function insert(string $baseTable, #[\SensitiveParameter] array $values): int
    {
        return self::connection()->insert($baseTable, $values);
    }

    /**
     * Wrapper for {@see Connection::update()}
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public static function update(string $baseTable, #[\SensitiveParameter] array $values, int|array|string|RawSql $whereEtc, ...$params): int
    {
        return self::connection()->update($baseTable, $values, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::delete()}
     */
    public static function delete(string $baseTable, int|array|string|RawSql $whereEtc, ...$params): int
    {
        return self::connection()->delete($baseTable, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::count()}
     */
    public static function count(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): int
    {
        return self::connection()->count($baseTable, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::hasRows()}
     */
    public static function hasRows(string $baseTable, array|string|RawSql $whereEtc = [], ...$params): bool
    {
        return self::connection()->hasRows($baseTable, $whereEtc, ...$params);
    }

    /**
     * Wrapper for {@see Connection::transaction()}
     *
     * @throws Throwable Re-throws any exception after rolling back
     */
    public static function transaction(callable $fn): mixed
    {
        return self::connection()->transaction($fn);
    }

    //endregion
    //region Named Locks

    /**
     * Wrapper for {@see Connection::getLock()}
     */
    public static function getLock(string $name, int $waitSeconds = 0): bool
    {
        return self::connection()->getLock($name, $waitSeconds);
    }

    /**
     * Wrapper for {@see Connection::releaseLock()}
     */
    public static function releaseLock(string $name): bool
    {
        return self::connection()->releaseLock($name);
    }

    /**
     * Wrapper for {@see Connection::withLock()}
     *
     * @throws Throwable Re-throws any exception from $fn after releasing the lock
     */
    public static function withLock(string $name, callable $fn, int $waitSeconds = 0): bool
    {
        return self::connection()->withLock($name, $fn, $waitSeconds);
    }

    //endregion
    //region Table Helpers

    /**
     * Wrapper for {@see Connection::getBaseTable()}
     */
    public static function getBaseTable(string $table, bool $checkDb = false): string
    {
        return self::connection()->getBaseTable($table, $checkDb);
    }

    /**
     * Wrapper for {@see Connection::getFullTable()}
     */
    public static function getFullTable(string $table, bool $checkDb = false): string
    {
        return self::connection()->getFullTable($table, $checkDb);
    }

    //endregion
    //region SQL Generation

    /**
     * Mark a value as raw SQL (not to be escaped/quoted).
     */
    public static function rawSql(string|int|float|null $value): RawSql
    {
        if (is_null($value)) {
            return new RawSql('NULL');
        }
        return new RawSql((string)$value);
    }

    /**
     * Generates a LIMIT/OFFSET SQL clause for pagination.
     *
     * Both numbers are cast to int, so a page number straight from a URL can't put
     * anything in your SQL. A page number too big to multiply out gets capped so the
     * OFFSET stays a whole number; pages past the end of the data return nothing.
     *
     * Nothing caps the page size. Ask for a million per page and MySQL returns a
     * million rows and PHP holds them all. Pick that number in your code, not from
     * the request.
     *
     * @param mixed $page The current page number, cast to int and made positive; anything that comes out 0 (empty, non-numeric) becomes 1
     * @param mixed $perPage Records per page, cast to int and made positive; anything that comes out 0 (empty, non-numeric) becomes 10
     * @return RawSql LIMIT/OFFSET clause
     */
    public static function pagingSql(mixed $page, mixed $perPage = 10): RawSql
    {
        $page    = abs((int)$page) ?: 1;
        $perPage = abs((int)$perPage) ?: 10;
        $page    = is_float($page) ? PHP_INT_MAX : $page;             // abs(PHP_INT_MIN) doesn't fit in an int, so abs() returns a float
        $perPage = is_float($perPage) ? PHP_INT_MAX : $perPage;
        $page    = min($page, intdiv(PHP_INT_MAX - 1, $perPage) + 1); // keep (page-1)*perPage an int: overflowing to float writes E-notation, which is a MySQL syntax error

        $offset = ($page - 1) * $perPage;
        return self::rawSql("LIMIT $perPage OFFSET $offset");
    }

    /**
     * Wrapper for {@see Connection::likeContains()}
     */
    public static function likeContains(string|int|float|null|SmartString $input): RawSql
    {
        return self::connection()->likeContains($input);
    }

    /**
     * Wrapper for {@see Connection::likeContainsTSV()}
     */
    public static function likeContainsTSV(string|int|float|null|SmartString $input): RawSql
    {
        return self::connection()->likeContainsTSV($input);
    }

    /**
     * Wrapper for {@see Connection::likeStartsWith()}
     */
    public static function likeStartsWith(string|int|float|null|SmartString $input): RawSql
    {
        return self::connection()->likeStartsWith($input);
    }

    /**
     * Wrapper for {@see Connection::likeEndsWith()}
     */
    public static function likeEndsWith(string|int|float|null|SmartString $input): RawSql
    {
        return self::connection()->likeEndsWith($input);
    }

    //endregion
    //region Encryption

    /**
     * Wrapper for {@see Connection::encryptValue()}
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public static function encryptValue(#[\SensitiveParameter] string|int|float|null|SmartString $value): string|null
    {
        return self::connection()->encryptValue($value);
    }

    /**
     * Returns the SQL expression to decrypt an encrypted column using the session encryption key (@ek).
     * Used internally by the {{column}} template syntax and available for custom query building.
     *
     * Takes a column name ('apiToken') or table.column ('users.apiToken') - one dot at most.
     * Don't pass a table name alone; it would be treated as a column called that.
     * Names go into the SQL exactly as written: the table half is the real table name or a
     * join alias, and `tablePrefix` is never added. Need the prefix? Write it out
     * ('cms_users.apiToken') or use the {{::table.column}} template form.
     *
     *     DB::decryptExpr('email')                // "AES_DECRYPT(`email`, @ek)"
     *     DB::decryptExpr('blog.title')           // "AES_DECRYPT(`blog`.`title`, @ek)"
     *     DB::decryptExpr('u.email')              // "AES_DECRYPT(`u`.`email`, @ek)" - join alias
     *     DB::decryptExpr('cms_users.apiToken')   // "AES_DECRYPT(`cms_users`.`apiToken`, @ek)" - prefix written in
     *
     * The expression returns bytes, not text. Wrap it in CONVERT(... USING utf8mb4) for these:
     *
     *     SELECT DISTINCT CONVERT({{email}} USING utf8mb4) AS email FROM ::users   // SELECT list with DISTINCT, GROUP BY or UNION: decrypted once, not twice
     *     WHERE CONVERT({{email}} USING utf8mb4) LIKE ?                            // matching that ignores case
     *     SELECT COALESCE(CONVERT({{email}} USING utf8mb4), ?) FROM ::users        // an encrypted column inside a function
     *
     * @param string $column Column name, optionally table-qualified ("table.column", one dot max)
     * @return string SQL expression
     * @see Connection::encryptValue() for the write side (encrypts in PHP, same bytes as AES_ENCRYPT)
     */
    public static function decryptExpr(string $column): string
    {
        $parts = explode('.', $column);
        foreach ($parts as $part) {
            if (count($parts) > 2 || !self::isIdentifier($part)) {
                throw new InvalidArgumentException("Invalid column name `$column` in decryptExpr(), expected column or table.column with characters: a-z, A-Z, 0-9, _, -");
            }
        }
        $column = str_replace('.', '`.`', $column); // "blog.title" => "blog`.`title"
        return "AES_DECRYPT(`$column`, @ek)";       // => AES_DECRYPT(`blog`.`title`, @ek)
    }

    //endregion

}
