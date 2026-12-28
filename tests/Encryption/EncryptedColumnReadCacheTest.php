<?php
/** @noinspection PhpUnhandledExceptionInspection */
/** @noinspection UnusedFunctionResultInspection */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Encryption;

use Itools\ZenDB\Connection;
use Itools\ZenDB\MysqliWrapper;
use Itools\ZenDB\Tests\BaseTestCase;
use mysqli_sql_exception;

/**
 * Tests the per-connection cache of encrypted-column lists used by select()/selectOne():
 * the first select on a table harvests the MEDIUMBLOB column list from the result's field
 * metadata, later selects reuse the cached list instead of calling fetch_fields().
 */
class EncryptedColumnReadCacheTest extends BaseTestCase
{
    protected static Connection $conn;

    public static function setUpBeforeClass(): void
    {
        self::$conn = self::createDefaultConnection(['encryptionKey' => 'test-secret-key']);

        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_a (num INT PRIMARY KEY, secret MEDIUMBLOB, label VARCHAR(50))");
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_b (num INT PRIMARY KEY, notes VARCHAR(100), token MEDIUMBLOB)");
        self::$conn->insert('enc_cache_a', ['num' => 1, 'secret' => 'alpha-secret', 'label' => 'alpha']);
        self::$conn->insert('enc_cache_b', ['num' => 1, 'notes' => 'plain', 'token' => 'bravo-token']);
    }

    public function testRepeatedSelectsDecrypt(): void
    {
        // First select harvests the column list, second and third hit the cache
        for ($i = 1; $i <= 3; $i++) {
            $row = self::$conn->selectOne('enc_cache_a', ['num' => 1])->toArray();
            $this->assertSame('alpha-secret', $row['secret'], "Select #$i should decrypt");
            $this->assertSame('alpha', $row['label'], "Select #$i should leave VARCHAR untouched");
        }
    }

    public function testLaterSelectsReadFromCache(): void
    {
        // Prime the cache
        $row = self::$conn->selectOne('enc_cache_a', ['num' => 1])->toArray();
        $this->assertSame('alpha-secret', $row['secret']);

        // The cache is on the wrapper that clones share: [table => columns]
        $this->assertSame(['secret'], self::$conn->mysqli->encryptedColumnsCache['test_enc_cache_a'] ?? null, "Reads must cache the encrypted-column list");

        // Poison the cached list; a repeated harvest would decrypt anyway and fail this
        self::$conn->mysqli->encryptedColumnsCache['test_enc_cache_a'] = [];
        $poisoned = self::$conn->selectOne('enc_cache_a', ['num' => 1])->toArray();
        $this->assertNotSame('alpha-secret', $poisoned['secret'], "Later selects must use the cached list, not re-harvest field metadata");

        // Restore the real list for the remaining tests
        self::$conn->mysqli->encryptedColumnsCache['test_enc_cache_a'] = ['secret'];
    }

    public function testEmptyFirstSelectStillHarvestsMetadata(): void
    {
        // Field metadata exists even on a zero-row result, so a miss-first sequence
        // must cache the right column list for the selects that follow
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_c (num INT PRIMARY KEY, payload MEDIUMBLOB)");
        self::$conn->insert('enc_cache_c', ['num' => 1, 'payload' => 'charlie-payload']);

        $this->assertCount(0, self::$conn->select('enc_cache_c', ['num' => 999]), 'First select matches nothing');

        $row = self::$conn->selectOne('enc_cache_c', ['num' => 1])->toArray();
        $this->assertSame('charlie-payload', $row['payload'], 'Second select should decrypt via the list harvested from the empty result');
    }

    public function testTablesCacheSeparateColumnLists(): void
    {
        // Different tables, different encrypted columns in different positions
        $rowA = self::$conn->selectOne('enc_cache_a', ['num' => 1])->toArray();
        $rowB = self::$conn->selectOne('enc_cache_b', ['num' => 1])->toArray();
        $this->assertSame('alpha-secret', $rowA['secret']);
        $this->assertSame('bravo-token', $rowB['token']);
        $this->assertSame('plain', $rowB['notes']);
    }

