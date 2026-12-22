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
