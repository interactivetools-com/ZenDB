<?php
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Replay;

use Itools\ZenDB\Connection;
use Itools\ZenDB\MysqliResultReplay;
use Itools\ZenDB\MysqliWrapperReplay;
use Itools\ZenDB\Tests\BaseTestCase;
use Itools\ZenDB\Tests\Support\Replay\MysqliWrapperRecorder;
use Itools\ZenDB\Tests\Support\Replay\MysqliWrapperReplayScoped;
use Itools\ZenDB\Tests\Support\Replay\QueryCorpus;
use Itools\ZenDB\Tests\Support\Replay\ReplayScope;
use RuntimeException;
use mysqli_sql_exception;

class ReplayTest extends BaseTestCase
{
    //region MysqliResultReplay

    private static function sampleResult(): MysqliResultReplay
    {
        $fields = [['name' => 'id'], ['name' => 'title']];
        $rows   = [[1, 'first'], [2, 'second'], [3, 'third']];
        return new MysqliResultReplay($fields, $rows);
    }

    public function testFetchAllAssoc(): void
    {
        $expected = [
            ['id' => 1, 'title' => 'first'],
            ['id' => 2, 'title' => 'second'],
            ['id' => 3, 'title' => 'third'],
        ];
        $this->assertSame($expected, self::sampleResult()->fetch_all(MYSQLI_ASSOC));
    }

    public function testFetchAllNumIsTheDefault(): void
    {
        $this->assertSame([[1, 'first'], [2, 'second'], [3, 'third']], self::sampleResult()->fetch_all());
    }

    public function testFieldCountAndNumRowsAreRealProperties(): void
    {
        $result = self::sampleResult();
        $this->assertSame(2, $result->field_count);
        $this->assertSame(3, $result->num_rows);
    }

    public function testFetchRowAdvancesCursorThenReturnsNull(): void
    {
        $result = self::sampleResult();
        $this->assertSame([1, 'first'], $result->fetch_row());
        $this->assertSame(['id' => 2, 'title' => 'second'], $result->fetch_assoc());
        $this->assertSame([3, 'third'], $result->fetch_row());
        $this->assertNull($result->fetch_row());
    }

    public function testDataSeek(): void
    {
        $result = self::sampleResult();
        $this->assertTrue($result->data_seek(2));
        $this->assertSame([3, 'third'], $result->fetch_row());
        $this->assertFalse($result->data_seek(3));
    }

    public function testDuplicateColumnNamesAreLastWinsInAssoc(): void
    {
        // Matches native mysqli_result for e.g. SELECT a.id, b.id
        $result = new MysqliResultReplay([['name' => 'id'], ['name' => 'id']], [[1, 2]]);
        $this->assertSame([0 => 1, 'id' => 2, 1 => 2], $result->fetch_array(MYSQLI_BOTH));
    }

    public function testFetchFieldsAndFreeAreSafe(): void
    {
        $result = self::sampleResult();
        $this->assertSame('title', $result->fetch_fields()[1]->name);
        $result->free();     // no live result behind the object; must be a safe no-op
        $this->assertSame([1, 'first'], $result->fetch_row());
    }

    //endregion
    //region MysqliWrapperReplay

    public function testReplaysRowsOkAndErrorOutcomes(): void
    {
        $wrapper = new MysqliWrapperReplay([
            'meta'    => ['server_info' => '8.0.99-test'],
            'queries' => [
                'SELECT id FROM t'          => [['type' => 'rows', 'fields' => [['name' => 'id']], 'rows' => [[7]], 'insert_id' => 0, 'affected_rows' => 1]],
                'INSERT INTO t () VALUES ()' => [['type' => 'ok', 'insert_id' => 8, 'affected_rows' => 1]],
                'SELECT bad'                => [['type' => 'error', 'errno' => 1054, 'sqlstate' => '42S22', 'message' => "Unknown column 'bad' in 'field list'"]],
            ],
        ]);

        $this->assertSame([['id' => 7]], $wrapper->query('SELECT id FROM t')->fetch_all(MYSQLI_ASSOC));

        $this->assertTrue($wrapper->query('INSERT INTO t () VALUES ()'));
        $this->assertSame(8, $wrapper->insert_id);
        $this->assertSame(1, $wrapper->affected_rows);
        $this->assertSame('8.0.99-test', $wrapper->server_info);

        try {
            $wrapper->query('SELECT bad');
            $this->fail('Expected mysqli_sql_exception');
        } catch (mysqli_sql_exception $e) {
            $this->assertSame(1054, $e->getCode());
            $this->assertSame('42S22', $e->getSqlState());
        }
    }