    public function testTableWithNoEncryptedColumns(): void
    {
        // encryptionKey set, table with no MEDIUMBLOB: cache stores an empty list
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_plain (num INT PRIMARY KEY, name VARCHAR(50))");
        self::$conn->mysqli->query("INSERT INTO test_enc_cache_plain VALUES (1, 'delta')");

        for ($i = 1; $i <= 2; $i++) {
            $row = self::$conn->selectOne('enc_cache_plain', ['num' => 1])->toArray();
            $this->assertSame('delta', $row['name'], "Select #$i should pass plain columns through");
        }
    }

    public function testDdlThroughQueryRefreshesCache(): void
    {
        // BLOB isn't auto-encrypted; the first insert caches "no encrypted columns"
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_ddl (num INT PRIMARY KEY, secret BLOB)");
        self::$conn->insert('enc_cache_ddl', ['num' => 1, 'secret' => 'plain-while-blob']);

        $raw = self::$conn->mysqli->query("SELECT secret FROM test_enc_cache_ddl WHERE num = 1")->fetch_row()[0];
        $this->assertSame('plain-while-blob', $raw, 'BLOB column stores plaintext');

        // DDL through query() must drop the cached classification so the next write re-probes
        self::$conn->query("ALTER TABLE ::enc_cache_ddl MODIFY secret MEDIUMBLOB");
        self::$conn->insert('enc_cache_ddl', ['num' => 2, 'secret' => 'encrypted-after-alter']);

        $raw = self::$conn->mysqli->query("SELECT secret FROM test_enc_cache_ddl WHERE num = 2")->fetch_row()[0];
        $this->assertNotSame('encrypted-after-alter', $raw, 'Write after ALTER must encrypt');

        $row = self::$conn->selectOne('enc_cache_ddl', ['num' => 2])->toArray();
        $this->assertSame('encrypted-after-alter', $row['secret'], 'Read after ALTER must decrypt');
    }

    public function testDdlThroughCloneRefreshesCacheForAll(): void
    {
        // Same flow as testDdlThroughQueryRefreshesCache, with the ALTER run through a clone
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_clone (num INT PRIMARY KEY, secret BLOB)");
        self::$conn->insert('enc_cache_clone', ['num' => 1, 'secret' => 'plain-while-blob']);
        self::$conn->selectOne('enc_cache_clone', ['num' => 1]);

        self::$conn->clone()->query("ALTER TABLE ::enc_cache_clone MODIFY secret MEDIUMBLOB");
        self::$conn->insert('enc_cache_clone', ['num' => 2, 'secret' => 'encrypted-after-alter']);

        $raw = self::$conn->mysqli->query("SELECT secret FROM test_enc_cache_clone WHERE num = 2")->fetch_row()[0];
        $this->assertNotSame('encrypted-after-alter', $raw, 'Write after a clone ran ALTER must encrypt');

        $row = self::$conn->selectOne('enc_cache_clone', ['num' => 2])->toArray();
        $this->assertSame('encrypted-after-alter', $row['secret'], 'Read after a clone ran ALTER must decrypt');
    }

