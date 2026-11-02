<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\Migrations\MigrationRunner;
use Vendre\Crm\Infrastructure\Persistence\Migrations\SqlStatementSplitter;

/** The engine runner with a SQLite tracking table, so it can run in memory. */
final class SqliteMigrationRunner extends MigrationRunner
{
    protected function ensureTrackingTable(): void
    {
        $this->db->execute('CREATE TABLE IF NOT EXISTS `vendre_migrations` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `version` TEXT NOT NULL UNIQUE, `migration` TEXT NOT NULL, `batch` INTEGER NOT NULL DEFAULT 1, `migrated_at` TEXT DEFAULT CURRENT_TIMESTAMP)');
    }
}

/**
 * Phase 4.5, issue B: statements that start with or contain comments are run,
 * semicolons inside strings do not split, failures carry context.
 */
final class MigrationRunnerTest extends TestCase
{
    private string $dir;
    private Database $db;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vendre-mig-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->db = new Database(['dsn' => 'sqlite::memory:']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function migration(string $name, string $sql): void
    {
        file_put_contents($this->dir . '/' . $name, $sql);
    }

    private function runner(): SqliteMigrationRunner
    {
        return new SqliteMigrationRunner($this->db, $this->dir);
    }

    private function tableExists(string $table): bool
    {
        return $this->db->queryFirst("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) !== null;
    }

    private function rowCount(string $table): int
    {
        return (int) ($this->db->queryFirst('SELECT COUNT(*) AS c FROM ' . $table)['c'] ?? -1);
    }

    public function testLeadingLineCommentDoesNotSkipTheStatement(): void
    {
        $this->migration('001_line.sql', "-- Create the table\nCREATE TABLE t1 (id INTEGER);\n");
        $this->assertSame(['001'], $this->runner()->run());
        $this->assertTrue($this->tableExists('t1'));
    }

    public function testLeadingBlockComment(): void
    {
        $this->migration('001_block.sql', "/* Header comment\n   spanning lines; with a semicolon */\nCREATE TABLE t2 (id INTEGER);\n");
        $this->assertSame(['001'], $this->runner()->run());
        $this->assertTrue($this->tableExists('t2'));
    }

    public function testSeveralLeadingComments(): void
    {
        $this->migration('001_many.sql', "-- one\n-- two;\n# three\n/* four */ /* five */\nCREATE TABLE t3 (id INTEGER);\n");
        $this->runner()->run();
        $this->assertTrue($this->tableExists('t3'));
    }

    public function testCommentsBetweenStatements(): void
    {
        $this->migration('001_between.sql', "CREATE TABLE t4 (id INTEGER);\n-- between\n/* and; here */\nINSERT INTO t4 (id) VALUES (1); -- trailing; comment\nINSERT INTO t4 (id) VALUES (2);\n");
        $this->runner()->run();
        $this->assertSame(2, $this->rowCount('t4'));
    }

    public function testSemicolonsAndCommentMarkersInsideStrings(): void
    {
        $this->migration('001_strings.sql', "CREATE TABLE t5 (v TEXT);\nINSERT INTO t5 (v) VALUES ('a;b');\nINSERT INTO t5 (v) VALUES ('it''s; -- not a comment');\nINSERT INTO t5 (v) VALUES ('/* nor; this */');\n");
        $this->runner()->run();
        $values = array_column($this->db->query('SELECT v FROM t5 ORDER BY rowid'), 'v');
        $this->assertSame(['a;b', "it's; -- not a comment", '/* nor; this */'], $values);
    }

    public function testRerunningAppliedMigrationDoesNothing(): void
    {
        $this->migration('001_once.sql', "CREATE TABLE t6 (id INTEGER);\nINSERT INTO t6 (id) VALUES (1);\n");
        $this->assertSame(['001'], $this->runner()->run());
        $this->assertSame([], $this->runner()->run());
        $this->assertSame(1, $this->rowCount('t6'));
        $this->assertSame(['001'], $this->runner()->appliedMigrations());
    }

    public function testMigrationsRunInVersionOrder(): void
    {
        $this->migration('002_second.sql', "INSERT INTO t7 (id) VALUES (2);\n");
        $this->migration('001_first.sql', "CREATE TABLE t7 (id INTEGER);\n");
        $this->assertSame(['001', '002'], $this->runner()->run());
    }

    public function testFailureReportsFileStatementAndRollsBack(): void
    {
        $this->migration('001_bad.sql', "CREATE TABLE t8 (id INTEGER);\nTHIS IS NOT SQL;\n");
        try {
            $this->runner()->run();
            $this->fail('a broken migration must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('001_bad.sql', $e->getMessage());
            $this->assertStringContainsString('statement 2 of 2', $e->getMessage());
            $this->assertStringContainsString('THIS IS NOT SQL', $e->getMessage());
        }
        $this->assertSame([], $this->runner()->appliedMigrations());
        $this->assertFalse($this->tableExists('t8'));
    }

    public function testCommentOnlyMigrationIsReportedNotSkipped(): void
    {
        $this->migration('001_empty.sql', "-- nothing here\n/* still nothing; */\n");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no executable statements');
        $this->runner()->run();
    }

    public function testUnterminatedStringIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SqlStatementSplitter::split("INSERT INTO t (v) VALUES ('oops);");
    }

    public function testSplitterKeepsMysqlExecutableComments(): void
    {
        $this->assertSame(
            ['CREATE TABLE a (id INT) /*!50100 ENGINE=InnoDB */', 'SELECT 1'],
            SqlStatementSplitter::split("CREATE TABLE a (id INT) /*!50100 ENGINE=InnoDB */;\nSELECT 1;")
        );
    }
}
