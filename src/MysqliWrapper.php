<?php
declare(strict_types=1);

namespace Itools\ZenDB;

use Closure;
use InvalidArgumentException;
use ReflectionProperty;
use ReturnTypeWillChange;
use Throwable;
use WeakMap;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function get_object_vars, microtime, preg_match, register_shutdown_function, str_contains, str_repeat, substr;
use const MYSQLI_STORE_RESULT, PHP_VERSION_ID;

/**
 * Class MysqliWrapper
 *
 * Extends mysqli to add query logging and automatic @ek encryption key setup.
 */
class MysqliWrapper extends mysqli
{
    //region Main

    /**
     * Last query executed (for error debugging)
     */
    public string $lastQuery = '';

    /**
     * Whether a transaction is currently active on this connection.
     * Used by Connection::transaction() to detect accidental nesting.
     *
     * @internal API may change between releases
     */
    public bool $inTransaction = false;

    /**
     * @var array<string, array{name: string, count: int}> Named locks this connection holds,
     * by the name sent to the server: the name the caller passed, and how many times the lock
     * was taken (MySQL needs one release per take). Stored here, not on Connection, so clones
     * share it. Connection::getLock() and releaseLock() update it, so it lists what ZenDB took
     * and hasn't released, also after the server ended the connection.
     *
     * @internal API may change between releases
     */
    public array $heldLocks = [];

    /**
     * @var WeakMap<self, true>|null Every connection that took a lock and is still in memory.
     * One shutdown function releases their locks when the request ends. A WeakMap, so the
     * list doesn't keep a connection open that nothing else uses any more.
     */
    private static ?WeakMap $lockHolders = null;

    /**
     * @var array<string, string[]> Encrypted (MEDIUMBLOB) column names per full table name,
     * for the read path (select/selectOne). Stored here, not on Connection, so clones share
     * it. The query methods clear it before DDL or USE, see clearEncryptionCacheOnDdl().
     *
     * @internal API may change between releases
     */
    public array $encryptedColumnsCache = [];

    /**
     * @var array<string, array<string, bool>> For the write path (insert/update): every column
     * written so far, lowercase name => is MEDIUMBLOB, per full table name. Shared and cleared
     * with encryptedColumnsCache.
     *
     * @internal API may change between releases
     */
    public array $writeColumnsCache = [];

    /**
     * Force execute_query() to use polyfill instead of native (for testing)
     */
    public static bool $forceExecuteQueryPolyfill = false;

    /**
     * Keep-alive reference to the last prepared statement (for execute_query polyfill).
     * Writing to this property holds the mysqli_stmt open so affected_rows stays available
     * after the method returns; without it, the destructor runs and resets affected_rows to -1.
     *
     * @disregard P1003 keep-alive reference, write-only on purpose (intelephense)
     */
    private ?mysqli_stmt $stmtKeepAlive = null;

    /**
     * Query logger callback: fn(string $query, float $duration, ?Throwable $exception): void
     *
     * Runs mid-query, before the calling code has read its results, so a logger must not
     * query this connection. Doing so overwrites what ZenDB is about to read: insert()
     * returns 0 instead of the new id, and update() and delete() report the logger's row
     * count. To log to MySQL, give
     * the logger its own connection. Reading properties like thread_id is fine.
     */
    public mixed $queryLogger = null;

    /**
     * Callback that returns the encryption key. Called once on first query containing @ek.
     * @var (Closure(): string)|null
     */
    private ?Closure $getEncryptionKey = null;

    /**
     * Whether @ek has been SET on this MySQL session.
     */
    private bool $encryptionKeySet = false;

    //endregion
    //region Overridden Methods

    /**
     * @param callable|null $queryLogger Query logger: fn(string $query, float $duration, ?Throwable $exception): void
     *                                   Logged queries have values inlined, so redacting sensitive data is the callback's job.
     */
    public function __construct(?callable $queryLogger = null)
    {
        $this->queryLogger = $queryLogger;

        parent::__construct();
    }

