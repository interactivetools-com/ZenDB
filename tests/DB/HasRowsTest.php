<?php
/** @noinspection PhpUnhandledExceptionInspection */
/** @noinspection SqlNoDataSourceInspection */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\DB;

use InvalidArgumentException;
use Itools\ZenDB\DB;
use Itools\ZenDB\Tests\BaseTestCase;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for DB::hasRows()
 *
 * @covers \Itools\ZenDB\Connection::hasRows
 */
class HasRowsTest extends BaseTestCase
{
    public static function setUpBeforeClass(): void
    {
        DB::disconnect();
        DB::connect(self::$configDefaults);
        self::resetTestTables();
    }

    //region Matching

    /**
     * Each WHERE runs through count() too: hasRows() is true exactly when count() isn't 0.
     */
    #[DataProvider('whereProvider')]
    public function testAgreesWithCount(bool $expected, array|string $whereEtc, array $params = []): void
    {
        $this->assertSame($expected, DB::hasRows('users', $whereEtc, ...$params));
        $this->assertSame($expected, DB::count('users', $whereEtc, ...$params) > 0);
    }

    public static function whereProvider(): array
    {
        return [
            'array, one match'               => [true, ['num' => 1]],
            'array, many matches'            => [true, ['status' => 'Active']],
            'array, no match'                => [false, ['num' => 9999]],
            'array, every condition matches' => [true, ['num' => 1, 'status' => 'Active']],
            'array, one condition fails'     => [false, ['num' => 1, 'status' => 'Nope']],
            'array, null is IS NULL'         => [true, ['isAdmin' => null]],
            'array, a list is IN'            => [true, ['num' => [9999, 1]]],
            'array, an empty list'           => [false, ['num' => []]],
            'positional placeholders'        => [true, "age > ? AND status = ?", [30, 'Active']],
            'named placeholders'             => [false, "age > :age", [[':age' => 200]]],
            'column name as a placeholder'   => [true, "`:column` = :value", [[':column' => 'status', ':value' => 'Active']]],
            'leading WHERE'                  => [true, "WHERE num = ?", [1]],
            'empty string'                   => [true, ""],
            'GROUP BY, no rows match'        => [false, "status = ? GROUP BY status", ['Nope']],
            'HAVING keeps the group'         => [true, "status = ? HAVING COUNT(*) > ?", ['Active', 1]],
            'HAVING excludes the group'      => [false, "status = ? HAVING COUNT(*) > ?", ['Active', 100]],
            'ends in a -- comment'           => [true, "num = ? -- the first user", [1]],
            'ends in a # comment'            => [false, "num = ? # nobody", [9999]],
        ];
    }

    /**
     * Clauses that count() refuses, so there's no count to compare with.
     */
    public function testOrderByLimitAndOffset(): void
    {
        $this->assertTrue(DB::hasRows('users', "status = ? ORDER BY name", 'Active'));
        $this->assertTrue(DB::hasRows('users', "status = ? LIMIT 5", 'Active'));
        $this->assertTrue(DB::hasRows('users', "ORDER BY num LIMIT ? OFFSET ?", 1, 19)); // row 20 of 20
        $this->assertFalse(DB::hasRows('users', "ORDER BY num LIMIT ? OFFSET ?", 1, 20));
    }

