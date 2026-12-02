<?php
declare(strict_types=1);

namespace Itools\ZenDB;

use Closure;
use InvalidArgumentException;
use Itools\SmartArray\SmartArrayBase;
use Itools\SmartString\SmartString;
use RuntimeException;
use Throwable;
use mysqli_sql_exception;
use WeakMap;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function array_change_key_case, array_diff, array_diff_key, array_key_first, array_keys, count, defined, hash, implode, in_array, is_bool, is_float, is_int, is_null, is_object, is_string, md5, mysqli_report, openssl_decrypt, openssl_encrypt, preg_match, reset, rtrim, str_contains, str_replace, str_starts_with, strlen, strtolower, strtr, substr, trigger_error, version_compare;
use const E_USER_WARNING, MYSQLI_CLIENT_SSL, MYSQLI_OPT_CONNECT_TIMEOUT, MYSQLI_OPT_INT_AND_FLOAT_NATIVE, MYSQLI_OPT_READ_TIMEOUT, MYSQLI_REPORT_ERROR, MYSQLI_REPORT_STRICT, MYSQLI_SET_CHARSET_NAME, OPENSSL_RAW_DATA;

/**
 * Connection class for ZenDB - manages a single database connection with its own settings.
 *
 * Usage:
 *     // Create default connection (use DB::connect)
 *     DB::connect(['hostname' => 'localhost', 'database' => 'my_db', ...]);
 *
 *     // Create standalone connection
 *     $remote = new Connection(['hostname' => 'remote.example.com', 'database' => 'legacy']);
 *
 *     // Clone with different settings
 *     $db = DB::clone(['useSmartJoins' => false]);
 */
class Connection
{
    use ConnectionInternals;
    use ConnectionDeprecations;

    //region Public Properties

    /**
     * The raw mysqli connection instance. You can use this for direct access to mysqli methods if needed.
     *
     * TODO-PHP84: Make this `public private(set)` so it can't be set by accident; reads keep working.
     */
    public MysqliWrapper|MysqliWrapperReplay|null $mysqli = null;

    /**
     * Test seam: when set, connect() calls this instead of `new MysqliWrapper()` to
     * substitute a recording wrapper or a MysqliWrapperReplay serving recorded results.
     * Signature: fn(?callable $queryLogger): MysqliWrapper|MysqliWrapperReplay
     *
     * @internal
     */
    public static ?Closure $mysqliWrapperFactory = null;

    /**
     * Version, vendor, TLS, and query-log facts about the connected database server.
     * Set at connect, null when disconnected.
     *
     *     $db->server->version();  // "10.6.27"
     *
     * TODO-PHP84: Make this `public private(set)` so it can't be set by accident; reads keep working.
     */
    public ?Server $server = null;

    /**
     * MySQL-level facts about this connection's tables, bound to its tablePrefix.
     * Set at connect, null when disconnected. On the default connection the Table
     * class wraps this: Table::exists() and $db->table->exists() are the same call.
     *
     *     $db->table->exists('users');  // true/false
     *
     * TODO-PHP84: Make this `public private(set)` so it can't be set by accident; reads keep working.
     *
     * @internal API may change between releases
     */
    public ?TableInfo $table = null;

    /**
     * Table prefix prepended to table names (e.g., 'cms_').
     * Set it with DB::connect(['tablePrefix' => ...]) or DB::clone(['tablePrefix' => ...]), which validate it.
     *
     * TODO-PHP84: Make this `public private(set)` so it can't be set by accident; reads keep working.
     */
    public string $tablePrefix = '';

    /**
     * Add table-prefixed keys to JOIN results for column disambiguation
     */
    public bool $useSmartJoins = true;

    /**
     * Return values as SmartString objects with auto HTML-encoding
     */
    public bool $useSmartStrings = true;

    //endregion
    //region Connection

    /**
     * Create a new database connection.
     *
     *     DB::connect($config)      // Create and set as default connection
     *     new Connection($config)   // Create standalone connection
     *
     * @param array{
     *     hostname:              string,    // Database server hostname
     *     username:              string,    // Database username
     *     password:              string,    // Database password (use '' for none)
     *     database:              string,    // Database name
     *     tablePrefix?:          string,    // Prefix for table names (default: '')
     *     useSmartJoins?:        bool,      // Add table.column keys to JOIN results (default: true)
     *     useSmartStrings?:      bool,      // Return SmartString values (default: true)
     *     usePhpTimezone?:       bool,      // Sync MySQL timezone with PHP (default: true)
     *     loadHandler?:          callable,  // @undocumented Custom result loading handler
     *     versionRequired?:      string,    // Minimum MySQL version or compatible (default: '5.7.32')
     *     requireSSL?:           bool,      // Encrypt the connection; no certificate verification (default: false)
     *     databaseAutoCreate?:   bool,      // Create database if missing (default: false)
     *     connectTimeout?:       int,       // Connection timeout in seconds (default: 3)
     *     readTimeout?:          int,       // Read timeout in seconds (default: 60)
     *     queryLogger?:          callable,  // @undocumented fn(string $query, float $secs, ?Throwable $exception) - logged queries have values inlined, so redacting sensitive data is the callback's job; don't run queries from inside the callback
     *     sqlMode?:              string,    // Session sql_mode; '' keeps the server's (default: 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')
     *     encryptionKey?:        string,    // AES encryption key, sets MySQL @ek session variable on first use
     * } $config
     *
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function __construct(#[\SensitiveParameter] array $config = [])
    {
        // Seal credentials into vault (removes credential keys from $config)
        $this->sealSecrets($config);

        // Apply remaining config to properties (sealSecrets() already consumed the credential keys)
        $settableKeys = ['tablePrefix', 'useSmartJoins', 'useSmartStrings', 'usePhpTimezone',
                         'loadHandler', 'versionRequired', 'requireSSL', 'databaseAutoCreate',
                         'connectTimeout', 'readTimeout', 'queryLogger', 'sqlMode'];

        foreach ($config as $key => $value) {
            if (!in_array($key, $settableKeys, true)) {
                $h = DB::h(...); // SECURITY: config keys come from the caller, encode before they can reach page output
                throw new InvalidArgumentException("Unknown configuration key: `{$h($key)}`");
            }
            $this->$key = $value;
        }
        if ($this->tablePrefix !== '') {
            isset(DB::$safeIdentifiers[$this->tablePrefix]) || DB::assertIdentifier($this->tablePrefix, 'tablePrefix');
        }

        // Connect
        $this->connect();
    }

    /**
     * Connect to the database using the configured settings.
     *
     * @throws RuntimeException If connection fails or version requirements not met
     */
    public function connect(): void
    {
        // Throw if already connected
        if ($this->isConnected()) {
            throw new RuntimeException("Already connected. To reconnect, call disconnect() first.");
        }

        // A failed connect leaves nothing behind, so isConnected() reports false and connect() can be called again
        try {
            $this->openConnection();
        } catch (Throwable $e) {
            $this->disconnect();
            throw $e;
        }
    }