    /**
     * DDL through any method on the raw connection must clear both caches, the same as DB::query() does.
     *
     * @dataProvider provideRawDdlMethods
     */
    public function testRawDdlRefreshesCache(string $suffix, callable $runDdl): void
    {
        self::requiresLiveMysql(); // replay has no prepare() or execute_query()
        $mysqli = self::$conn->mysqli;
        $table  = "test_enc_cache_$suffix";
        $rawSql = "SELECT secret FROM $table WHERE num = 2";

        // Write cache: the insert caches "secret isn't encrypted", then the column becomes MEDIUMBLOB
        $mysqli->query("CREATE TEMPORARY TABLE $table (num INT PRIMARY KEY, secret BLOB)");
        self::$conn->insert("enc_cache_$suffix", ['num' => 1, 'secret' => 'plain-while-blob']);
        $runDdl($mysqli, "ALTER TABLE $table MODIFY secret MEDIUMBLOB");
        self::$conn->insert("enc_cache_$suffix", ['num' => 2, 'secret' => 'encrypted-after-alter']);
        $this->assertNotSame('encrypted-after-alter', $mysqli->query($rawSql)->fetch_row()[0], 'Write after ALTER must encrypt');

        // Read cache: the select caches "only secret is encrypted", then a second MEDIUMBLOB is added
        self::$conn->selectOne("enc_cache_$suffix", ['num' => 2]);
        $runDdl($mysqli, "ALTER TABLE $table ADD COLUMN token MEDIUMBLOB");
        self::$conn->insert("enc_cache_$suffix", ['num' => 3, 'token' => 'added-column']);
        $row = self::$conn->selectOne("enc_cache_$suffix", ['num' => 3])->toArray();
        $this->assertSame('added-column', $row['token'], 'Read after ALTER must decrypt');
    }

    public static function provideRawDdlMethods(): array
    {
        return [
            'query()'                 => ['raw_query', static fn(MysqliWrapper $mysqli, string $ddl) => $mysqli->query($ddl)],
            'real_query()'            => ['raw_real', static fn(MysqliWrapper $mysqli, string $ddl) => $mysqli->real_query($ddl)],
            'execute_query()'         => ['raw_exec', static fn(MysqliWrapper $mysqli, string $ddl) => $mysqli->execute_query($ddl)],
            'prepare() and execute()' => ['raw_prep', static fn(MysqliWrapper $mysqli, string $ddl) => $mysqli->prepare($ddl)->execute()],
            'multi_query(), DDL last' => ['raw_multi', static function (MysqliWrapper $mysqli, string $ddl): void {
                $mysqli->multi_query("SELECT 1; $ddl");
                do {
                    $mysqli->store_result();
                } while ($mysqli->next_result());
            }],
        ];
    }

    public function testPreparedDdlClearsCacheWhenItRuns(): void
    {
        self::requiresLiveMysql(); // replay has no prepare()
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_late (num INT PRIMARY KEY, secret BLOB)");

        // The insert between prepare() and execute() caches the old column type
        $stmt = self::$conn->mysqli->prepare("ALTER TABLE test_enc_cache_late MODIFY secret MEDIUMBLOB");
        self::$conn->insert('enc_cache_late', ['num' => 1, 'secret' => 'plain-while-blob']);
        $stmt->execute();
        self::$conn->insert('enc_cache_late', ['num' => 2, 'secret' => 'encrypted-after-alter']);

        $raw = self::$conn->mysqli->query("SELECT secret FROM test_enc_cache_late WHERE num = 2")->fetch_row()[0];
        $this->assertNotSame('encrypted-after-alter', $raw, 'Write after execute() must encrypt');
    }

    public function testDdlWordsInValuesKeepCache(): void
    {
        // The raw connection sees values inside the SQL, and a value isn't a schema change
        self::$conn->selectOne('enc_cache_a', ['num' => 1]);
        self::$conn->transaction(static function (): void {
            self::$conn->update('enc_cache_a', ['label' => 'ALTER TABLE x DROP y; USE z'], ['num' => 1]);
        });
        self::$conn->query("SELECT num FROM ::enc_cache_a WHERE label = ?", 'CREATE TABLE x');
        $this->assertNotSame([], self::$conn->mysqli->encryptedColumnsCache, 'Reads, writes and transactions must keep the read cache');
        $this->assertNotSame([], self::$conn->mysqli->writeColumnsCache, 'Reads, writes and transactions must keep the write cache');

        self::$conn->update('enc_cache_a', ['label' => 'alpha'], ['num' => 1]); // other tests read this row
    }