    public function testOutcomeQueueAdvancesThenLastOneSticks(): void
    {
        $wrapper = new MysqliWrapperReplay([
            'queries' => ['INSERT INTO t () VALUES ()' => [
                ['type' => 'ok', 'insert_id' => 1, 'affected_rows' => 1],
                ['type' => 'ok', 'insert_id' => 2, 'affected_rows' => 1],
            ]],
        ]);

        foreach ([1, 2, 2] as $expectedId) {   // queue advances, then the last outcome sticks
            $wrapper->query('INSERT INTO t () VALUES ()');
            $this->assertSame($expectedId, $wrapper->insert_id);
        }
    }

    public function testUnknownQueryThrowsWithReRecordHint(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Re-record');
        (new MysqliWrapperReplay([]))->query('SELECT missing');
    }

    public function testDdlClearsCachedColumnTypes(): void
    {
        $ok      = [['type' => 'ok', 'insert_id' => 0, 'affected_rows' => 0]];
        $wrapper = new MysqliWrapperReplay([
            'queries' => ['UPDATE t SET a = 1' => $ok, 'ALTER TABLE t MODIFY a MEDIUMBLOB' => $ok],
            'multi'   => ['SELECT 1; SELECT 2' => [[true, false]]],
        ]);

        foreach (['query' => 'ALTER TABLE t MODIFY a MEDIUMBLOB', 'multi_query' => 'SELECT 1; SELECT 2'] as $method => $sql) {
            $wrapper->encryptedColumnsCache = ['t' => []];
            $wrapper->writeColumnsCache     = ['t' => ['a' => false]];

            $wrapper->query('UPDATE t SET a = 1');
            $this->assertSame(['t' => []], $wrapper->encryptedColumnsCache, 'A write must keep the caches');

            $wrapper->$method($sql);
            $this->assertSame([], $wrapper->encryptedColumnsCache, "$method() must clear the read cache");
            $this->assertSame([], $wrapper->writeColumnsCache, "$method() must clear the write cache");
        }
    }

    /**
     * A Connection to database "replay_db" that replays $queries (query text => recorded outcomes).
     */
    private static function replayConnection(array $queries): Connection
    {
        $factoryBefore                    = Connection::$mysqliWrapperFactory;
        Connection::$mysqliWrapperFactory = static fn(?callable $queryLogger): MysqliWrapperReplay => new MysqliWrapperReplay(['queries' => $queries], $queryLogger);
        try {
            return new Connection(['hostname' => 'no-such-host', 'username' => 'nobody', 'password' => '', 'database' => 'replay_db']);
        } finally {
            Connection::$mysqliWrapperFactory = $factoryBefore;
        }
    }

    /**
     * The recorded outcome of a GET_LOCK() or RELEASE_LOCK() query that returned $value.
     */
    private static function lockOutcome(?int $value): array
    {
        return [['type' => 'rows', 'fields' => [['name' => 'result']], 'rows' => [[$value]], 'insert_id' => 0, 'affected_rows' => 1]];
    }

    public function testNamedLocksReplayFromTheCorpusAndThrowWithoutARecording(): void
    {
        $db = self::replayConnection([
            "SELECT GET_LOCK('replay_db..import', 0)"  => self::lockOutcome(1),
            "SELECT RELEASE_LOCK('replay_db..import')" => self::lockOutcome(1),
        ]);

        $heldInside = null;
        $ran        = $db->withLock('import', function () use ($db, &$heldInside) {
            $heldInside = $db->mysqli->heldLocks;
        });
        $this->assertTrue($ran);
        $this->assertSame(['replay_db..import' => ['name' => 'import', 'count' => 1]], $heldInside);
        $this->assertSame([], $db->mysqli->heldLocks);

        try {
            $db->getLock('not_recorded');
            $this->fail('Expected RuntimeException for a lock the corpus has no recording for');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Replay corpus has no recording for query: SELECT GET_LOCK('replay_db..not_recorded', 0)", $e->getMessage());
        }
        $db->disconnect();
    }