    /**
     * mysqli::real_connect() wrapper that logs each connection, and each failed attempt with its exception.
     *
     * @see mysqli::real_connect()
     * @noinspection PhpFullyQualifiedNameUsageInspection - TODO-PHP82: import SensitiveParameter and drop the FQN; the FQN only keeps PHPStorm quiet at the 8.1 language level
     */
    public function real_connect(
        #[\SensitiveParameter] ?string $hostname = null,
        #[\SensitiveParameter] ?string $username = null,
        #[\SensitiveParameter] ?string $password = null,
        ?string                        $database = null,
        ?int                           $port = null,
        ?string                        $socket = null,
        int                            $flags = 0,
    ): bool {
        // connect
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger
        $request   = ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? '');

        try {
            $result = @parent::real_connect($hostname, $username, $password, $database, $port, $socket, $flags); // hide php hostname lookup warnings (Connection::connect() reports the failure)
        } catch (mysqli_sql_exception $e) {
            // thread_id and host_info throw "Property access is not allowed yet" on an unconnected handle, so name the target instead
            $this->logQuery("real_connect ($hostname): $request", $startTime, $e);
            throw $e;
        }

        if ($this->queryLogger) {
            $this->logQuery("real_connect[$this->thread_id] ($this->host_info): $request", $startTime);
        }