    /**
     * Open the mysqli connection, check the server, and set session variables. connect() runs this.
     *
     * @throws RuntimeException If connection fails or version requirements not met
     */
    private function openConnection(): void
    {
        // Create a new mysqli instance
        $this->mysqli = self::$mysqliWrapperFactory
            ? (self::$mysqliWrapperFactory)($this->queryLogger)
            : new MysqliWrapper(queryLogger: $this->queryLogger);
        $this->mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, $this->connectTimeout);
        $this->mysqli->options(MYSQLI_OPT_READ_TIMEOUT, $this->readTimeout);
        // PHP side and server side, with no query: PHP uses this charset for real_escape_string(), and asks the
        // server for it in the login step. Without it, PHP starts on whatever charset the server announces
        $this->mysqli->options(MYSQLI_SET_CHARSET_NAME, 'utf8mb4');

        // Pass encryption key callback to MysqliWrapper for automatic @ek session variable setup
        if ($this->hasEncryptionKey) {
            $this->mysqli->setEncryptionKeyCallback(fn() => $this->secret('encryptionKey'));
        }

        $flags = $this->requireSSL ? MYSQLI_CLIENT_SSL : 0;

        // Attempt to connect
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);  // ensure exceptions are thrown (default for PHP 8.1+)

            try {
                $this->mysqli->real_connect($this->secret('hostname'), $this->secret('username'), $this->secret('password'), $this->secret('database'), null, null, $flags);
            } catch (mysqli_sql_exception $e) {
                // if database doesn't exist and auto-create enabled, try again and create database
                $database = $this->secret('database');
                if ($this->databaseAutoCreate && $e->getCode() === 1049) {
                    isset(DB::$safeIdentifiers[$database]) || DB::assertIdentifier($database, 'database name');
                    // CHARACTER SET utf8mb4: without it, MySQL 5.7 creates a latin1 database.
                    // No COLLATE on purpose: each server uses its default utf8mb4 collation,
                    // same as our CREATE TABLE statements, so every table in the database gets
                    // the same collation however it was created
                    $dbCreateQuery = "CREATE DATABASE `$database` CHARACTER SET utf8mb4";
                    $this->mysqli->real_connect($this->secret('hostname'), $this->secret('username'), $this->secret('password'), null, null, null, $flags);
                    try {
                        $this->mysqli->query($dbCreateQuery);
                        $this->mysqli->select_db($database);
                    } catch (mysqli_sql_exception $createErr) {
                        $h = DB::h(...); // SECURITY: database name and server message aren't safe by construction, encode before they can reach page output
                        throw new RuntimeException("Couldn't create/select database `{$h($database)}`:{$h($createErr->getMessage())}", $createErr->getCode(), $createErr);
                    }
                } else {
                    throw $e;
                }
            }
        } catch (Throwable $e) {
            $errorCode    = $this->mysqli->connect_errno;
            $baseErrorMsg = "MySQL Error($errorCode)";
            $errorDetail  = $e->getMessage() ?: $this->mysqli->connect_error;

            // Detect WSL + Unix socket failure
            $isWslSocketError = isset($_SERVER['WSL_DISTRO_NAME']) && $errorCode === 2002 && preg_match('/No such file/i', $errorDetail) && preg_match('/^(p:)?localhost\z/i', (string)$this->secret('hostname'));

            $h        = DB::h(...); // SECURITY: server messages echo hostnames and other config, encode before they can reach page output
            $errorMsg = match (true) {
                $isWslSocketError                        => "'localhost' uses Unix sockets. To connect to Windows MySQL from WSL, use '127.0.0.1' or 'localhost:3306' with WSL mirrored networking.\n$baseErrorMsg: {$h($errorDetail)}",
                $errorCode === 2002                      => "Couldn't connect to server, check database server is running and connection settings are correct.\n$baseErrorMsg: {$h($errorDetail)}",
                $errorCode === 2006 && $this->requireSSL => "Try disabling 'requireSSL' in database configuration.\n$baseErrorMsg: {$h($errorDetail)}",
                default                                  => "$baseErrorMsg: {$h($errorDetail)}",
            };
            throw new RuntimeException($errorMsg);
        }

        // PHP side: return ints and floats as PHP ints and floats, not strings. This sends nothing.
        // Set after connecting, because of pooled connections (p: hostname):
        //   - still open: mysqli reuses it, and it keeps the options it was opened with
        //   - closed while idle (wait_timeout, server restart, KILL): mysqli opens a new one with none of the
        //     options set before connecting, and later requests reuse that one
        // TODO-PHP82: Remove the defined() check; from PHP 8.2 mysqli always builds with mysqlnd, so the constant always exists
        if (defined('MYSQLI_OPT_INT_AND_FLOAT_NATIVE')) {
            $this->mysqli->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1);
        }

        $this->server = new Server($this->mysqli);
        $this->table  = new TableInfo($this);

        // PHP side: fresh connects are already utf8mb4 (option above), so this sends nothing.
        // A pooled connection (p: hostname) can come back on another charset. set_charset()
        // switches both sides; SET NAMES in a query only switches the server
        if ($this->mysqli->character_set_name() !== 'utf8mb4') { // reads a PHP-side value, no query sent
            $this->mysqli->set_charset('utf8mb4');
        }

        // Check mysql version
        if ($this->versionRequired) {
            $currentVersion = $this->server->version();
            if (version_compare($this->versionRequired, $currentVersion, '>')) {
                $h     = DB::h(...); // SECURITY: versionRequired comes from caller config, encode before it can reach page output
                $error = "This program requires MySQL v{$h($this->versionRequired)}+ or compatible. This server has {$this->server->vendorName()} v$currentVersion installed.\n";
                $error .= "Please ask your server administrator to upgrade.\n";
                throw new RuntimeException($error);
            }
        }

        // Server side: charset, time zone and sql_mode in one statement.
        // NAMES is needed even though login asked for utf8mb4:
        //   - The server may not be on utf8mb4 after login (skip-character-set-client-handshake, init_connect)
        //   - MySQL/Percona 8.0+: login asks for utf8mb4_general_ci by number. NAMES sends only the charset name,
        //     so the server uses its own default collation for utf8mb4 (utf8mb4_0900_ai_ci unless its config says otherwise)
        // NAMES also replaces a connection collation that the server's config set at login
        // NAMES in a query is safe here because the PHP side is already utf8mb4
        // Server-by-server results: docs/internal/connect-charset-matrix.md
        $sql  = "SET NAMES utf8mb4";
        $sql .= $this->usePhpTimezone ? ", time_zone = '" . DB::phpTimezoneForMysql() . "'" : '';
        $sql .= $this->sqlMode ? ", sql_mode = '$this->sqlMode'" : '';
        $this->mysqli->real_query($sql);

        // Value escaping, the LIKE helpers, and placeholders in -- comments all need backslash escapes.
        // The client tracks NO_BACKSLASH_ESCAPES from the server's replies, so escaping a newline shows it without a query
        if ($this->mysqli->real_escape_string("\n") === "\n") {
            throw new RuntimeException("NO_BACKSLASH_ESCAPES is on for this connection, and ZenDB escapes values with backslashes. Remove it from sqlMode, or from the server's global sql_mode if sqlMode is ''.");
        }
    }

    /**
     * Check if database connection was made and optionally check if it's still active.
     *
     * @param bool $ping Whether to ping the server to check for active connection
     * @return bool True if connected (and responsive if $ping is true)
     */
    public function isConnected(bool $ping = false): bool
    {
        if (!$this->mysqli) {
            return false;
        }
        if (!$ping) {
            return true;
        }

        // stat() returns false when the server is gone, and throws Error when the handle
        // was closed directly (DB::$mysqli->close()); either way it's not connected
        try {
            return @$this->mysqli->stat() !== false;  // @ hides "Packets out of order", which PHP prints on a connection the server closed for wait_timeout
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Disconnect from the database.
     *
     * @throws RuntimeException Inside transaction(), because MySQL would roll the transaction back
     * @throws RuntimeException Until releaseLock() is called for each lock this connection took with getLock(), because a new connection wouldn't hold it
     */
    public function disconnect(): void
    {
        if ($this->mysqli?->inTransaction) {
            throw new RuntimeException("disconnect(): can't disconnect inside transaction(), MySQL would roll the transaction back. Disconnect after transaction() returns.");
        }

        if ($this->mysqli?->heldLocks) {
            $h    = DB::h(...); // SECURITY: lock names come from the caller, encode before they can reach page output
            $name = $this->mysqli->heldLocks[array_key_first($this->mysqli->heldLocks)]['name'];
            throw new RuntimeException("disconnect(): cannot disconnect until releaseLock() is called for lock `{$h($name)}`, a new connection wouldn't hold it. Call it on the `Connection` that took the lock.");
        }

        if ($this->mysqli !== null) {
            try {
                $this->mysqli->close();
            } catch (Throwable) {
                // already closed directly (DB::$mysqli->close()), so there's nothing left to release
            }
            $this->mysqli = null;
        }
        $this->server = null;
        $this->table  = null;

        // Reset the one-per-connection decrypt warning on reconnect. The column-type caches
        // were dropped with the wrapper, so a reconnect looks up column types again in case
        // the schema changed
        $this->decryptWarned = false;
    }

    /**
     * Clone this connection with optional config overrides.
     * The clone shares the mysqli connection but has its own settings.
     *
     *     $db->clone()                             // Clone with same settings
     *     $db->clone(['useSmartStrings' => false]) // Clone with overrides
     *
     * @param array{
     *     tablePrefix?:     string,    // Prefix for table names
     *     useSmartJoins?:   bool,      // Add `table.column` keys to JOIN results, first-wins on duplicate columns
     *     useSmartStrings?: bool,      // Wrap values in SmartString objects
     * } $config Configuration overrides
     * @return self New Connection instance sharing this connection
     */
    public function clone(array $config = []): self
    {
        // Only these settings are meaningful on a clone (other settings are connect-time only)
        $allowedKeys = ['tablePrefix', 'useSmartJoins', 'useSmartStrings'];
        $invalidKeys = array_diff(array_keys($config), $allowedKeys);
        if ($invalidKeys) {
            $h = DB::h(...); // SECURITY: config keys come from the caller, encode before they can reach page output
            throw new InvalidArgumentException("clone() only supports: " . implode(', ', $allowedKeys) . ". Got: {$h(implode(', ', $invalidKeys))}");
        }

        $clone = clone $this;   // the copied $vaultKey shares this connection's credential vault entry

        foreach ($config as $key => $value) {
            $clone->$key = $value;
        }
        if ($clone->tablePrefix !== '') {
            isset(DB::$safeIdentifiers[$clone->tablePrefix]) || DB::assertIdentifier($clone->tablePrefix, 'tablePrefix');
        }

        return $clone;
    }

    //endregion
    //region Query Methods

    /**
     * Execute a raw SQL query and return results.
     * Encrypted columns (MEDIUMBLOB) are automatically decrypted on read. For INSERT/UPDATE
     * queries, use DB::encryptValue() to encrypt values manually (DB::insert/update do this
     * automatically).
     *
     * @param string $sqlTemplate
     * @param mixed  ...$params Parameters to bind
     * @return SmartArrayBase Result set
     * @throws InvalidArgumentException
     */
    public function query(string $sqlTemplate, ...$params): SmartArrayBase
    {
        $this->mysqli->lastQuery = $sqlTemplate;

        // Validate
        $this->assertSafeTemplate($sqlTemplate);
        $this->clearEncryptedColumnsCacheOnDdl($sqlTemplate);

        // Bind params and build SQL
        $this->paramValues = $this->parseParams($params);
        $sql               = $this->replacePlaceholders($sqlTemplate);

        // Execute
        $result = $this->mysqli->query($sql);
        $rows   = $this->fetchMappedRows($result, sqlTemplate: $sqlTemplate);

        return $this->toSmartArray($rows, $sql);
    }

    /**
     * Execute a raw SQL query and return the first row.
     * Encrypted columns (MEDIUMBLOB) are automatically decrypted on read. For INSERT/UPDATE
     * queries, use DB::encryptValue() to encrypt values manually (DB::insert/update do this
     * automatically).
     *
     *     $row = DB::queryOne("SELECT name, email FROM ::users WHERE num = ?", 5);
     *     echo "$row->name - $row->email";
     *
     *     $row = DB::queryOne("SELECT MAX(price) AS max_price FROM ::products");
     *     echo $row->max_price;
     *
     * @param string $sqlTemplate SQL statement with placeholders
     * @param mixed  ...$params   Parameters to bind
     * @return SmartArrayBase First row, or an empty result object when no row matches
     * @throws InvalidArgumentException
     */
    public function queryOne(string $sqlTemplate, ...$params): SmartArrayBase
    {
        $this->mysqli->lastQuery = $sqlTemplate;  // set for validation errors; overwritten with the LIMIT-appended template below

        // Validate the template as the caller wrote it; the digit in the appended
        // "LIMIT 1" would make assertSafeTemplate() skip its fast path
        $this->rejectLimitAndOffset($sqlTemplate);
        $this->rejectPreLimitConflicts($sqlTemplate);
        $this->assertSafeTemplate($sqlTemplate);

        $supportsLimit = preg_match('/^\s*(SELECT|WITH)\b/i', $sqlTemplate);
        $sqlTemplate   .= $supportsLimit ? ' LIMIT 1' : '';

        // query() body with a single-row tail: toSmartArrayRow() returns the first row
        // directly (an empty collection when no row matches), skipping the result-set
        // first() and asHtml()/asRaw() steps
        $this->mysqli->lastQuery = $sqlTemplate;
        $this->clearEncryptedColumnsCacheOnDdl($sqlTemplate);
        $this->paramValues = $this->parseParams($params);
        $sql               = $this->replacePlaceholders($sqlTemplate);
        $result            = $this->mysqli->query($sql);
        $rows              = $this->fetchMappedRows($result, sqlTemplate: $sqlTemplate);

        return $this->toSmartArrayRow($rows, $sql);
    }

    /**
     * Select rows from a table.
     * Encrypted columns (MEDIUMBLOB) are automatically decrypted when `encryptionKey` is set.
     *
     * @param string                  $baseTable Table name (without prefix)
     * @param int|array|string|RawSql $whereEtc  WHERE and other clauses (ORDER BY, LIMIT, etc.)
     * @param mixed                   ...$params Parameters to bind
     * @return SmartArrayBase Result set
     * @throws InvalidArgumentException
     */
    public function select(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): SmartArrayBase
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "SELECT * FROM `$fullTable` [WHERE ...]";

        // Validate
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');

        // Bind params and build SQL
        $this->paramValues = $this->parseParams($params);
        $sql               = "SELECT * FROM `$fullTable` {$this->whereFromArgs($whereEtc)}";

        // Execute
        $result = $this->mysqli->query($sql);
        $rows   = $this->fetchMappedRows($result, singleTable: true, fullTable: $fullTable);

        return $this->toSmartArray($rows, $sql, $baseTable);
    }

    /**
     * Select a single row from a table. Always sends LIMIT 1 to MySQL.
     * Encrypted columns (MEDIUMBLOB) are automatically decrypted when `encryptionKey` is set.
     *
     *     $user = DB::selectOne('users', ['num' => 5]);
     *     echo "$user->name - $user->email";
     *
     *     $user = DB::selectOne('users', "status = ?", 'Active');
     *
     * @param string                  $baseTable Table name (without prefix)
     * @param int|array|string|RawSql $whereEtc  WHERE and other clauses
     * @param mixed                   ...$params Parameters to bind
     * @return SmartArrayBase Single row, or an empty result object when no row matches
     * @throws InvalidArgumentException
     */
    public function selectOne(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): SmartArrayBase
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "SELECT * FROM `$fullTable` [WHERE ...] LIMIT 1";

        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $this->rejectLimitAndOffset($whereEtc);
        $this->rejectPreLimitConflicts($whereEtc);

        $this->paramValues = $this->parseParams($params);
        $sql               = "SELECT * FROM `$fullTable` {$this->whereFromArgs($whereEtc)} LIMIT 1";

        $result = $this->mysqli->query($sql);
        $rows   = $this->fetchMappedRows($result, singleTable: true, fullTable: $fullTable);

        // toSmartArrayRow() returns the first row directly (an empty collection when no
        // row matches), skipping the result-set first() and asHtml()/asRaw() steps
        return $this->toSmartArrayRow($rows, $sql, $baseTable);
    }

    /**
     * Insert a row into a table.
     * Encrypted columns (MEDIUMBLOB) are automatically encrypted when `encryptionKey` is set.
     *
     * @param string $baseTable Table name (without prefix)
     * @param array  $values    Column => value pairs
     * @return int Insert ID
     * @throws InvalidArgumentException
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function insert(string $baseTable, #[\SensitiveParameter] array $values): int
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "INSERT INTO `$fullTable` [SET ...]";

        // Validate
        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');

        // Build SQL
        $this->encryptRow($fullTable, $values);
        $setClause = $this->buildSetClause($values);
        $sql       = "INSERT INTO `$fullTable` $setClause";

        // Execute
        $this->mysqli->query($sql);

        return $this->mysqli->insert_id;
    }

    /**
     * Update rows in a table.
     * Encrypted columns (MEDIUMBLOB) are automatically encrypted when `encryptionKey` is set.
     *
     * @param string                  $baseTable Table name (without prefix)
     * @param array                   $values    Column => value pairs to update
     * @param int|array|string|RawSql $whereEtc  WHERE condition (required), may include ORDER BY, LIMIT
     * @param mixed                   ...$params Parameters to bind
     * @return int Number of affected rows
     * @throws InvalidArgumentException
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function update(string $baseTable, #[\SensitiveParameter] array $values, int|array|string|RawSql $whereEtc, ...$params): int
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "UPDATE `$fullTable` [SET ...] [WHERE ...]";

        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $this->rejectEmptyWhere($whereEtc, 'UPDATE');

        // Detect likely reversed arguments: SET ['num' => 5] is almost always a mistake
        if (count($values) === 1 && in_array(array_key_first($values), ['num', 'id', 'ID'], true)) {
            throw new InvalidArgumentException("Suspicious SET clause: only updating `" . array_key_first($values) . "`. Did you reverse the arguments? Signature is: update(\$table, \$values, \$whereEtc)");
        }

        $this->encryptRow($fullTable, $values);

        $setClause               = $this->buildSetClause($values);
        $this->mysqli->lastQuery = str_replace('[SET ...]', $setClause, $this->mysqli->lastQuery);  // Replace [SET ...] in lastQuery with the resolved SET so parseParams / whereFromArgs errors below report real context
        $this->paramValues       = $this->parseParams($params);
        $sql                     = "UPDATE `$fullTable` $setClause {$this->whereFromArgs($whereEtc)}";

        $this->mysqli->query($sql);

        return $this->mysqli->affected_rows;
    }

    /**
     * Delete rows from a table.
     *
     * @param string                  $baseTable Table name (without prefix)
     * @param int|array|string|RawSql $whereEtc  WHERE condition (required), may include ORDER BY, LIMIT
     * @param mixed                   ...$params Parameters to bind
     * @return int Number of affected rows
     * @throws InvalidArgumentException
     */
    public function delete(string $baseTable, int|array|string|RawSql $whereEtc, ...$params): int
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "DELETE FROM `$fullTable` [WHERE ...]";

        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $this->rejectEmptyWhere($whereEtc, 'DELETE');

        $this->paramValues = $this->parseParams($params);
        $sql               = "DELETE FROM `$fullTable` {$this->whereFromArgs($whereEtc)}";

        $this->mysqli->query($sql);

        return $this->mysqli->affected_rows;
    }

    /**
     * Count rows in a table.
     *
     *     $total = DB::count('users');
     *     $total = DB::count('users', ['status' => 'active']);
     *
     *     // Existence check (0 is falsy, any count is truthy)
     *     if (DB::count('users', ['email' => $email])) { ... }
     *
     *     // For large unindexed result sets, queryOne() is faster because
     *     // COUNT(*) scans all matching rows while this stops at the first:
     *     if (DB::queryOne("SELECT id FROM ::users WHERE status = ?", 'active')->isNotEmpty()) { ... }
     *
     * @param string                  $baseTable Table name (without prefix)
     * @param int|array|string|RawSql $whereEtc  WHERE and other clauses (but not LIMIT/OFFSET)
     * @param mixed                   ...$params Parameters to bind
     * @return int Row count
     * @throws InvalidArgumentException
     */
    public function count(string $baseTable, int|array|string|RawSql $whereEtc = [], ...$params): int
    {
        $fullTable               = $this->tablePrefix . $baseTable;
        $this->mysqli->lastQuery = "SELECT COUNT(*) FROM `$fullTable` [WHERE ...]";

        isset(DB::$safeIdentifiers[$baseTable]) || DB::assertIdentifier($baseTable, 'table name');
        $this->rejectLimitAndOffset($whereEtc);             // LIMIT or OFFSET typed in the WHERE

        $this->paramValues = $this->parseParams($params);
        $sql               = "SELECT COUNT(*) FROM `$fullTable` {$this->whereFromArgs($whereEtc)}";

        $result = $this->mysqli->query($sql);
        $row    = $result->fetch_row();
        $result->free();

        if ($row === null) {
            $this->rejectLimitAndOffset(new RawSql($sql));  // LIMIT or OFFSET passed in as a value, e.g. DB::pagingSql()
            return 0;                                       // GROUP BY or HAVING left no row
        }

        return (int)$row[0];
    }

    /**
     * Run a group of queries together, guaranteeing all changes are applied, or none are.
     * Exceptions trigger an explicit ROLLBACK. For die/exit/timeout, MySQL automatically
     * rolls back uncommitted transactions when the connection closes.
     * This ensures you never end up with partial data.
     *
     *     // Group related writes so they all succeed or all fail
     *     $orderId = DB::transaction(function() {
     *         DB::insert('orders', ['customer_id' => 42]);
     *         $orderId = DB::$mysqli->insert_id;
     *         DB::insert('order_items', ['order_id' => $orderId, 'product_id' => 7]);
     *         return $orderId;
     *     });
     *
     * ***IMPORTANT:*** In addition to preventing partial writes, you must also *lock rows*
     * to prevent race conditions where other connections change your data between your read
     * and write.
     *
     * SELECT ... FOR UPDATE, INSERT, UPDATE, and DELETE lock affected rows from the moment
     * they run until the transaction commits or rolls back. Locked rows can still be read by
     * plain SELECTs, but any locking operation from other connections (SELECT ... FOR UPDATE,
     * INSERT, UPDATE, DELETE) will wait until your transaction completes.
     *
     * Use SELECT ... FOR UPDATE to lock rows you don't want changed while your transaction
     * is running.
     *
     *     // WRONG - two requests can both read qty=1, both sell the last item
     *     DB::transaction(function() use ($productId, $customerId) {
     *         $qty = DB::queryOne("SELECT qty FROM ::products WHERE id = ?", $productId)->qty->value();
     *         if ($qty < 1) { throw new RuntimeException("Out of stock"); }
     *         DB::update('products', ['qty' => $qty - 1], ['id' => $productId]);
     *         DB::insert('orders', ['customer_id' => $customerId, 'product_id' => $productId]);
     *     });
     *
     *     // RIGHT - FOR UPDATE locks the row, second request waits and reads updated qty
     *     DB::transaction(function() use ($productId, $customerId) {
     *         $qty = DB::query("SELECT qty FROM ::products WHERE id = ? FOR UPDATE", $productId)->first()->qty->value();
     *         if ($qty < 1) { throw new RuntimeException("Out of stock"); }
     *         DB::update('products', ['qty' => $qty - 1], ['id' => $productId]);
     *         DB::insert('orders', ['customer_id' => $customerId, 'product_id' => $productId]);
     *     });
     *
     *     // TIP - single queries are already atomic, no transaction needed
     *     DB::update('counters', ['views' => DB::rawSql('views + 1')], ['id' => $pageId]);
     *
     * ***WARNING:*** Only use DML (SELECT, INSERT, UPDATE, DELETE) inside transactions.
     * When MySQL encounters a DDL statement (CREATE, ALTER, DROP, TRUNCATE, etc.),
     * it commits all pending work, executes the DDL, and ends the transaction.
     * Everything after runs in autocommit mode - each query committed on its own,
     * with no ROLLBACK possible.
     *
     * TRUNCATE is the common trap - it looks like DELETE, but it's DDL:
     *
     *     // WRONG - TRUNCATE is DDL, ends the transaction
     *     DB::transaction(function() {
     *         DB::insert('cache', [...]);                // queued in the transaction
     *         DB::query("TRUNCATE TABLE ::cache");       // commits the INSERT, truncates, transaction is OVER
     *         DB::insert('cache', [...]);                // auto-committed immediately, on its own
     *         DB::insert('cache', [...]);                // if this fails, everything above is permanent
     *     });
     *
     *     // RIGHT - DELETE is DML, fully transactional
     *     DB::transaction(function() {
     *         DB::query("DELETE FROM ::cache");           // can be rolled back
     *         DB::insert('cache', [...]);
     *         DB::insert('cache', [...]);
     *     });
     *
     * @param callable $fn A function with the operations to execute within the transaction
     * @return mixed The return value of the callable
     * @throws RuntimeException If called while already in a transaction
     * @throws Throwable Re-throws any exception after rolling back
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->mysqli->inTransaction) {
            throw new RuntimeException("transaction() cannot be nested - already in a transaction");
        }

        $this->mysqli->query("START TRANSACTION");
        $this->mysqli->inTransaction = true;
        try {
            $result = $fn();
            $this->mysqli->query("COMMIT");
            return $result;
        } catch (Throwable $e) {
            try {
                $this->mysqli->query("ROLLBACK");
            } catch (Throwable) {
                // ROLLBACK only fails when the connection is gone, and MySQL rolls back
                // an open transaction on disconnect; the closure's exception is the real cause
            }
            throw $e;
        } finally {
            $this->mysqli->inTransaction = false;
        }
    }

    //endregion
    //region Named Locks

    /**
     * Take a MySQL named lock, so only one connection at a time runs the code between
     * getLock() and releaseLock(). When that code fits in one function, use withLock(),
     * which releases the lock for you.
     *
     * The name is specific to the database and `tablePrefix`: two installs on one MySQL
     * server don't share a lock, and two web servers on one database do. Upper and lower
     * case are the same name for the letters A to Z. A name taken twice on one connection
     * needs two releases.
     *
     * The lock belongs to this connection. disconnect() throws while you hold one, because a
     * new connection wouldn't have it. A lock still held when the request ends is released then.
     *
     *     if (!DB::getLock('import')) {
     *         return;  // another copy is running
     *     }
     *     try {
     *         importProducts();
     *     } finally {
     *         DB::releaseLock('import');
     *     }
     *
     *     DB::getLock('import', 5);  // wait up to 5 seconds for the other copy to finish
     *
     * @param string $name        Lock name, e.g. 'import' or __FUNCTION__
     * @param int    $waitSeconds How long to wait when another connection holds the lock (default 0, don't wait)
     * @return bool True when this connection now holds the lock, false when another connection holds it
     * @throws InvalidArgumentException For an empty $name or a closure's name, a negative $waitSeconds, or a wait of `readTimeout` or longer
     * @throws RuntimeException When the server can't take the lock
     */
    public function getLock(string $name, int $waitSeconds = 0): bool
    {
        if ($waitSeconds < 0) {
            throw new InvalidArgumentException("\$waitSeconds can't be negative, got $waitSeconds");
        }
        if ($this->readTimeout > 0 && $waitSeconds >= $this->readTimeout) {
            throw new InvalidArgumentException("Can't wait $waitSeconds seconds for a lock: `readTimeout` is $this->readTimeout seconds and ends the connection first. Wait less, or raise `readTimeout` when connecting.");
        }

        $mysqli   = $this->mysqli;
        $lockName = $this->lockName($name);
        $result   = $mysqli->query("SELECT GET_LOCK('" . $mysqli->real_escape_string($lockName) . "', $waitSeconds)");
        $isLocked = $result->fetch_row()[0];  // 1 = this connection holds it, 0 = another connection does, NULL = the server couldn't take it
        $result->free();

        if ($isLocked === null) {
            $h = DB::h(...); // SECURITY: lock names come from the caller, encode before they can reach page output
            throw new RuntimeException("getLock(): GET_LOCK() returned NULL for lock `{$h($name)}`. MySQL returns NULL when it runs out of memory or the query is killed.");
        }
        if (!$isLocked) {
            return false;
        }

        $mysqli->heldLocks[$lockName] ??= ['name' => $name, 'count' => 0];
        $mysqli->heldLocks[$lockName]['count']++;
        $mysqli->releaseHeldLocksAtShutdown();

        return true;
    }

    /**
     * Release a named lock taken with getLock().
     *
     *     DB::releaseLock('import');
     *
     * @param string $name The name passed to getLock()
     * @return bool True when the lock was released, false when this connection didn't hold it or is gone
     * @throws InvalidArgumentException For an empty $name or a closure's name
     * @throws mysqli_sql_exception When the release fails on an open connection, e.g. "Commands out of sync" while a result is still unread; the lock stays held
     */
    public function releaseLock(string $name): bool
    {
        $mysqli   = $this->mysqli;
        $lockName = $this->lockName($name);

        try {
            $result     = @$mysqli->query("SELECT RELEASE_LOCK('" . $mysqli->real_escape_string($lockName) . "')");  // @ hides "Packets out of order", which PHP prints before it throws on a connection the server closed for wait_timeout
            $isReleased = (bool)$result->fetch_row()[0];  // 1 = released, 0 = another connection holds it, NULL = nobody does
            $result->free();
        } catch (Throwable $e) {
            $isOutOfSync = $e->getCode() === 2014;  // "Commands out of sync": the connection is open with a result still unread, and no query can check it
            if ($isOutOfSync || $this->isConnected(true)) {
                throw $e;  // the connection is open and still holds the lock
            }
            $isReleased = false;  // the connection is closed or gone, and the server frees a connection's locks when it ends
        }

        $takesLeft = ($mysqli->heldLocks[$lockName]['count'] ?? 0) - 1;
        if ($isReleased && $takesLeft > 0) {
            $mysqli->heldLocks[$lockName]['count'] = $takesLeft;
        } else {
            unset($mysqli->heldLocks[$lockName]);
        }

        return $isReleased;
    }

    /**
     * Run $fn while holding a MySQL named lock, so two copies of the same job never run at
     * the same time. When another connection holds the lock, $fn is not called and withLock()
     * returns false. The lock is released when $fn returns or throws.
     *
     * `$waitSeconds` is how long to wait for the lock. It is not a limit on how long $fn runs.
     *
     * The lock belongs to this connection. disconnect() throws while you hold one, because a
     * new connection wouldn't have it.
     *
     *     // Skip this run when the last one is still going
     *     $ran = DB::withLock('send_queued_emails', function () {
     *         sendQueuedEmails();
     *     });
     *     if (!$ran) {
     *         echo "Skipped, still running from last time";
     *     }
     *
     *     // Wait up to 5 seconds for the other copy to finish
     *     if (!DB::withLock(__FUNCTION__, fn() => rebuildSearchIndex(), 5)) {
     *         throw new RuntimeException("Timed out waiting for the search index lock");
     *     }
     *
     *     // The return value can be dropped when a skipped run needs nothing done
     *     DB::withLock('clear_expired_sessions', fn() => DB::delete('sessions', "expiresAt < NOW()"));
     *
     * @param string   $name        Lock name, e.g. 'import' or __FUNCTION__; getLock() explains how names are compared
     * @param callable $fn          The work to run while holding the lock; its return value is dropped
     * @param int      $waitSeconds How long to wait when another connection holds the lock (default 0, don't wait)
     * @return bool True when $fn ran, false when another connection holds the lock and $fn was not called
     * @throws InvalidArgumentException For an empty $name or a closure's name, a negative $waitSeconds, or a wait of `readTimeout` or longer
     * @throws RuntimeException When the server can't take the lock, or the lock was no longer held after $fn returned
     * @throws mysqli_sql_exception When the lock can't be released on an open connection, as for releaseLock()
     * @throws Throwable Re-throws any exception from $fn after releasing the lock
     */
    public function withLock(string $name, callable $fn, int $waitSeconds = 0): bool
    {
        if (!$this->getLock($name, $waitSeconds)) {
            return false;
        }

        try {
            $fn();
        } finally {
            $wasStillHeld = $this->releaseLock($name);  // throws only when the release fails on an open connection; an exception from $fn is then its previous
        }

        if (!$wasStillHeld) {
            $h = DB::h(...); // SECURITY: lock names come from the caller, encode before they can reach page output
            throw new RuntimeException("withLock(): lock `{$h($name)}` was no longer held when the callback finished, so another copy may have run at the same time");
        }

        return true;
    }

    /**
     * The name sent to the server for a lock: "database.tablePrefix.name" with A-Z in
     * lowercase, e.g. "acme_live.cms_.import". Lowercase because MySQL ignores case in lock
     * names and MariaDB doesn't.
     *
     * MySQL refuses a name over 64 characters, so a name over 64 bytes is sent as its first
     * 47 bytes (without any non-ASCII bytes at their end), "~", and 16 hex characters from
     * the md5 of the whole name:
     *
     *     interactivetools_production_cms.cms_.nlb_mailer_queueScheduledMessages  →  interactivetools_production_cms.cms_.nlb_mailer~e370ad136b1587b0
     *
     * A name with "{closure" in it is refused. That is what __FUNCTION__ and __METHOD__ return
     * inside a closure or arrow function:
     *
     *     {closure}                        // PHP 8.3 and older; the same for every closure, so unrelated code would share one lock
     *     {closure:sendQueuedEmails():6}   // PHP 8.4+; the line number changes when a line is added above the closure
     *     {closure:/var/www/cron.php:3}    // PHP 8.4+ outside a function; the path is different on each web server
     *
     * @throws InvalidArgumentException For an empty $name or a closure's name
     */
    private function lockName(string $name): string
    {
        if ($name === '') {
            throw new InvalidArgumentException("Lock name can't be empty");
        }
        if (str_contains($name, '{closure')) {
            $h = DB::h(...); // SECURITY: lock names come from the caller, encode before they can reach page output
            throw new InvalidArgumentException("Lock name `{$h($name)}`: closure names aren't supported, pass a name of your own.");
        }

        // TODO-PHP82: use strtolower(); before 8.2 it follows setlocale(), so two PHP processes could send different names for one lock
        $lockName = strtr("{$this->secret('database')}.$this->tablePrefix.$name", 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        if (strlen($lockName) > 64) {
            $lockName = rtrim(substr($lockName, 0, 47), "\x80..\xFF") . '~' . substr(md5($lockName), 0, 16);  // rtrim() removes non-ASCII bytes from the end, so the cut never leaves part of a UTF-8 character
        }

        return $lockName;
    }

    //endregion
    //region Table Helpers

    /**
     * Extracts base table name by removing table prefix.
     *
     * Without checkDb, blindly strips the prefix if present:
     *
     *     // prefix = "test_"
     *     DB::getBaseTable('test_users');         // 'users'
     *     DB::getBaseTable('users');              // 'users' (no prefix found)
     *     DB::getBaseTable('test_cities');        // 'cities'
     *
     * With checkDb, checks the database when the input starts with the prefix.
     * This handles base names that themselves start with the prefix string.
     * For example, if the base name IS "test_cities", its full name would be
     * "test_test_cities". So checkDb checks: does test_test_cities exist?
     *
     *     // prefix = "test_", table "test_test_cities" exists in database
     *     DB::getBaseTable('test_cities', checkDb: true);      // 'test_cities' (test_test_cities exists, so it's a base name)
     *     DB::getBaseTable('test_users', checkDb: true);       // 'users' (test_test_users doesn't exist, so it was prefixed)
     *     DB::getBaseTable('test_nonexistent', checkDb: true); // 'nonexistent' (not found, strips prefix)
     *
     * @param string $table   Table name with or without prefix
     * @param bool   $checkDb When input starts with the prefix, query the database to check
     *                        if prefixing it AGAIN yields a real table; if so, keep the input as-is
     * @return string Base table name without prefix
     * @throws InvalidArgumentException With checkDb, for a prefixed name carrying characters outside a-z, A-Z, 0-9, _, -
     */
    public function getBaseTable(string $table, bool $checkDb = false): string
    {
        if (str_starts_with($table, $this->tablePrefix)) {
            /* If prefixing the input again matches a real table (e.g. "test_test_cities"),
               the input is actually a base name */
            if ($checkDb && $this->table->exists($table)) {
                return $table;
            }
            return substr($table, strlen($this->tablePrefix));
        }

        return $table;
    }

    /**
     * Returns the full table name with the current table prefix.
     *
     * Without checkDb, assumes any input starting with the prefix is already full:
     *
     *     // prefix = "test_"
     *     DB::getFullTable('users');              // 'test_users'
     *     DB::getFullTable('test_users');         // 'test_users' (already starts with prefix)
     *     DB::getFullTable('test_cities');        // 'test_cities' (assumed already prefixed)
     *
     * With checkDb, checks the database when the input starts with the prefix.
     * This handles base names that themselves start with the prefix string.
     * For example, "test_cities" could be a full name (table exists) or a base
     * name that needs prefixing to "test_test_cities".
     *
     *     // prefix = "test_", table "test_verify_full" exists in database
     *     DB::getFullTable('test_verify_full', checkDb: true);  // 'test_verify_full' (exists in DB, already full)
     *     DB::getFullTable('test_nonexistent', checkDb: true);  // 'test_test_nonexistent' (not found, must be base name)
     *     DB::getFullTable('users', checkDb: true);             // 'test_users' (no ambiguity, just prefixes)
     *
     * @param string $table   Table name (base or full)
     * @param bool   $checkDb When input starts with the prefix, query the database to check
     *                        if it exists as-is; if not, treat it as a base name and add prefix
     * @return string Full table name with prefix
     * @throws InvalidArgumentException With checkDb, for a prefixed name carrying characters outside a-z, A-Z, 0-9, _, -
     */
    public function getFullTable(string $table, bool $checkDb = false): string
    {
        if (!str_starts_with($table, $this->tablePrefix)) {
            return $this->tablePrefix . $table;
        }

        /* If the input doesn't match a real table as-is, it's a base name that happens
           to start with the prefix string - prefix it */
        if ($checkDb && !$this->table->existsFull($table)) {
            return $this->tablePrefix . $table;
        }

        return $table;
    }

    //endregion
    //region SQL Generation

    /**
     * Creates a MySQL LIKE pattern for "column contains value" searches.
     *
     * @param string|int|float|null|SmartString $input Value to search for
     * @return RawSql Escaped LIKE pattern '%value%'; wildcards in the value match literally
     */
    public function likeContains(string|int|float|null|SmartString $input): RawSql
    {
        return new RawSql("'%" . $this->escape($input, true) . "%'");
    }

    /**
     * Creates a MySQL LIKE pattern for matching values in tab-delimited columns.
     *
     * @param string|int|float|null|SmartString $input Value to search for
     * @return RawSql Escaped LIKE pattern '%\tValue\t%'; wildcards in the value match literally
     */
    public function likeContainsTSV(string|int|float|null|SmartString $input): RawSql
    {
        return new RawSql("'%\\t" . $this->escape($input, true) . "\\t%'");
    }

    /**
     * Creates a MySQL LIKE pattern for "column starts with value" searches.
     *
     * @param string|int|float|null|SmartString $input Value to search for
     * @return RawSql Escaped LIKE pattern 'value%'; wildcards in the value match literally
     */
    public function likeStartsWith(string|int|float|null|SmartString $input): RawSql
    {
        return new RawSql("'" . $this->escape($input, true) . "%'");
    }

    /**
     * Creates a MySQL LIKE pattern for "column ends with value" searches.
     *
     * @param string|int|float|null|SmartString $input Value to search for
     * @return RawSql Escaped LIKE pattern '%value'; wildcards in the value match literally
     */
    public function likeEndsWith(string|int|float|null|SmartString $input): RawSql
    {
        return new RawSql("'%" . $this->escape($input, true) . "'");
    }

    //endregion
    //region Encryption

    /**
     * Encrypt a value in PHP, producing the same ciphertext that DB::insert() and
     * DB::update() auto-generate for MEDIUMBLOB columns.
     *
     * You normally don't need this - insert/update handle encryption for you. Reach
     * for it when the value isn't going through those methods:
     *
     *     // Exact match on an encrypted column (AES-128-ECB is deterministic)
     *     DB::select('users', ['token' => DB::encryptValue($searchToken)]);
     *
     *     // Raw SQL insert/update via DB::query()
     *     DB::query("UPDATE ::users SET token = ? WHERE id = ?", DB::encryptValue($token), $id);
     *
     * The ciphertext is byte-identical to MySQL's AES_ENCRYPT()/AES_DECRYPT() with the same key
     * on every supported server under stock settings, so PHP-side and SQL-side ({{column}})
     * encryption are interchangeable and encrypted data ports across servers. MariaDB through
     * 10.11 has no block_encryption_mode variable (always aes-128-ecb); MySQL/Percona and
     * MariaDB 11.4+ have it and default to aes-128-ecb. See docs/internal/db-behavior-matrix.md (2026-07).
     *
     * Requires `encryptionKey` on the connection; throws RuntimeException without one.
     *
     * @param string|int|float|null|SmartString $value Plaintext value to encrypt
     * @return string|null Encrypted binary string, or null if value is null
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function encryptValue(#[\SensitiveParameter] string|int|float|null|SmartString $value): string|null
    {
        if ($value instanceof SmartString) {
            $value = $value->value();
        }
        if (is_null($value)) {
            return null;
        }

        return openssl_encrypt((string)$value, 'aes-128-ecb', $this->aesKey(), OPENSSL_RAW_DATA);
    }

    /**
     * Decrypt MEDIUMBLOB-column values in fetched rows, in place. Called automatically
     * by DB::select(), DB::query(), and other read methods.
     *
     * A MEDIUMBLOB column stores either encrypted values or raw binary. Not both. We
     * can't support mixing because on read there's no reliable way to tell them apart:
     * openssl_decrypt returns false when decryption fails, but random binary data whose
     * length is a multiple of 16 bytes passes the padding check about 1 in 255 times and
     * silently decrypts to garbage. If you're enabling encryption on existing MEDIUMBLOB
     * data, re-encrypt those rows first.
     *
     * Which mode applies is decided by `encryptionKey`. With it set, every MEDIUMBLOB is
     * decrypted on read. Without it, this is a no-op and MEDIUMBLOB rows pass through as
     * raw bytes. A value that fails to decrypt (wrong key, or unencrypted data) also passes
     * through as raw bytes; the first failure triggers one E_USER_WARNING per connection.
     * NULL and '' are returned as they are, with no warning: an encrypted value is never
     * empty, since encrypting '' gives 16 bytes.
     *
     * You rarely need to call this directly. Reach for it when you've bypassed the query
     * methods and want PHP-side decryption on raw mysqli rows:
     *
     *     $rows = $result->fetch_all(MYSQLI_ASSOC);
     *     DB::decryptRows($rows, $result->fetch_fields());         // assoc rows: detect encrypted cols from field metadata
     *     DB::decryptRows($rows, ['token', 'secret']);             // or pass the column names yourself
     *
     *     $numRows = $otherResult->fetch_all(MYSQLI_NUM);
     *     DB::decryptRows($numRows, [0, 3]);                       // numeric rows: pass field indexes
     *
     * To decrypt in MySQL instead of PHP, use AES_DECRYPT with @ek:
     *
     *     SELECT AES_DECRYPT(`column`, @ek) FROM prefix_users
     *     SELECT {{column}} FROM ::users                           // ZenDB shorthand for the above
     *
     * @param array $rows              Fetched rows (modified in place)
     * @param array $keysOrFetchFields Either a list of row keys (column names for assoc rows, indexes for numeric rows),
     *                                 or field objects from fetch_fields() for assoc rows (auto-detects encrypted cols)
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function decryptRows(#[\SensitiveParameter] array &$rows, array $keysOrFetchFields): void
    {
        if (!$rows || !$keysOrFetchFields || !$this->hasEncryptionKey) {
            return;
        }

        // Detect input shape: fetch_fields() returns stdClass objects; otherwise treat as a list of row keys.
        // The fetch_fields() path is actively used by external callers decrypting raw mysqli results - do not remove.
        $isFetchFields = is_object(reset($keysOrFetchFields));
        $keysToDecrypt = $isFetchFields ? DB::getEncryptedColumns($keysOrFetchFields) : $keysOrFetchFields;
        if (!$keysToDecrypt) {
            return;
        }

        // Decrypt at each requested key (column name for assoc rows, field index for numeric rows)
        $aesKey = $this->aesKey();
        foreach ($rows as &$row) {
            foreach ($keysToDecrypt as $key) {
                if ($row[$key] === null || $row[$key] === '') { // '' is never encrypted data: encrypting '' gives 16 bytes
                    continue;
                }
                $decrypted = openssl_decrypt($row[$key], 'aes-128-ecb', $aesKey, OPENSSL_RAW_DATA);
                if ($decrypted !== false) {
                    $row[$key] = $decrypted;
                } elseif (!$this->decryptWarned) {
                    $this->decryptWarned = true;
                    $h                   = DB::h(...); // SECURITY: column names come from query results (aliases included), encode before they can reach page output
                    trigger_error("ZenDB: cannot decrypt MEDIUMBLOB column `{$h($key)}`, returning raw bytes. Wrong encryptionKey, or the column holds unencrypted data.", E_USER_WARNING);
                }
            }
        }
        unset($row);
    }

    /** @var bool One "cannot decrypt" warning, not one per row */
    private bool $decryptWarned = false;

    /**
     * Encrypt MEDIUMBLOB-column values in an insert/update values array, in place. Called
     * automatically by DB::insert() and DB::update() before values go to the database.
     *
     * A MEDIUMBLOB column stores either encrypted values or raw binary. Not both. We
     * can't support mixing because on read there's no reliable way to tell them apart:
     * openssl_decrypt returns false when decryption fails, but random binary data whose
     * length is a multiple of 16 bytes passes the padding check about 1 in 255 times and
     * silently decrypts to garbage.
     *
     * Which mode applies is decided by `encryptionKey`. With it set, every MEDIUMBLOB is
     * encrypted on write and decrypted on read. Without it, every MEDIUMBLOB is raw bytes.
     *
     * Booleans are rejected for encrypted columns: there's no canonical encrypted form,
     * and silently writing plaintext TRUE/FALSE would break the "every MEDIUMBLOB is
     * encrypted" contract.
     *
     * @param string $fullTable Full table name (with prefix)
     * @param array  $values    Column => value pairs (modified in place)
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    private function encryptRow(string $fullTable, #[\SensitiveParameter] array &$values): void
    {
        if (!$values || !$this->hasEncryptionKey) {
            return;
        }

        // Look up the type of each column this write uses, by name, once per connection. Not
        // SELECT *, which leaves out INVISIBLE columns. Names are lowercase because MySQL
        // matches them that way: 'Token' writes to column 'token', so it must encrypt the same.
        $knownColumns = $this->mysqli->writeColumnsCache[$fullTable] ?? [];
        $newColumns   = array_keys(array_diff_key(array_change_key_case($values), $knownColumns));
        if ($newColumns) {
            foreach ($newColumns as $column) {
                if (!is_string($column)) {
                    return; // buildSetClause() throws for non-string keys with a clearer message
                }
                isset(DB::$safeIdentifiers[$column]) || DB::assertIdentifier($column, 'column name');
            }
            $savedLastQuery          = $this->mysqli->lastQuery;     // preserve caller's template (e.g. "INSERT INTO `t` [SET ...]") so downstream throws report it, not the probe
            $result                  = $this->mysqli->query("SELECT `" . implode('`, `', $newColumns) . "` FROM `$fullTable` LIMIT 0");
            $this->mysqli->lastQuery = $savedLastQuery;

            foreach ($result->fetch_fields() as $field) {
                $knownColumns[strtolower($field->name)] = DB::getEncryptedColumns([$field]) !== [];
            }
            $result->free();
            $this->mysqli->writeColumnsCache[$fullTable] = $knownColumns;
        }

        foreach ($values as $col => $value) {
            if (!$knownColumns[strtolower((string)$col)]) {
                continue;
            }
            if ($value instanceof SmartString) {
                $value = $value->value(); // unwrap before the type checks; SmartString can wrap null/bool
            }
            if (is_bool($value)) {
                $h = DB::h(...); // SECURITY: column names come from the caller, encode before they can reach page output
                throw new InvalidArgumentException("Cannot store boolean in encrypted column `{$h((string)$col)}`:booleans aren't auto-encrypted. Pass a string or number instead.");
            }
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                continue; // skip null (nothing to encrypt) and RawSql (deliberate raw SQL); arrays throw in buildSetClause
            }
            $values[$col] = $this->encryptValue($value);
        }
    }

    /**
     * Derive and cache the AES-128 key matching MySQL's AES_ENCRYPT() key handling.
     * MySQL XOR-folds the SHA-512 hash into a 16-byte key for AES-128-ECB.
     */
    private function aesKey(): string
    {
        static $cache = new WeakMap();
        if (!isset($cache[$this])) {
            $encryptionKey = $this->secret('encryptionKey');
            if ($encryptionKey === null || $encryptionKey === '') {
                throw new RuntimeException("Encrypting or decrypting needs 'encryptionKey' in the connection config. Set it in DB::connect() or new Connection().");
            }
            $keyBytes = hash('sha512', $encryptionKey, true);
            $cache[$this]  = substr($keyBytes, 0, 16);
            $cache[$this]  ^= substr($keyBytes, 16, 16);
            $cache[$this]  ^= substr($keyBytes, 32, 16);
            $cache[$this]  ^= substr($keyBytes, 48, 16);
        }

        return $cache[$this];
    }

    //endregion
}