    /**
     * @dataProvider provideMayBeDdlQueries
     */
    public function testMayBeDdl(bool $expected, string $query): void
    {
        $this->assertSame($expected, MysqliWrapper::mayBeDdl($query));
    }

    public static function provideMayBeDdlQueries(): array
    {
        $queries = [
            // reads, writes and transactions
            [false, "SELECT * FROM t"],
            [false, "\n  select 1"],
            [false, "(SELECT 1) UNION (SELECT 2)"],
            [false, "INSERT INTO t SET a = 'ALTER TABLE t'"],
            [false, "UPDATE t SET a = 'x'"],
            [false, "DELETE FROM t"],
            [false, "REPLACE INTO t SET a = 1"],
            [false, "WITH c AS (SELECT 1) SELECT * FROM c"],
            [false, "SHOW CREATE TABLE t"],
            [false, "START TRANSACTION"],
            [false, "COMMIT"],
            [false, "ROLLBACK"],

            // DDL and USE
            [true, "ALTER TABLE t ADD c INT"],
            [true, "\n  create table t (a INT)"],
            [true, "DROP TABLE t"],
            [true, "RENAME TABLE t TO u"],
            [true, "TRUNCATE t"],
            [true, "USE other_db"],
            [true, "/* SELECT */ ALTER TABLE t ADD c INT"],
            [true, "/*!50700 ALTER TABLE t ADD c INT */"],

            // statements that can run DDL from inside
            [true, "SET STATEMENT max_statement_time=10 FOR ALTER TABLE t ADD c INT"],
            [true, "EXECUTE IMMEDIATE 'ALTER TABLE t ADD c INT'"],
            [true, "IF 1 THEN ALTER TABLE t ADD c INT; END IF"],
            [true, "CALL upgrade_tables()"],

            // a listed word has to be the whole word
            [true, "SELECTED"],
        ];
        return array_combine(array_column($queries, 1), $queries);
    }

    public function testUseClearsCacheButIndexHintsDont(): void
    {
        self::$conn->update('enc_cache_a', ['label' => 'alpha'], ['num' => 1]);
        self::$conn->selectOne('enc_cache_a', ['num' => 1]);

        self::$conn->query("SELECT num FROM ::enc_cache_a USE INDEX (PRIMARY) WHERE num = ?", 1);
        self::$conn->query("SELECT num FROM ::enc_cache_a USE KEY (PRIMARY) WHERE num = ?", 1);
        $this->assertNotSame([], self::$conn->mysqli->encryptedColumnsCache, 'Index hints must keep the read cache');
        $this->assertNotSame([], self::$conn->mysqli->writeColumnsCache, 'Index hints must keep the write cache');

        // The caches are keyed by table name alone, so after USE the same name can be a different table
        $database = self::$configDefaults['database'];
        self::$conn->query("USE `$database`");
        $this->assertSame([], self::$conn->mysqli->encryptedColumnsCache, 'USE must clear the read cache');
        $this->assertSame([], self::$conn->mysqli->writeColumnsCache, 'USE must clear the write cache');
    }

    /**
     * @dataProvider provideDdlBehindComments
     */
    public function testDdlBehindCommentRefreshesCache(string $suffix, string $ddlTemplate): void
    {
        // Same flow as testDdlThroughQueryRefreshesCache, with the ALTER behind a comment
        $table = "test_enc_cache_$suffix";
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE $table (num INT PRIMARY KEY, secret BLOB)");
        self::$conn->insert("enc_cache_$suffix", ['num' => 1, 'secret' => 'plain-while-blob']);

        self::$conn->query(str_replace('{table}', $table, $ddlTemplate));
        self::$conn->insert("enc_cache_$suffix", ['num' => 2, 'secret' => 'encrypted-after-alter']);

        $raw = self::$conn->mysqli->query("SELECT secret FROM $table WHERE num = 2")->fetch_row()[0];
        $this->assertNotSame('encrypted-after-alter', $raw, 'Write after ALTER must encrypt');
    }