        return $result;
    }

    /**
     * mysqli::query() wrapper with logging and automatic &#64;ek encryption-key setup. Throws on failure.
     *
     * @see mysqli::query()
     *
     * @param string $query       SQL to execute
     * @param int    $result_mode MYSQLI_STORE_RESULT, MYSQLI_USE_RESULT, or MYSQLI_ASYNC
     * @return mysqli_result|true mysqli_result for queries that return rows, true otherwise; throws on failure
     * @throws mysqli_sql_exception On query failure
     */
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $this->lastQuery = $query;
        DB::$queryCount++;
        $this->ensureEncryptionKey($query);
        $this->clearEncryptionCacheOnDdl($query);
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger

        try {
            $result = parent::query($query, $result_mode) ?: self::throwLastError($this);
        } catch (mysqli_sql_exception $e) {
            $this->logQuery($query, $startTime, $e);
            throw $e;
        }

        if ($this->queryLogger) {
            $this->logQuery($query, $startTime);
        }

        return $result;
    }

    /**
     * mysqli::set_charset() restricted to utf8mb4. ZenDB connections are always utf8mb4:
     * escaping, SmartString encoding, and backups all assume it, and a changed charset
     * survives pooled-connection reuse into later requests. Throws on any other charset
     * so an accidental change is caught right away instead of corrupting data.
     *
     * This only covers the method. "SET NAMES" through query() changes the connection
     * charset on the server while mysqli keeps escaping for utf8mb4, which allows SQL
     * injection; see docs/security-gotchas.md.
     *
     * @see mysqli::set_charset()
     *
     * @param string $charset Must be 'utf8mb4'
     * @return bool True on success; throws on any other charset
     * @throws InvalidArgumentException When $charset isn't utf8mb4
     */
    public function set_charset(string $charset): bool
    {
        if ($charset !== 'utf8mb4') {
            throw new InvalidArgumentException("ZenDB connections are always utf8mb4; set_charset() doesn't accept `$charset`.");
        }
        return parent::set_charset($charset);
    }

    /**
     * mysqli::real_query() wrapper with logging and automatic &#64;ek encryption-key setup. Throws on failure.
     *
     * Unlike query(), does not fetch the result; call store_result() or use_result() afterward to retrieve rows.
     *
     * @see mysqli::real_query()
     *
     * @param string $query SQL to execute
     * @return true Always true on success; throws on failure
     * @throws mysqli_sql_exception On query failure
     */
    public function real_query(string $query): bool
    {
        $this->lastQuery = $query;
        DB::$queryCount++;
        $this->ensureEncryptionKey($query);
        $this->clearEncryptionCacheOnDdl($query);
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger

        try {
            $result = parent::real_query($query) ?: self::throwLastError($this);
        } catch (mysqli_sql_exception $e) {
            if ($this->queryLogger) {
                $this->logQuery("real_query: $query", $startTime, $e);
            }
            throw $e;
        }

        if ($this->queryLogger) {
            $this->logQuery("real_query: $query", $startTime);
        }

        return $result;
    }

    /**
     * mysqli::multi_query() wrapper with logging and automatic &#64;ek encryption-key setup. Throws on failure.
     *
     * Executes multiple semicolon-separated statements. Advance with next_result() and fetch each via store_result()
     * or use_result(); errors in statements after the first are thrown by next_result(), not here.
     *
     * @see mysqli::multi_query()
     *
     * @param string $query One or more SQL statements separated by semicolons
     * @return true Always true if the first statement started; throws only on failure of the first statement
     * @throws mysqli_sql_exception On failure of the first statement
     */
    public function multi_query(string $query): bool
    {
        $this->lastQuery = $query;
        DB::$queryCount++;
        $this->ensureEncryptionKey($query);
        $this->encryptedColumnsCache = [];   // always cleared: DDL can be in any of the statements
        $this->writeColumnsCache     = [];
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger

        try {
            $result = parent::multi_query($query) ?: self::throwLastError($this);
        } catch (mysqli_sql_exception $e) {
            if ($this->queryLogger) {
                $this->logQuery("multi_query: $query", $startTime, $e);
            }
            throw $e;
        }

        if ($this->queryLogger) {
            $this->logQuery("multi_query: $query", $startTime);
        }

        return $result;
    }

    /**
     * mysqli::prepare() wrapper with logging and automatic &#64;ek encryption-key setup. Throws on failure.
     *
     * Returns a prepared statement; bind parameters and call execute() to run it.
     *
     * @see mysqli::prepare()
     *
     * @param string $query SQL with ? placeholders
     * @return mysqli_stmt Prepared statement; throws on failure
     * @throws mysqli_sql_exception On prepare failure
     */
    public function prepare(string $query): mysqli_stmt
    {
        $this->lastQuery = $query;
        $this->ensureEncryptionKey($query);
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger

        try {
            $result = new MysqliStmtWrapper($this, $query, $startTime);
        } catch (mysqli_sql_exception $e) {
            $this->logQuery($query, $startTime, $e);
            throw $e;
        }

        return $result;
    }

    /**
     * mysqli::execute_query() wrapper/polyfill with logging and automatic &#64;ek encryption-key setup. Throws on failure.
     *
     * Prepares, binds parameters, and executes in one call. Native in PHP 8.2+; polyfilled via prepare()/execute() on 8.1.
     * Without mysqlnd, SELECTs return a MysqliResultPolyfill emulation (a mysqli_result subclass; see that class for its limitations).
     *
     * @see mysqli::execute_query()
     *
     * @param string     $query  SQL with ? placeholders
     * @param array|null $params Parameters to bind (null or empty for none)
     * @return mysqli_result|true result for queries that return rows, true otherwise; throws on failure
     * @throws mysqli_sql_exception On query failure
     */
    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        // Use native execute_query() if available (PHP 8.2+) and not forcing polyfill
        if (PHP_VERSION_ID >= 80200 && !self::$forceExecuteQueryPolyfill) {
            $this->lastQuery = $query;
            DB::$queryCount++;
            $this->ensureEncryptionKey($query);
            $this->clearEncryptionCacheOnDdl($query);
            $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger

            try {
                $result = parent::execute_query($query, $params) ?: self::throwLastError($this);
            } catch (mysqli_sql_exception $e) {
                $this->logQuery($query, $startTime, $e);
                throw $e;
            }

            if ($this->queryLogger) {
                $this->logQuery($query, $startTime);
            }

            return $result;
        }

        // Polyfill for PHP 8.1 - always use prepare/execute for consistent type handling
        // TODO-PHP82: Remove this polyfill branch (and the force flag); execute_query() is native from 8.2
        // Destroy previous statement first (its destructor resets affected_rows)
        $this->stmtKeepAlive = null;

        $stmt = $this->prepare($query);
        $stmt->execute($params ?? []);

        // Keep stmt alive so affected_rows remains accessible after return
        $this->stmtKeepAlive = $stmt;

        return $stmt->get_result() ?: true;
    }

    /**
     * Close the connection. Releases named locks first, and frees the statement kept open
     * for execute_query().
     */
    #[ReturnTypeWillChange]
    public function close(): bool
    {
        $this->releaseHeldLocks();   // a pooled connection (p: hostname) stays open on the server after close(), with its locks
        $this->stmtKeepAlive = null;
        return parent::close();
    }

    //endregion
    //region Errors

    /**
     * Throw the last error on a connection or statement as a mysqli_sql_exception. The query methods
     * call this when mysqli returns false, which only happens after other code in the same request
     * calls mysqli_report() and stops mysqli from throwing (WordPress does that when it connects).
     *
     * The exception has the message, code and SQLSTATE mysqli would have thrown, with a note added:
     *
     *     Unknown column 'nope' in 'field list' (mysqli_report() was turned off by other code)
     *
     * @internal API may change between releases
     *
     * @param mysqli|mysqli_stmt $source The connection or statement whose call returned false
     * @throws mysqli_sql_exception Always
     */
    public static function throwLastError(mysqli|mysqli_stmt $source): never
    {
        $e = new mysqli_sql_exception("$source->error (mysqli_report() was turned off by other code)", $source->errno);

        // getSqlState() returns the protected $sqlstate property, and the constructor can't set it, so copy in the server's value
        $sqlstateProperty = new ReflectionProperty(mysqli_sql_exception::class, 'sqlstate');
        $sqlstateProperty->setValue($e, $source->sqlstate);

        throw $e;
    }

    //endregion
    //region Logging

    /**
     * Call the query logger callback if set.
     */
    public function logQuery(string $query, float $startTime, ?Throwable $exception = null): void
    {
        if ($this->queryLogger) {
            $duration = microtime(true) - $startTime;
            ($this->queryLogger)($query, $duration, $exception);
        }
    }

    //endregion
    //region Encryption

    /**
     * Register a callback that returns the encryption key.
     * Called once on first query containing @ek to SET the MySQL session variable.
     */
    public function setEncryptionKeyCallback(Closure $callback): void
    {
        $this->getEncryptionKey = $callback;
        $this->encryptionKeySet = false;
    }

    /**
     * Lazily SET the MySQL @ek session variable on the first query that uses it.
     *
     * Sent as a prepared statement so the key travels as bound data, not query text.
     * Where it can still be read on the server:
     *
     * - General query log: Execute lines inline bound values, so general_log=ON
     *   records the key, along with every other query value on that server.
     * - performance_schema.user_variables_by_thread: holds the derived key for the
     *   life of the connection, readable by any account with access. On by default
     *   in MySQL, off by default in MariaDB.
     *
     * Where it doesn't appear: SHOW PROCESSLIST and performance_schema statement
     * history see only "SET @ek = UNHEX(SHA2(?, 512))". The binary log doesn't record
     * SELECTs, and ZenDB encrypts writes in PHP, so reads and ZenDB's own writes log no
     * User_var event. A write that uses @ek, like UPDATE ... WHERE {{column}} = ?, does
     * log the derived key in a User_var event when binlog_format is STATEMENT or MIXED.
     *
     * Uses parent::prepare() to bypass the logging wrapper and avoid recursion.
     */
    private function ensureEncryptionKey(string $sql): void
    {
        if ($this->encryptionKeySet || !$this->getEncryptionKey || !str_contains($sql, '@ek')) {
            return;
        }

        DB::$queryCount++;
        $startTime = $this->queryLogger ? microtime(true) : 0.0;   // only needed for logger
        $stmt      = parent::prepare("SET @ek = UNHEX(SHA2(?, 512))");
        $key       = ($this->getEncryptionKey)();

        // Bind the key, don't pass it to execute() or execute_query(): those are PHP's own
        // functions, so a failed execute's trace shows their args and #[\SensitiveParameter]
        // can't hide them. A bound variable never appears in a trace.
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->close();
        $this->encryptionKeySet = true;
        $this->logQuery("SET @ek = UNHEX(SHA2(?, 512)) /* params: [\"********\"] */", $startTime);
    }

    /**
     * Clear both encrypted-column caches before a query that might be DDL, so the next read or
     * write of each table looks up its column types again. USE counts too: the caches are keyed
     * by table name alone, and the same name can be a different table in another database.
     *
     * @internal API may change between releases
     */
    public function clearEncryptionCacheOnDdl(string $query): void
    {
        if (($this->encryptedColumnsCache || $this->writeColumnsCache) && self::mayBeDdl($query)) { // both are empty unless `encryptionKey` is set
            $this->encryptedColumnsCache = [];
            $this->writeColumnsCache     = [];
        }
    }

    /**
     * Whether a query might be DDL or USE. True for every query, except one whose first word is
     * a known read, write or transaction word:
     *
     *     SELECT * FROM users                          // false
     *     INSERT INTO log SET msg = 'ALTER TABLE x'    // false, only the first word counts
     *     ALTER TABLE users ADD token MEDIUMBLOB       // true
     *     SET STATEMENT ... FOR ALTER TABLE users ...  // true, MariaDB
     *     CALL upgrade_tables()                        // true, a procedure can run DDL
     *     SET @x = 1                                   // true, but isn't DDL
     *
     * A query that starts with a comment returns true: MySQL runs what's inside a /*! comment.
     *
     * It lists the safe words, not the DDL ones, because a missed DDL statement saves plain text
     * and a harmless query that returns true costs one lookup per table.
     *
     * @internal API may change between releases
     */
    public static function mayBeDdl(string $query): bool
    {
        return !preg_match('/^[\s(]*(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH|SHOW|START|COMMIT|ROLLBACK)\b/i', $query); // one of these as the first word, after any spaces or opening parentheses
    }

    //endregion
    //region Named Locks

    /**
     * Have this connection's locks released when the request ends. Connection::getLock() calls
     * this for every lock it takes.
     *
     * A pooled connection (p: hostname) stays open on the server after the request, so a lock
     * left held by exit, die or a fatal error would block other requests until the same PHP
     * worker connects again.
     *
     * @internal API may change between releases
     */
    public function releaseHeldLocksAtShutdown(): void
    {
        if (self::$lockHolders === null) {
            self::$lockHolders   = new WeakMap();
            $releaseAllHeldLocks = static function (): void {
                /**
                 * @disregard P1003 a WeakMap gives its objects as the keys; the value is unused on purpose (intelephense)
                 */
                foreach (self::$lockHolders as $wrapper => $unused) {
                    $wrapper->releaseHeldLocks();
                }
            };

            // One shutdown function for every connection, registered from inside a shutdown
            // function: it runs after the shutdown functions other code registered directly, and
            // those still see the locks held. Destructors and output buffer callbacks run after it.
            register_shutdown_function(static fn() => register_shutdown_function($releaseAllHeldLocks));
        }
        self::$lockHolders[$this] = true;
    }

    /**
     * Release held locks when the object is freed. A pooled connection (p: hostname) stays
     * open on the server after that, with its locks. This also runs at the end of a request
     * whose shutdown functions stopped early, e.g. when one of them called exit.
     */
    public function __destruct()
    {
        $this->releaseHeldLocks();
    }

    /**
     * Release every lock in $heldLocks, in one query. Sends nothing when no lock is held.
     * Runs before close(), when the request ends, and when the object is freed.
     *
     * @internal API may change between releases
     */
    public function releaseHeldLocks(): void
    {
        if (!$this->heldLocks) {
            return;
        }

        try {
            $releases = '';
            foreach ($this->heldLocks as $lockName => $lock) {
                $releases .= str_repeat(", RELEASE_LOCK('" . $this->real_escape_string($lockName) . "')", $lock['count']);  // one release per take
            }
            @$this->query('DO ' . substr($releases, 2));  // @ hides "Packets out of order", which PHP prints before it throws on a connection the server closed for wait_timeout
        } catch (Throwable) {
            // nothing can be sent on this connection any more; the server frees a connection's locks when it ends
        }
        $this->heldLocks = [];
    }

    //endregion
    //region Debug

    /**
     * Control what's shown in var_dump/print_r - shows '(set)' in place of the encryption key callback.
     */
    public function __debugInfo(): array
    {
        $props                     = get_object_vars($this);
        $props['getEncryptionKey'] = $this->getEncryptionKey !== null ? '(set)' : null;
        return $props;
    }

    //endregion
}
