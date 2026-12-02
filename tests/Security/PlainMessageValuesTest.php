<?php
/** @noinspection PhpUnhandledExceptionInspection */
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Security;

use Closure;
use Itools\ZenDB\Connection;
use Itools\ZenDB\DB;
use Itools\ZenDB\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Exception and warning messages are plain text: a value the caller passed is in the message
 * byte for byte, with no HTML-encoding. The code that prints a message encodes it.
 */
class PlainMessageValuesTest extends BaseTestCase
{
    // Lowercase: a server with lower_case_table_names set lowercases the database name in its error
    private const VALUE = '<b>o\'brien & "co"</b>';

    public static function setUpBeforeClass(): void
    {
        DB::disconnect();
        DB::connect(self::$configDefaults);
    }

    public static function messageProvider(): array
    {
        $value = self::VALUE;

        return [
            'unknown config key'     => [static fn() => new Connection([$value => 1] + self::$configDefaults), "Unknown configuration key: `$value`"],
            'unknown database'       => [static fn() => new Connection(['database' => $value, 'databaseAutoCreate' => false] + self::$configDefaults), "MySQL Error(1049): Unknown database '$value'"],
            'database to create'     => [static fn() => new Connection(['database' => $value, 'databaseAutoCreate' => true] + self::$configDefaults), "Invalid database name `$value`,"],
            'clone() key'            => [static fn() => DB::clone([$value => 1]), "Got: $value"],
            'table name'             => [static fn() => DB::select($value), "Invalid table name `$value`,"],
            'param name'             => [static fn() => DB::query("SELECT :a", [":$value" => 1]), "Invalid param name `:$value`."],
            'quoted in the template' => [static fn() => DB::query("SELECT '<b>o & co</b>'"), "Replace `<b>o & co</b>`, quotes included,"],
            'backtick value'         => [static fn() => DB::query("SELECT `:col`", [':col' => $value]), "Invalid backtick identifier `$value`,"],
            'backtick array value'   => [static fn() => DB::query("SELECT `:col`", [':col' => [$value]]), "0 => '<b>o\\'brien & \"co\"</b>',"], // var_export() escapes the '
            'set_charset()'          => [static fn() => DB::$mysqli->set_charset($value), "set_charset() doesn't accept `$value`."],
            'decryptExpr()'          => [static fn() => DB::decryptExpr($value), "Invalid column name `$value` in decryptExpr()"],
            'unknown static method'  => [static fn() => DB::{$value}(), "Unknown static method: $value"],
            'closure lock name'      => [static fn() => DB::getLock("$value{closure}"), "Lock name `$value{closure}`:"],
        ];
    }

    #[DataProvider('messageProvider')]
    public function testExceptionMessageHasTheValueAsPassed(Closure $run, string $expected): void
    {
        $message = null;
        try {
            $run();
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message, "expected an exception");
        $this->assertStringContainsString($expected, $message);
        $this->assertStringNotContainsString('&', str_replace(['& "co"', '& co'], '', $message), "no HTML entities in the message: $message");
    }

    public function testDecryptWarningHasTheColumnNameAsPassed(): void
    {
        $conn = new Connection(['encryptionKey' => 'plain-message-key'] + self::$configDefaults);
        $rows = [[self::VALUE => 'raw-bytes']];

        [, $warnings] = $this->captureErrors(fn() => $conn->decryptRows($rows, [self::VALUE]), E_USER_WARNING);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("cannot decrypt MEDIUMBLOB column `" . self::VALUE . "`, returning raw bytes", $warnings[0]);
    }
}
