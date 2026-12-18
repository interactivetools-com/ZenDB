<?php
/** @noinspection SqlNoDataSourceInspection */
/** @noinspection SqlResolve */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Encryption;

use Itools\ZenDB\Connection;
use Itools\ZenDB\Tests\BaseTestCase;

/**
 * A MEDIUMBLOB value that doesn't decrypt (unencrypted data, '' or NULL) is returned as stored, with no warning.
 */
class DecryptFailureTest extends BaseTestCase
{
    public function testValueThatFailsToDecryptIsReturnedAsIsWithNoWarning(): void
    {
        // 9 and 14 bytes, not a multiple of the 16-byte AES block, so decryption always fails
        $conn = $this->connectionWithTokens("(1, 'raw-bytes'), (2, 'more-raw-bytes')");

        [[$rows, $rawRows], $warnings] = $this->captureErrors(function () use ($conn) {
            $result  = $conn->mysqli->query("SELECT * FROM test_decrypt_fail ORDER BY num");
            $rawRows = $result->fetch_all(MYSQLI_ASSOC);
            $conn->decryptRows($rawRows, $result->fetch_fields());

            return [$conn->select('decrypt_fail', 'ORDER BY num'), $rawRows];
        }, E_USER_WARNING);

        $this->assertSame([], $warnings);
        $this->assertSame(['raw-bytes', 'more-raw-bytes'], array_column($rows->toArray(), 'token'));
        $this->assertSame(['raw-bytes', 'more-raw-bytes'], array_column($rawRows, 'token'));
    }

    public function testEmptyStringIsReturnedAsIsWithNoWarning(): void
    {
        // '' written by raw SQL or an import. ZenDB never stores it: encrypting '' gives 16 bytes
        $conn = $this->connectionWithTokens("(1, ''), (2, NULL)");

        [[$rows, $rawRows, $sqlSide], $warnings] = $this->captureErrors(function () use ($conn) {
            $result  = $conn->mysqli->query("SELECT * FROM test_decrypt_fail ORDER BY num");
            $rawRows = $result->fetch_all(MYSQLI_ASSOC);
            $conn->decryptRows($rawRows, $result->fetch_fields());

            return [
                $conn->select('decrypt_fail', 'ORDER BY num'),
                $rawRows,
                $conn->query("SELECT {{token}} AS decrypted FROM ::decrypt_fail ORDER BY num"),
            ];
        }, E_USER_WARNING);

        $this->assertSame([], $warnings);
        $this->assertSame(['', null], array_column($rows->toArray(), 'token'));
        $this->assertSame(['', null], array_column($rawRows, 'token'));

        // MySQL's AES_DECRYPT() returns NULL for '', so {{token}} gives NULL where PHP-side decryption gives ''
        $this->assertSame([null, null], array_column($sqlSide->toArray(), 'decrypted'));
    }

    public function testEmptyStringWrittenByInsertIsEncryptedAndReadBack(): void
    {
        $conn = $this->connectionWithTokens("(1, NULL)");

        [$token, $warnings] = $this->captureErrors(function () use ($conn) {
            $conn->insert('decrypt_fail', ['num' => 2, 'token' => '']);
            return $conn->selectOne('decrypt_fail', ['num' => 2])->token->value();
        }, E_USER_WARNING);

        $storedLength = $conn->mysqli->query("SELECT LENGTH(token) FROM test_decrypt_fail WHERE num = 2")->fetch_row()[0];

        $this->assertSame([], $warnings);
        $this->assertSame('', $token);
        $this->assertSame(16, (int)$storedLength, "insert() stores '' as one encrypted 16-byte block, not as ''");
    }

    /**
     * A new connection with its own TEMPORARY test_decrypt_fail table holding the given rows.
     */
    private function connectionWithTokens(string $valuesSql): Connection
    {
        $conn = new Connection(array_merge(self::$configDefaults, ['encryptionKey' => 'decrypt-failure-key']));
        $conn->mysqli->query("CREATE TEMPORARY TABLE test_decrypt_fail (num INT PRIMARY KEY, token MEDIUMBLOB)");
        $conn->mysqli->query("INSERT INTO test_decrypt_fail VALUES $valuesSql");

        return $conn;
    }
}