    public function testGetLockThrowsWhenGetLockReturnsNull(): void
    {
        $db = self::replayConnection(["SELECT GET_LOCK('replay_db..<b>import</b>', 0)" => self::lockOutcome(null)]);

        try {
            $db->getLock('<b>import</b>');
            $this->fail('Expected RuntimeException for a NULL from GET_LOCK()');
        } catch (RuntimeException $e) {
            $this->assertSame("getLock(): GET_LOCK() returned NULL for lock `<b>import</b>`. MySQL returns NULL when it runs out of memory or the query is killed.", $e->getMessage());
        }
        $this->assertSame([], $db->mysqli->heldLocks);
        $db->disconnect();
    }

    public function testClosingTheReplayWrapperEmptiesTheHeldLocksList(): void
    {
        $db = self::replayConnection(["SELECT GET_LOCK('replay_db..import', 0)" => self::lockOutcome(1)]);
        $db->getLock('import');

        $db->mysqli->close();

        $this->assertSame([], $db->mysqli->heldLocks);
        $db->disconnect(); // throws while a lock is listed
        $this->assertFalse($db->isConnected());
    }

    public function testReplaysMultiQuerySequence(): void
    {
        $wrapper = new MysqliWrapperReplay(['multi' => ['SELECT 1; SELECT 2' => [[true, false]]]]);

        $this->assertFalse($wrapper->more_results());
        $this->assertTrue($wrapper->multi_query('SELECT 1; SELECT 2'));
        $this->assertTrue($wrapper->more_results());
        $this->assertTrue($wrapper->next_result());
        $this->assertFalse($wrapper->next_result());
        $this->assertFalse($wrapper->more_results());
        $this->assertFalse($wrapper->next_result());   // drained, keeps returning false
    }

    //endregion
    //region MysqliWrapperReplayScoped

    public function testScopedReplayServesEachScopeItsOwnOutcomes(): void
    {
        $sql     = 'SELECT COUNT(*) FROM t';
        $wrapper = new MysqliWrapperReplayScoped(['scopes' => [
            'FooTest::testA' => ['queries' => [$sql => [['type' => 'ok', 'insert_id' => 0, 'affected_rows' => 111]]]],
            'FooTest::testB' => ['queries' => [$sql => [['type' => 'ok', 'insert_id' => 0, 'affected_rows' => 222]]]],
        ]]);

        $originalScope = ReplayScope::$current;
        try {
            // Same SQL, different scope, different recording - and order doesn't matter
            ReplayScope::$current = 'FooTest::testB';
            $wrapper->query($sql);
            $this->assertSame(222, $wrapper->affected_rows);

            ReplayScope::$current = 'FooTest::testA';
            $wrapper->query($sql);
            $this->assertSame(111, $wrapper->affected_rows);
        } finally {
            ReplayScope::$current = $originalScope;
        }
    }

    public function testScopedReplayNamesTheScopeInUnknownQueryError(): void
    {
        $wrapper       = new MysqliWrapperReplayScoped([]);
        $originalScope = ReplayScope::$current;
        try {
            ReplayScope::$current = 'FooTest::testA';
            $wrapper->query('SELECT missing');
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("under 'FooTest::testA'", $e->getMessage());
        } finally {
            ReplayScope::$current = $originalScope;
        }
    }

    //endregion
    //region Record → replay round trip (needs live MySQL)