    public function testInvisibleColumnIsEncrypted(): void
    {
        // SELECT * leaves out INVISIBLE columns (MySQL 8.0.23+, MariaDB 10.3+), so writes look columns up by name
        try {
            self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_inv (num INT PRIMARY KEY, token MEDIUMBLOB INVISIBLE)");
        } catch (mysqli_sql_exception) {
            $this->markTestSkipped('This server has no invisible columns');
        }

        self::$conn->insert('enc_cache_inv', ['num' => 1, 'token' => 'inserted-secret']);
        $raw = self::$conn->mysqli->query("SELECT token FROM test_enc_cache_inv WHERE num = 1")->fetch_row()[0];
        $this->assertNotSame('inserted-secret', $raw, 'Insert into an invisible MEDIUMBLOB must encrypt');

        self::$conn->update('enc_cache_inv', ['Token' => 'updated-secret'], ['num' => 1]);
        $raw = self::$conn->mysqli->query("SELECT token FROM test_enc_cache_inv WHERE num = 1")->fetch_row()[0];
        $this->assertNotSame('updated-secret', $raw, 'Update with a different-case key must encrypt too');

        $row = self::$conn->queryOne("SELECT token FROM ::enc_cache_inv WHERE num = :num", [':num' => 1])->toArray();
        $this->assertSame('updated-secret', $row['token'], 'Naming the column in a query decrypts it');
    }

    public static function provideDdlBehindComments(): array
    {
        // Full table names, not ::, since a placeholder inside /* */ throws
        return [
            'block comment first'  => ['ddl_block', "/* migration */ ALTER TABLE {table} MODIFY secret MEDIUMBLOB"],
            'line comment first'   => ['ddl_dash', "-- migration\nALTER TABLE {table} MODIFY secret MEDIUMBLOB"],
            'hash comment first'   => ['ddl_hash', "# migration\nALTER TABLE {table} MODIFY secret MEDIUMBLOB"],
            'versioned comment'    => ['ddl_versioned', "/*! ALTER TABLE {table} MODIFY secret MEDIUMBLOB */"],
        ];
    }

    public function testReconnectClearsCache(): void
    {
        $conn = new Connection(array_merge(self::$configDefaults, ['encryptionKey' => 'lifecycle-key']));
        $conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_life (num INT PRIMARY KEY, secret MEDIUMBLOB)");
        $conn->insert('enc_cache_life', ['num' => 1, 'secret' => 'cached']);

        $conn->selectOne('enc_cache_life', ['num' => 1]);

        $this->assertNotSame([], $conn->mysqli->encryptedColumnsCache, 'Select must populate the read cache');
        $this->assertNotSame([], $conn->mysqli->writeColumnsCache, 'Insert must populate the write cache');

        // Schema can change while disconnected, so both must reset for a clean reconnect
        $conn->disconnect();
        $conn->connect();
        $this->assertSame([], $conn->mysqli->encryptedColumnsCache, 'Reconnect must start with no cached column lists');
        $this->assertSame([], $conn->mysqli->writeColumnsCache, 'Reconnect must start with no cached write columns');
    }

    public function testUnkeyedConnectionPassesRawBytesThrough(): void
    {
        // Without encryptionKey nothing is cached and MEDIUMBLOB values come back as stored
        $conn = new Connection(self::$configDefaults);
        $conn->mysqli->query("CREATE TEMPORARY TABLE test_enc_cache_nokey (num INT PRIMARY KEY, data MEDIUMBLOB)");
        $conn->mysqli->query("INSERT INTO test_enc_cache_nokey VALUES (1, 'raw-bytes-as-stored')");

        try {
            for ($i = 1; $i <= 2; $i++) {
                $row = $conn->selectOne('enc_cache_nokey', ['num' => 1])->toArray();
                $this->assertSame('raw-bytes-as-stored', $row['data'], "Select #$i should return stored bytes unchanged");
            }
        } finally {
            $conn->disconnect();
        }
    }
}