    /**
     * hasRows() is true exactly when select() returns a row, whatever the server does with a clause
     * inside EXISTS. Runs with 0, 1 and 2 rows, because servers read the smallest tables while they
     * plan the query, and MyISAM and MEMORY keep an exact row count that InnoDB doesn't.
     *
     * LIMIT 0 isn't in the list: inside EXISTS, MySQL before 8.0.22 and MariaDB before 10.2.26,
     * 10.3.17 and 10.4.7 ignore it and answer as if it wasn't there.
     */
    #[DataProvider('tableTypeProvider')]
    public function testAgreesWithSelect(string $engine, bool $throughView): void
    {
        DB::$mysqli->query("DROP TABLE IF EXISTS test_has_rows_t");
        DB::$mysqli->query("CREATE TABLE test_has_rows_t (num INT PRIMARY KEY) ENGINE=$engine");
        DB::$mysqli->query("CREATE OR REPLACE VIEW test_has_rows_v AS SELECT num FROM test_has_rows_t");
        $table   = $throughView ? 'has_rows_v' : 'has_rows_t';
        $clauses = [
            ["", []],
            ["num > ?", [0]],
            ["num > ?", [1]],
            ["num > ?", [99]],
            ["num = ? OR num IS NULL", [2]],
            ["ORDER BY num DESC", []],
            ["LIMIT ?", [1]],
            ["LIMIT ? OFFSET ?", [5, 1]],
            ["ORDER BY num LIMIT ? OFFSET ?", [5, 2]],
            ["num > ? ORDER BY num LIMIT ? OFFSET ?", [0, 1, 1]],
            ["GROUP BY num", []],
            ["GROUP BY num HAVING COUNT(*) > ?", [0]],
            ["GROUP BY num HAVING COUNT(*) > ?", [1]],
            ["GROUP BY num LIMIT ? OFFSET ?", [5, 1]],
            ["num = ? FOR UPDATE", [1]],
            ["num = ? FOR UPDATE", [99]],
            ["num IN (SELECT num FROM ::has_rows_t WHERE num > ?)", [1]],
            ["NOT EXISTS (SELECT TRUE FROM ::has_rows_t t2 WHERE t2.num > `::$table`.num)", []],
            ["NOT EXISTS (SELECT TRUE FROM ::has_rows_t t2 WHERE t2.num >= `::$table`.num)", []],
        ];
        if (!$throughView) { // a view has no primary key, so no _rowid
            $clauses[] = ["`_rowid` = ?", [1]];
            $clauses[] = ["`_rowid` = ?", [99]];
        }

        try {
            $different = [];
            foreach ([0, 1, 2] as $rowCount) {
                if ($rowCount > 0) {
                    DB::insert('has_rows_t', ['num' => $rowCount]);
                }
                foreach ($clauses as [$whereEtc, $params]) {
                    $expected = DB::select($table, $whereEtc, ...$params)->isNotEmpty();
                    if (DB::hasRows($table, $whereEtc, ...$params) !== $expected) {
                        $different[] = "$rowCount rows, select() found " . ($expected ? 'some' : 'none') . ": " . DB::$mysqli->lastQuery;
                    }
                }
            }
            $this->assertSame([], $different);
        } finally {
            DB::$mysqli->query("DROP VIEW test_has_rows_v");
            DB::$mysqli->query("DROP TABLE test_has_rows_t");
        }
    }

    public static function tableTypeProvider(): array
    {
        return [
            'InnoDB'         => ['InnoDB', false],
            'MyISAM'         => ['MyISAM', false],
            'MEMORY'         => ['MEMORY', false],
            'view on InnoDB' => ['InnoDB', true],
            'view on MyISAM' => ['MyISAM', true],
        ];
    }

    public function testNoWhereChecksForAnyRow(): void
    {
        DB::$mysqli->query("CREATE TEMPORARY TABLE test_has_rows (num INT)");
        try {
            $this->assertFalse(DB::hasRows('has_rows'));

            DB::insert('has_rows', ['num' => null]);
            $this->assertTrue(DB::hasRows('has_rows'));
            $this->assertTrue(DB::hasRows('has_rows', []));
        } finally {
            DB::$mysqli->query("DROP TEMPORARY TABLE test_has_rows");
        }
    }

    public function testRawSqlWhere(): void
    {
        $this->assertTrue(DB::hasRows('users', DB::rawSql("num = 1")));
        $this->assertFalse(DB::hasRows('users', DB::rawSql("num = 9999")));
    }

    public function testSqlSentToTheServer(): void
    {
        DB::hasRows('users', ['num' => 1]);
        $this->assertSame("SELECT EXISTS(SELECT 1 FROM `test_users` WHERE `num` = 1\n)", DB::$mysqli->lastQuery);
    }

    public function testInstanceMethodUsesItsOwnTablePrefix(): void
    {
        $connection = DB::clone(['tablePrefix' => 'test_us']);
        $this->assertTrue($connection->hasRows('ers', ['num' => 1]));
    }

    //endregion
    //region Errors

    public function testMissingTableThrows(): void
    {
        $this->expectException(mysqli_sql_exception::class);
        $this->expectExceptionMessage("doesn't exist");
        DB::hasRows('no_such_table');
    }

    public function testInvalidTableNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid table name");
        DB::hasRows('users` WHERE 1 -- ');
    }

    public function testValueTypedIntoTheWhereThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Standalone number in template");
        DB::hasRows('users', "num = 1");
    }

    public function testNumericStringAsRecordNumberThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Numeric string `5` used as record number");
        DB::hasRows('users', '5');
    }

    /**
     * exists() is the name other libraries use, so the error says which two methods it could mean.
     */
    public function testExistsNamesTheMethodsToUse(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown static method: exists. Use DB::hasRows() to check for rows, or Table::exists() to check for a table");

        /** @noinspection PhpUndefinedMethodInspection */
        DB::exists('users');
    }

    //endregion
}
