<?php
/** @noinspection PhpUnhandledExceptionInspection */
/** @noinspection SqlResolve */
/** @noinspection SqlNoDataSourceInspection */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Security;

use InvalidArgumentException;
use Itools\ZenDB\DB;
use Itools\ZenDB\Tests\BaseTestCase;

/**
 * Tests for SQL injection prevention
 *
 * @covers \Itools\ZenDB\ConnectionInternals::assertSafeTemplate
 */
class SqlInjectionPreventionTest extends BaseTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::createDefaultConnection();
        self::resetTestTables();
    }

    //region Value-Based Injection Prevention

    public function testInjectionViaStringValueEscaped(): void
    {
        // Attempt SQL injection via value - should be safely escaped
        $maliciousInput = "'; DROP TABLE test_users; --";
        $result = DB::query("SELECT * FROM ::users WHERE name = ?", $maliciousInput);

        // Query should execute safely with no results (no one named that)
        $this->assertCount(0, $result);

        // Verify table still exists and all rows intact
        $this->assertSame(20, DB::count('users'));
    }

    public function testInjectionViaIntegerValue(): void
    {
        // Even if someone passes string to integer column, it's safely escaped
        // MySQL does type coercion, so "1 OR 1=1" becomes integer 1
        // This is MySQL's behavior, not a security issue since the string is escaped
        $result = DB::query("SELECT * FROM ::users WHERE num = ?", "1 OR 1=1");
        $this->assertCount(1, $result);
    }

    //endregion
    //region Template Validation

    public function testSingleQuoteInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Quotes not allowed in template");

        DB::query("SELECT * FROM ::users WHERE name = 'John'");
    }

    public function testDoubleQuoteInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Quotes not allowed in template");

        DB::query('SELECT * FROM ::users WHERE name = "John"');
    }

    public function testStandaloneNumberInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Standalone number in template");

        DB::query("SELECT * FROM ::users WHERE num = 1");
    }

    public function testBackslashInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Backslashes not allowed in template");

        DB::query("SELECT * FROM ::users WHERE name = \\?");
    }

    public function testNullByteInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("NULL character not allowed in template");

        DB::query("SELECT * FROM ::users WHERE name = ?\x00");
    }

    public function testCtrlZInTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("CTRL-Z character not allowed in template");

        DB::query("SELECT * FROM ::users WHERE name = ?\x1a");
    }

    //endregion
    //region Empty String Literals

    public function testEmptySingleQuoteLiteralsAllowed(): void
    {
        $result = DB::query("SELECT * FROM ::users WHERE name != ''");
        $this->assertCount(20, $result);
    }

    public function testEmptyDoubleQuoteLiteralsAllowed(): void
    {
        $result = DB::query('SELECT * FROM ::users WHERE name != ""');
        $this->assertCount(20, $result);
    }

    public function testMultipleEmptyLiteralsAllowed(): void
    {
        $result = DB::query("SELECT * FROM ::users WHERE name != '' AND city != ''");
        $this->assertCount(20, $result);
    }

    public function testNonEmptySingleQuotesStillThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Quotes not allowed in template");
        DB::query("SELECT * FROM ::users WHERE name = 'John'");
    }

    public function testNonEmptyDoubleQuotesStillThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Quotes not allowed in template");
        DB::query('SELECT * FROM ::users WHERE name = "John"');
    }

    public function testUnmatchedQuoteStillThrows(): void
    {
        // Odd number of quotes - stripping '' leaves a lone ' that the check catches
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Quotes not allowed in template");
        DB::query("SELECT * FROM ::users WHERE name != '''");
    }

    //endregion
    //region Allowed Patterns

    public function testColumnNamesWithNumbersAllowed(): void
    {
        // Column names like col1, user2 in SQL should not trigger false positives
        // The existing users table has 'num' column (contains a number in name)
        // SELECT with column names that have numbers should work
        $result = DB::select('users', 'ORDER BY num LIMIT 3');
        $this->assertCount(3, $result);
    }

    public function testTrailingLimitNumberAllowed(): void
    {
        // LIMIT 5 at end of query should be allowed
        $result = DB::query("SELECT * FROM ::users LIMIT 5");
        $this->assertCount(5, $result);
    }

    public function testLeadingSelectOneFromAllowed(): void
    {
        // The existence check: SELECT 1 FROM as the first words of the template, sent to MySQL as written
        $this->assertCount(1, DB::query("SELECT 1 FROM ::users WHERE num = ?", 3));
        $this->assertSame('SELECT 1 FROM test_users WHERE num = 3', DB::$mysqli->lastQuery);
        $this->assertTrue(DB::queryOne("SELECT 1 FROM ::users WHERE num = ?", 3)->isNotEmpty());
        $this->assertTrue(DB::queryOne("SELECT 1 FROM ::users WHERE num = ?", 999)->isEmpty());

        // SELECT, 1 and FROM on separate lines
        $this->assertCount(1, DB::query("SELECT\n    1\nFROM ::users WHERE num = ?", 3));

        // In a subquery the 1 still throws (provideInvalidTemplates); SELECT TRUE is what the docs say to write there.
        // ::employees is a regular table: MySQL can't reference a TEMPORARY table like ::users twice in one query
        $this->assertCount(6, DB::query("SELECT * FROM ::employees e WHERE EXISTS (SELECT TRUE FROM ::employees WHERE id = e.id)"));
    }

    public function testOffsetNumberAllowed(): void
    {
        // LIMIT with OFFSET should work
        $result = DB::query("SELECT * FROM ::users ORDER BY num LIMIT 5");
        $this->assertCount(5, $result);
        $this->assertSame(1, $result->first()->get('num')->value());
    }

    public function testTablePrefixWithNumbers(): void
    {
        // Table prefix with numbers should work
        $result = DB::query("SELECT COUNT(*) as cnt FROM ::users");
        $this->assertSame(20, (int) $result->first()->get('cnt')->value());
    }

    public function testIdentifiersStartingWith0xOr0bAllowed(): void
    {
        // Identifiers like `0boxes` or `0x_rate` start with 0x/0b but are not numeric literals
        $result = DB::query("SELECT num AS `0boxes`, num AS `0x_rate` FROM ::users ORDER BY num LIMIT 1");
        $this->assertSame(1, (int) $result->first()->get('0boxes')->value());
        $this->assertSame(1, (int) $result->first()->get('0x_rate')->value());
    }

    //endregion
    //region Identifier Injection Prevention

    public function testIdentifierWithSqlInjectionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid backtick identifier");

        // Attempt to inject via identifier
        DB::query("SELECT * FROM `?`", "users; DROP TABLE users; --");
    }

    public function testIdentifierWithSemicolonThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid backtick identifier");

        DB::query("SELECT * FROM `?`", "users;");
    }

    public function testIdentifierWithCommentThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid backtick identifier");

        DB::query("SELECT * FROM `?`", "users -- ");
    }

    public function testPlaceholderInsideBlockCommentThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Placeholders are not supported inside /* */ comments");

        // A value containing */ would close the comment: /* req: '*/ UNION ... -- ' */
        DB::query("SELECT * FROM ::users /* req: ? */", "*/ UNION SELECT isAdmin FROM ::users -- ");
    }

    public function testPlaceholderInsideUnterminatedBlockCommentThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Placeholders are not supported inside /* */ comments");

        DB::query("SELECT * FROM ::users /* trailing note: ?", "*/ OR 1=1 -- ");
    }

    public function testNamedPlaceholderInsideBlockCommentThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Placeholders are not supported inside /* */ comments");

        DB::query("SELECT * FROM ::users /* tag :note */ WHERE status = :status", [':note' => 'x', ':status' => 'Active']);
    }

    public function testPlaceholderInsideBlockCommentThrowsWhenCommentJoinsAnotherName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Placeholders are not supported inside /* */ comments");

        // Removing the comments without a space would turn :/**/dummy into :dummy, so the
        // placeholder counts would match and :note would expand inside the first comment
        DB::query("SELECT TRUE AS a /* :note */ # :/**/dummy", [':note' => '*/, 12345 AS marker #']);
    }

    public function testBlockCommentWithoutPlaceholderAllowed(): void
    {
        // A comment with no placeholder inside must still run.
        $result = DB::query("SELECT * FROM ::users /* cached lookup */ WHERE status = :status", [':status' => 'Active']);
        $this->assertGreaterThan(0, count($result));
    }

    public function testPlaceholderAfterBlockCommentAllowed(): void
    {
        // Placeholder is outside the comment, so it expands normally.
        $result = DB::query("SELECT * FROM ::users /* listing query */ WHERE status = ?", "Active");
        $this->assertGreaterThan(0, count($result));
    }

    //endregion
    //region Comprehensive Attack Vectors

    /**
     * @dataProvider provideInjectionAttempts
     */
    public function testInjectionAttemptsSafelyHandled(string $description, string $maliciousValue): void
    {
        // All these attempts should be safely handled via escaping
        $result = DB::query("SELECT * FROM ::users WHERE name = ?", $maliciousValue);

        // Escaped, the payload is a literal name that matches no rows.
        // Unescaped, the OR-true payloads match all 20 rows and fail here.
        $this->assertCount(0, $result, "Failed: $description");

        // Verify we can still query the table (it wasn't dropped)
        $this->assertSame(20, DB::count('users'), "Table destroyed or rows lost after: $description");
    }

    public static function provideInjectionAttempts(): array
    {
        return [
            'basic union'            => ['Basic UNION', "' UNION SELECT * FROM test_users --"],
            'or true'                => ['OR 1=1', "' OR '1'='1"],
            'comment out'            => ['Comment out', "admin'--"],
            'semicolon'              => ['Multiple statements', "'; DELETE FROM test_users; --"],
            'drop table'             => ['DROP TABLE', "'; DROP TABLE test_users; --"],
            'update injection'       => ['UPDATE injection', "'; UPDATE test_users SET isAdmin=1; --"],
            'stacked queries'        => ['Stacked queries', "a'; SELECT * FROM test_users WHERE '1'='1"],
            'hex encoding'           => ['Hex encoding', "0x27204f52202731273d2731"],
            'null byte'              => ['NULL byte injection', "test\x00' OR '1'='1"],
            'unicode normalization'  => ['Unicode', "test\u{0027} OR 1=1 --"],
        ];
    }

    /**
     * @dataProvider provideInvalidTemplates
     */
    public function testInvalidTemplatesRejected(string $expectedMessage, string $template): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        DB::query($template, 1);
    }

    public static function provideInvalidTemplates(): array
    {
        // [expected message fragment, template]
        return [
            'hardcoded string'         => ["Quotes not allowed in template",          "SELECT * FROM ::users WHERE name = 'admin'"],
            'hardcoded number'         => ["Standalone number in template",           "SELECT * FROM ::users WHERE num = 1"],
            'concatenated'             => ["Standalone number in template",           'SELECT * FROM ::users WHERE num = ' . '5'],
            'hex literal'              => ["Numeric literal 0xDEAD in template",      'SELECT * FROM ::users WHERE num = 0xDEAD'],
            'binary literal'           => ["Numeric literal 0b1010 in template",      'SELECT * FROM ::users WHERE num = 0b1010'],
            'scientific literal'       => ["Numeric literal 1e10 in template",        'SELECT * FROM ::users WHERE num = 1e10'],

            // SELECT 1 FROM is only allowed as the first words of the template
            'SELECT in comment, LIMIT' => ["Standalone number in template",           "SELECT * FROM ::users LIMIT #SELECT\n1 PROCEDURE ANALYSE()"],
            'SELECT in comment, list'  => ["Standalone number in template",           "SELECT TRUE, #SELECT\n1 FROM DUAL"],
            'SELECT 1 FROM, subquery'  => ["Standalone number in template",           "SELECT * FROM ::users u WHERE EXISTS (SELECT 1 FROM ::users WHERE num = u.num)"],
            'SELECT 1 FROM, twice'     => ["Standalone number in template",           "SELECT 1 FROM ::users UNION SELECT 1 FROM ::users"],
            'SELECT 1 FROM + number'   => ["Standalone number in template",           "SELECT 1 FROM ::users WHERE num = 7"],
            'SELECT 1, no FROM'        => ["Standalone number in template",           "SELECT 1"],
            'SELECT 1.5x'              => ["Standalone number in template",           "SELECT 1.5x FROM ::users"],
            'SELECT 1 * column'        => ["Standalone number in template",           "SELECT 1 * num FROM ::users"],
        ];
    }

    //endregion
}