    public function testRecordThenReplayReturnsIdenticalData(): void
    {
        self::requiresLiveMysql();

        $c      = self::$configDefaults;
        $corpus = new QueryCorpus();

        // Record against the live server
        $recorder = new MysqliWrapperRecorder($corpus);
        $recorder->real_connect($c['hostname'], $c['username'], $c['password'], $c['database']);
        $recorder->set_charset('utf8mb4');
        $recorder->query("CREATE TEMPORARY TABLE replay_roundtrip (id INT AUTO_INCREMENT PRIMARY KEY, txt VARCHAR(50))");
        $recorder->query("INSERT INTO replay_roundtrip (txt) VALUES ('O\\'Brien')");
        $liveInsertId = $recorder->insert_id;
        $liveRows     = $recorder->query("SELECT id, txt FROM replay_roundtrip")->fetch_all(MYSQLI_ASSOC);
        $liveErrno    = 0;
        try {
            $recorder->query("SELECT * FROM replay_roundtrip_missing");
        } catch (mysqli_sql_exception $e) {
            $liveErrno = $e->getCode();
        }
        $recorder->close();

        // Replay from the corpus, no server involved; same test = same scope as the recording
        $replayer = new MysqliWrapperReplayScoped($corpus->toArray());
        $replayer->real_connect('no-such-host', 'nobody', 'wrong');
        $this->assertTrue($replayer->query("CREATE TEMPORARY TABLE replay_roundtrip (id INT AUTO_INCREMENT PRIMARY KEY, txt VARCHAR(50))"));
        $this->assertTrue($replayer->query("INSERT INTO replay_roundtrip (txt) VALUES ('O\\'Brien')"));
        $this->assertSame($liveInsertId, $replayer->insert_id);
        $this->assertSame($liveRows, $replayer->query("SELECT id, txt FROM replay_roundtrip")->fetch_all(MYSQLI_ASSOC));
        try {
            $replayer->query("SELECT * FROM replay_roundtrip_missing");
            $this->fail('Expected the recorded error to replay');
        } catch (mysqli_sql_exception $e) {
            $this->assertSame($liveErrno, $e->getCode());
        }
    }

    public function testRecorderReturnsTheRewoundNativeResult(): void
    {
        self::requiresLiveMysql();

        $c        = self::$configDefaults;
        $recorder = new MysqliWrapperRecorder(new QueryCorpus());
        $recorder->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1);   // native ints, like ZenDB connections
        $recorder->real_connect($c['hostname'], $c['username'], $c['password'], $c['database']);

        // Recording fetches the rows to capture them; the caller must still see them all
        $this->assertSame([['n' => 1]], $recorder->query("SELECT 1 AS n")->fetch_all(MYSQLI_ASSOC));
        $recorder->close();
    }

    public function testCorpusSaveWritesLoadableFile(): void
    {
        $corpus       = new QueryCorpus();
        $corpus->meta = ['server_info' => '8.0.99-test'];
        $corpus->addOutcome('SomeTest::testSomething', "SELECT 'O\\'Brien'", ['type' => 'rows', 'fields' => [['name' => 'v']], 'rows' => [["O'Brien"]], 'insert_id' => 0, 'affected_rows' => 1]);
        $corpus->addMulti('SomeTest::testSomething', 'SELECT 1; SELECT 2', [true, false]);

        $path = tempnam(sys_get_temp_dir(), 'zendb-corpus-');
        try {
            $corpus->save($path);
            $this->assertSame($corpus->toArray(), require $path);
        } finally {
            unlink($path);
        }
    }

    /**
     * Pins MysqliWrapperReplay's PHP escape byte-identical to the live utf8mb4
     * real_escape_string(): every single byte 0-255, plus multi-byte UTF-8.
     */
    public function testEscapeMatchesLiveRealEscapeString(): void
    {
        self::requiresLiveMysql();

        $live   = self::createDefaultConnection()->mysqli;
        $replay = new MysqliWrapperReplay([]);

        for ($byte = 0; $byte < 256; $byte++) {
            $char = chr($byte);
            $this->assertSame($live->real_escape_string($char), $replay->real_escape_string($char), 'byte 0x' . dechex($byte));
        }

        foreach (["O'Brien", 'C:\\path\\"file"', "line1\nline2\r\ttab", "a\0b\x1ac", 'café ☕ 中文 𝔘nicode', ''] as $string) {
            $this->assertSame($live->real_escape_string($string), $replay->real_escape_string($string), $string);
        }
    }

    //endregion
}
