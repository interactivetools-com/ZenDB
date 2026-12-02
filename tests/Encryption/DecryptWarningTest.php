<?php
/** @noinspection SqlNoDataSourceInspection */
/** @noinspection SqlResolve */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Encryption;

use Itools\ZenDB\Connection;
use Itools\ZenDB\Tests\BaseTestCase;

/**
 * Tests the one-warning-per-connection signal when MEDIUMBLOB values fail to decrypt.
 */
class DecryptWarningTest extends BaseTestCase
{
    private static Connection $conn;

    public static function setUpBeforeClass(): void
    {
        self::$conn = self::createDefaultConnection(['encryptionKey' => 'decrypt-warning-key']);

        // 'raw-bytes' is 9 bytes, not a multiple of the 16-byte AES block, so decryption always fails
        self::$conn->mysqli->query("DROP TEMPORARY TABLE IF EXISTS test_decrypt_warn");
        self::$conn->mysqli->query("CREATE TEMPORARY TABLE test_decrypt_warn (num INT PRIMARY KEY, token MEDIUMBLOB)");
        self::$conn->mysqli->query("INSERT INTO test_decrypt_warn VALUES (1, 'raw-bytes'), (2, 'more-raw-bytes')");
    }

    public function testDecryptFailureWarnsOncePerConnection(): void
    {
        [[$rows, $rowsAgain], $warnings] = $this->captureErrors(fn() => [
            self::$conn->select('decrypt_warn'),
            self::$conn->select('decrypt_warn'),
        ], E_USER_WARNING);

        // Fail-open: raw bytes pass through unchanged
        $this->assertCount(2, $rows);
        $this->assertSame('raw-bytes', $rows->first()->get('token')->value());
        $this->assertCount(2, $rowsAgain);

        // Four failed decrypts (2 rows x 2 queries), one warning
        $this->assertCount(1, $warnings, "One warning per connection, not one per row or per query");
        $this->assertStringContainsString("cannot decrypt MEDIUMBLOB column `token`", $warnings[0]);
    }

    public function testWarningFlagIsPerConnectionObject(): void
    {
        // Two independent connections; each gets its own copy of the TEMPORARY table
        $config = array_merge(self::$configDefaults, ['encryptionKey' => 'decrypt-warning-key']);
        $connA  = new Connection($config);
        $connB  = new Connection($config);
        foreach ([$connA, $connB] as $conn) {
            $conn->mysqli->query("CREATE TEMPORARY TABLE test_decrypt_warn2 (num INT PRIMARY KEY, token MEDIUMBLOB)");
            $conn->mysqli->query("INSERT INTO test_decrypt_warn2 VALUES (1, 'raw-bytes')");
        }

        [, $warningsA] = $this->captureErrors(fn() => $connA->select('decrypt_warn2'), E_USER_WARNING);
        [, $warningsB] = $this->captureErrors(fn() => $connB->select('decrypt_warn2'), E_USER_WARNING);

        // If the once-flag were shared (static), connB would warn zero times
        $this->assertCount(1, $warningsA);
        $this->assertCount(1, $warningsB, "A fresh Connection object warns again: the flag is per Connection object");
    }

    public function testEmptyStringIsReturnedAsIsWithNoWarning(): void
    {
        // '' written by raw SQL or an import. ZenDB never stores it: encrypting '' gives 16 bytes
        $conn = $this->connectionWithTokens("(1, ''), (2, NULL)");

        [[$rows, $rawRows, $sqlSide], $warnings] = $this->captureErrors(function () use ($conn) {
            $result  = $conn->mysqli->query("SELECT * FROM test_decrypt_empty ORDER BY num");
            $rawRows = $result->fetch_all(MYSQLI_ASSOC);
            $conn->decryptRows($rawRows, $result->fetch_fields());

            return [
                $conn->select('decrypt_empty', 'ORDER BY num'),
                $rawRows,
                $conn->query("SELECT {{token}} AS decrypted FROM ::decrypt_empty ORDER BY num"),
            ];
        }, E_USER_WARNING);

        $this->assertSame([], $warnings);
        $this->assertSame(['', null], array_column($rows->toArray(), 'token'));
        $this->assertSame(['', null], array_column($rawRows, 'token'));

        // MySQL's AES_DECRYPT() returns NULL for '', so {{token}} gives NULL where PHP-side decryption gives ''
        $this->assertSame([null, null], array_column($sqlSide->toArray(), 'decrypted'));
    }

    public function testEmptyStringDoesNotUseUpTheOneWarning(): void
    {
        $conn = $this->connectionWithTokens("(1, ''), (2, 'raw-bytes')");

        [$rows, $warnings] = $this->captureErrors(fn() => $conn->select('decrypt_empty', 'ORDER BY num'), E_USER_WARNING);

        $this->assertSame(['', 'raw-bytes'], array_column($rows->toArray(), 'token'));
        $this->assertCount(1, $warnings, "The '' row is skipped, and the unencrypted row after it still warns");
        $this->assertStringContainsString("cannot decrypt MEDIUMBLOB column `token`", $warnings[0]);
    }

    public function testEmptyStringWrittenByInsertIsEncryptedAndReadBack(): void
    {
        $conn = $this->connectionWithTokens("(1, NULL)");

        [$token, $warnings] = $this->captureErrors(function () use ($conn) {
            $conn->insert('decrypt_empty', ['num' => 2, 'token' => '']);
            return $conn->selectOne('decrypt_empty', ['num' => 2])->token->value();
        }, E_USER_WARNING);

        $storedLength = $conn->mysqli->query("SELECT LENGTH(token) FROM test_decrypt_empty WHERE num = 2")->fetch_row()[0];

        $this->assertSame([], $warnings);
        $this->assertSame('', $token);
        $this->assertSame(16, (int)$storedLength, "insert() stores '' as one encrypted 16-byte block, not as ''");
    }

    /**
     * A new connection with its own test_decrypt_empty table, so each test starts with the one warning unused.
     */
    private function connectionWithTokens(string $valuesSql): Connection
    {
        $conn = new Connection(array_merge(self::$configDefaults, ['encryptionKey' => 'decrypt-warning-key']));
        $conn->mysqli->query("CREATE TEMPORARY TABLE test_decrypt_empty (num INT PRIMARY KEY, token MEDIUMBLOB)");
        $conn->mysqli->query("INSERT INTO test_decrypt_empty VALUES $valuesSql");

        return $conn;
    }
}
