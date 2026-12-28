<?php
declare(strict_types=1);

namespace Itools\ZenDB;

use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use RuntimeException;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function class_exists, json_encode, method_exists, microtime;
use const JSON_INVALID_UTF8_SUBSTITUTE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE;

/**
 * Wraps mysqli_stmt to log queries and, on PHP 8.1 without mysqlnd, provide get_result().
 */
class MysqliStmtWrapper extends mysqli_stmt
{
    private MysqliWrapper $mysqliWrapper;
    private string        $query;
    private float         $startTime;

    /**
     * @internal For testing only - forces MysqliResultPolyfill even when mysqlnd is available
     */
    private static bool $forceResultPolyfill = false;

    /**
     * Turn the result polyfill on or off for tests.
     * Throws RuntimeException when PHPUnit isn't loaded.
     */
    public static function enableTestResultPolyfill(bool $enable): void
    {
        if (!class_exists('PHPUnit\Framework\TestCase', false)) {
            throw new RuntimeException("enableTestResultPolyfill() only works in tests: PHPUnit isn't loaded");
        }
        self::$forceResultPolyfill = $enable;
    }

    public function __construct(MysqliWrapper $mysqliWrapper, string $query, float $startTime)
    {
        $this->mysqliWrapper = $mysqliWrapper;
        $this->query         = $query;
        $this->startTime     = $startTime;

        parent::__construct($mysqliWrapper, $query);
        if ($mysqliWrapper->errno !== 0) {   // with mysqli_report() off, a failed prepare doesn't throw, it leaves a statement that can't be used
            MysqliWrapper::throwLastError($mysqliWrapper);
        }
    }

    public function execute(?array $params = null): bool
    {
        DB::$queryCount++;
        $this->mysqliWrapper->clearEncryptionCacheOnDdl($this->query);   // here, not in prepare(): the statement can run later, and more than once

        // logging must never break the query: bad UTF-8 logs as U+FFFD instead of throwing
        $paramsJson = '[]';
        if ($params) {
            $paramsJson = json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '(params not JSON-encodable)';
        }

        // the first execute() counts from prepare(); later ones time only themselves
        $startTime       = $this->startTime ?: ($this->mysqliWrapper->queryLogger ? microtime(true) : 0.0);
        $this->startTime = 0.0;

        try {
            $result = parent::execute($params) ?: MysqliWrapper::throwLastError($this);
        } catch (mysqli_sql_exception $e) {
            $this->mysqliWrapper->logQuery("$this->query /* params: $paramsJson */", $startTime, $e);
            throw $e;
        }

        $this->mysqliWrapper->logQuery("$this->query /* params: $paramsJson */", $startTime);

        return $result;
    }

    /**
     * Get result set from prepared statement. get_result() comes from the mysqlnd driver,
     * PHP's default since 5.4 and required since 8.2. A PHP 8.1 build without mysqlnd has no
     * native get_result(), so SELECTs get a MysqliResultPolyfill instead
     * (a mysqli_result subclass; see that class for its limitations).
     *
     * TODO-PHP82: Remove the polyfill fallback below (and the force flag); mysqlnd is always present from 8.2
     */
    public function get_result(): mysqli_result|false
    {
        if (!self::$forceResultPolyfill && method_exists(parent::class, 'get_result')) {
            return parent::get_result();
        }

        // A write (INSERT/UPDATE/DELETE) has no result columns. Native get_result()
        // returns false here, so callers get false and can fall through to true.
        if ($this->field_count === 0) {
            return false;
        }
        return new MysqliResultPolyfill($this);
    }
}
