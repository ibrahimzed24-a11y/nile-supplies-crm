<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Regression: a SQLite DSN with no charset raised "Undefined array key charset"
 * and a TypeError (MySQL init command passed to the SQLite driver) in 13 tests.
 */
final class DatabaseConfigTest extends TestCase
{
    public function testSqliteDsnWithoutCharsetConnects(): void
    {
        $db = new Database(['dsn' => 'sqlite::memory:']);
        self::assertSame([['one' => 1]], $db->query('SELECT 1 AS one'));
    }

    public function testSqliteDsnGetsNoMysqlOptions(): void
    {
        self::assertSame([
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ], Database::connectionOptions('sqlite::memory:', Database::DEFAULT_CHARSET));
    }

    public function testMysqlDsnGetsInitCommandWithCharset(): void
    {
        if (!defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            self::markTestSkipped('pdo_mysql is not loaded.');
        }
        $options = Database::connectionOptions('mysql:host=127.0.0.1;dbname=x', 'utf8mb4');
        self::assertSame('SET NAMES utf8mb4', $options[\PDO::MYSQL_ATTR_INIT_COMMAND]);
    }

    public function testUnsafeCharsetIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Database(['host' => '127.0.0.1', 'database' => 'x', 'charset' => 'utf8mb4; SET x=1']))->getPdo();
    }

    public function testMissingHostIsAClearError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"host"');
        (new Database(['database' => 'x']))->getPdo();
    }
}
