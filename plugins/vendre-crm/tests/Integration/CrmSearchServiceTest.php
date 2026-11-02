<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\CrmSearchService;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Database;

final class CrmSearchServiceTest extends IntegrationTestCase
{
    private CrmSearchService $search;

    protected function setUp(): void
    {
        parent::setUp();
        $this->search = new CrmSearchService($this->db);

        $this->seedWorkspace($this->workspaceId, 'a', 'Zephyr');
        $this->seedWorkspace($this->workspaceIdB, 'b', 'Zephyr');
        $this->row('notes', ['id' => 'n-b-secret', 'workspace_id' => $this->workspaceIdB, 'related_type' => 'contact', 'related_id' => 'c-b', 'content' => 'FOREIGN-SECRET plan']);
    }

    /** @param array<string, mixed> $row */
    private function row(string $table, array $row): void
    {
        $cols = array_keys($row);
        $this->db->execute(
            'INSERT INTO `' . $table . '` (' . implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')',
            array_values($row)
        );
    }

    private function seedWorkspace(string $ws, string $k, string $word): void
    {
        $this->row('organizations', ['id' => 'o-' . $k, 'workspace_id' => $ws, 'name' => $word . ' Foods', 'city' => 'Cairo']);
        $this->row('contacts', ['id' => 'c-' . $k, 'workspace_id' => $ws, 'first_name' => 'Zed', 'last_name' => $word, 'email' => 'z@' . $k . '.test']);
        $this->row('leads', ['id' => 'l-' . $k, 'workspace_id' => $ws, 'name' => $word . ' lead']);
        $this->row('pipeline_stages', ['id' => 'st-' . $k, 'workspace_id' => $ws, 'name' => 'Stage', 'slug' => 'stage-' . $k, 'sort_order' => 1]);
        $this->row('deals', ['id' => 'd-' . $k, 'workspace_id' => $ws, 'pipeline_stage_id' => 'st-' . $k, 'name' => $word . ' deal']);
        $this->row('activities', ['id' => 'a-' . $k, 'workspace_id' => $ws, 'activity_type' => 'call', 'related_type' => 'contact', 'related_id' => 'c-' . $k, 'date_time' => '2026-11-02 10:00:00', 'notes' => 'Discussed ' . $word . ' pricing']);
        $this->row('tasks', ['id' => 't-' . $k, 'workspace_id' => $ws, 'title' => 'Call ' . $word, 'related_type' => 'contact', 'related_id' => 'c-' . $k]);
        $this->row('notes', ['id' => 'n-' . $k, 'workspace_id' => $ws, 'related_type' => 'contact', 'related_id' => 'c-' . $k, 'content' => 'Note about ' . $word]);
    }

    private function member(string $userId, string $ws, string $role): void
    {
        $this->row('users', ['id' => $userId, 'email' => $userId . '@test.test', 'password_hash' => 'x', 'name' => $userId, 'role' => 'sales']);
        $this->row('workspace_members', ['id' => 'wm-' . $userId . '-' . $ws, 'workspace_id' => $ws, 'user_id' => $userId, 'role' => $role]);
    }

    /** @param array{groups: array<string, array{total: int, items: list<array<string, string>>}>} $result */
    private function ids(array $result): array
    {
        $ids = [];
        foreach ($result['groups'] as $group) {
            foreach ($group['items'] as $item) {
                $ids[] = $item['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    private function rows(string $table): int
    {
        return (int) ($this->db->queryFirst('SELECT COUNT(*) AS c FROM `' . $table . '`')['c'] ?? -1);
    }

    public function testFindsRecordsAcrossAllSevenEntities(): void
    {
        $r = $this->search->search($this->workspaceId, $this->userId, 'zephyr');

        $this->assertSame('ok', $r['status']);
        $this->assertSame(CrmSearchService::TYPES, array_keys($r['groups']));
        foreach (CrmSearchService::TYPES as $type) {
            $this->assertSame(1, $r['groups'][$type]['total'], $type);
        }
        $this->assertSame(['a-a', 'c-a', 'd-a', 'l-a', 'n-a', 'o-a', 't-a'], $this->ids($r));
    }

    public function testItemsCarryTitleSnippetAndRelatedLabel(): void
    {
        $r = $this->search->search($this->workspaceId, $this->userId, 'zephyr');

        $this->assertSame('Zed Zephyr', $r['groups']['contact']['items'][0]['title']);
        $note = $r['groups']['note']['items'][0];
        $this->assertSame('Zed Zephyr', $note['related_label']);
        $this->assertStringContainsString('Zephyr', $note['snippet']);
        $this->assertSame('Call', $r['groups']['activity']['items'][0]['title']);
    }

    public function testNeverReturnsAnotherWorkspacesRecords(): void
    {
        $a = $this->search->search($this->workspaceId, $this->userId, 'zephyr');
        $this->assertSame(['a-a', 'c-a', 'd-a', 'l-a', 'n-a', 'o-a', 't-a'], $this->ids($a));

        $foreign = $this->search->search($this->workspaceId, $this->userId, 'FOREIGN-SECRET');
        foreach ($foreign['groups'] as $type => $group) {
            $this->assertSame(0, $group['total'], $type);
            $this->assertSame([], $group['items'], $type);
        }

        $b = $this->search->search($this->workspaceIdB, $this->userId, 'FOREIGN-SECRET');
        $this->assertSame(['n-b-secret'], $this->ids($b));
    }

    public function testRelatedLabelOfAForeignRecordIsNotLeaked(): void
    {
        $this->row('notes', ['id' => 'n-cross', 'workspace_id' => $this->workspaceId, 'related_type' => 'contact', 'related_id' => 'c-b', 'content' => 'Points at a foreign contact Zephyr']);

        $r = $this->search->search($this->workspaceId, $this->userId, 'foreign contact', 'note');

        $this->assertSame('', $r['groups']['note']['items'][0]['related_label']);
    }

    public function testNonMemberAndForeignWorkspaceAreRefusedTheSameWay(): void
    {
        $this->member('user-a-only', $this->workspaceId, 'sales');

        $this->assertSame('ok', $this->search->search($this->workspaceId, 'user-a-only', 'zephyr')['status']);
        foreach ([[$this->workspaceIdB, 'user-a-only'], [$this->workspaceId, 'user-nobody'], ['ws-does-not-exist', $this->userId]] as [$ws, $user]) {
            try {
                $this->search->search($ws, $user, 'zephyr');
                $this->fail('expected a refusal for ' . $ws . ' / ' . $user);
            } catch (CrossWorkspaceAccessException $e) {
                $this->assertSame('You are not a member of this workspace.', $e->getMessage());
            }
        }
    }

    public function testAnonymousCallIsRefused(): void
    {
        foreach ([null, ''] as $user) {
            try {
                $this->search->search($this->workspaceId, $user, 'zephyr');
                $this->fail('expected a refusal');
            } catch (CrossWorkspaceAccessException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInactiveWorkspaceIsRefused(): void
    {
        $this->db->execute('UPDATE `workspaces` SET `is_active` = 0 WHERE `id` = ?', [$this->workspaceIdB]);

        $this->expectException(CrossWorkspaceAccessException::class);
        $this->search->search($this->workspaceIdB, $this->userId, 'zephyr');
    }

    public function testEveryRoleThatMayViewSeesTheSameResultsAndUnknownRolesAreRefused(): void
    {
        foreach (['owner', 'admin', 'manager', 'sales', 'view_only'] as $i => $role) {
            $this->member('user-' . $role, $this->workspaceId, $role);
            $r = $this->search->search($this->workspaceId, 'user-' . $role, 'zephyr');
            $this->assertSame(7, count($this->ids($r)), $role);
        }

        $this->member('user-odd', $this->workspaceId, 'bogus');
        $this->expectException(ActionNotAllowedException::class);
        $this->search->search($this->workspaceId, 'user-odd', 'zephyr');
    }

    public function testEmptyQueriesRunNothing(): void
    {
        foreach (['', '   ', "\0\0", "\t\n", "\u{200B}"] as $raw) {
            $r = $this->search->search($this->workspaceId, $this->userId, $raw);
            $this->assertSame('empty', $r['status'], json_encode($raw));
            $this->assertSame([], $r['groups']);
        }
    }

    public function testInvalidInputIsRejected(): void
    {
        $short = $this->search->search($this->workspaceId, $this->userId, ' a ');
        $this->assertSame('too_short', $short['status']);
        $this->assertSame([], $short['groups']);

        $this->assertSame('too_long', $this->search->search($this->workspaceId, $this->userId, str_repeat('x', 101))['status']);
        $this->assertSame('too_long', $this->search->search($this->workspaceId, $this->userId, str_repeat('x', 5000))['status']);
        $this->assertSame('ok', $this->search->search($this->workspaceId, $this->userId, str_repeat('x', 100))['status']);
        $this->assertSame('invalid', $this->search->search($this->workspaceId, $this->userId, "\xC3\x28 bad")['status']);
        $this->assertSame('invalid_type', $this->search->search($this->workspaceId, $this->userId, 'zephyr', 'users')['status']);
    }

    public function testControlCharactersAndWhitespaceAreNormalised(): void
    {
        $n = CrmSearchService::normalize("  Zed \x07\t  Zephyr \n");

        $this->assertSame(['status' => 'ok', 'term' => 'Zed Zephyr'], $n);
        $r = $this->search->search($this->workspaceId, $this->userId, "  Zed \x07 Zephyr ", 'contact');
        $this->assertSame(1, $r['groups']['contact']['total']);
    }

    public function testEveryWordMustMatch(): void
    {
        $this->assertSame(1, $this->search->search($this->workspaceId, $this->userId, 'Zed Zephyr', 'contact')['groups']['contact']['total']);
        $this->assertSame(0, $this->search->search($this->workspaceId, $this->userId, 'Zed Nothing', 'contact')['groups']['contact']['total']);
    }

    public function testWildcardsAndQuotesAreLiteralText(): void
    {
        $this->row('contacts', ['id' => 'c-pct', 'workspace_id' => $this->workspaceId, 'first_name' => 'Pat', 'last_name' => 'Percent', 'notes' => 'Gave 100% on it']);
        $before = $this->rows('contacts');

        foreach (['%%', '__', '!!', 'z_d'] as $raw) {
            $r = $this->search->search($this->workspaceId, $this->userId, $raw);
            $this->assertSame('ok', $r['status']);
            foreach ($r['groups'] as $type => $group) {
                $this->assertSame(0, $group['total'], $raw . ' ' . $type);
            }
        }
        $this->assertSame(1, $this->search->search($this->workspaceId, $this->userId, '0% on', 'contact')['groups']['contact']['total']);

        $inj = $this->search->search($this->workspaceId, $this->userId, "' OR '1'='1");
        $this->assertSame('ok', $inj['status']);
        $this->assertSame([], $this->ids($inj));
        $drop = $this->search->search($this->workspaceId, $this->userId, "x'; DROP TABLE contacts; --");
        $this->assertSame([], $this->ids($drop));
        $this->assertSame($before, $this->rows('contacts'));
    }

    public function testUnicodeTermsAreFound(): void
    {
        $this->row('contacts', ['id' => 'c-ar', 'workspace_id' => $this->workspaceId, 'first_name' => 'أحمد', 'last_name' => 'حسن']);

        $r = $this->search->search($this->workspaceId, $this->userId, 'أحمد', 'contact');

        $this->assertSame(['c-ar'], $this->ids($r));
    }

    public function testPaginationOfOneEntity(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->row('contacts', ['id' => sprintf('c-pg-%02d', $i), 'workspace_id' => $this->workspaceId, 'first_name' => 'Pager', 'last_name' => sprintf('N%02d', $i)]);
        }
        $seen = [];
        foreach ([1 => 5, 2 => 5, 3 => 2, 4 => 0] as $page => $expected) {
            $r = $this->search->search($this->workspaceId, $this->userId, 'pager', 'contact', $page, 5);
            $this->assertSame(12, $r['groups']['contact']['total'], 'page ' . $page);
            $this->assertCount($expected, $r['groups']['contact']['items'], 'page ' . $page);
            $seen = array_merge($seen, $this->ids($r));
        }
        $this->assertCount(12, array_unique($seen));
        $this->assertCount(1, $this->search->search($this->workspaceId, $this->userId, 'pager', 'contact', 1, 5)['groups']);
    }

    public function testLimitsAreClamped(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->row('contacts', ['id' => sprintf('c-lm-%02d', $i), 'workspace_id' => $this->workspaceId, 'first_name' => 'Limit', 'last_name' => (string) $i]);
        }

        $big = $this->search->search($this->workspaceId, $this->userId, 'limit', 'contact', 1, 10000);
        $this->assertSame(CrmSearchService::MAX_PER_PAGE, $big['per_page']);
        $this->assertCount(50, $big['groups']['contact']['items']);

        $zero = $this->search->search($this->workspaceId, $this->userId, 'limit', 'contact', 0, 0);
        $this->assertSame(1, $zero['page']);
        $this->assertSame(1, $zero['per_page']);

        $far = $this->search->search($this->workspaceId, $this->userId, 'limit', 'contact', 99999999, 10);
        $this->assertSame(CrmSearchService::MAX_PER_PAGE > 0 ? 60 : 0, $far['groups']['contact']['total']);
        $this->assertSame([], $far['groups']['contact']['items']);

        $overview = $this->search->search($this->workspaceId, $this->userId, 'limit');
        $this->assertCount(CrmSearchService::OVERVIEW_LIMIT, $overview['groups']['contact']['items']);
        $this->assertSame(60, $overview['groups']['contact']['total']);
    }

    public function testQueryCountDoesNotGrowWithTheNumberOfResults(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->row('contacts', ['id' => 'c-n1-' . $i, 'workspace_id' => $this->workspaceId, 'first_name' => 'Many', 'last_name' => (string) $i]);
            $this->row('notes', ['id' => 'n-n1-' . $i, 'workspace_id' => $this->workspaceId, 'related_type' => 'contact', 'related_id' => 'c-n1-' . $i, 'content' => 'Many things ' . $i]);
        }
        $inner = $this->db;
        $counting = new class ($inner) extends Database {
            public int $queries = 0;

            public function __construct(private Database $inner)
            {
                parent::__construct(['dsn' => 'sqlite::memory:']);
            }

            public function query(string $sql, array $params = []): array
            {
                $this->queries++;
                return $this->inner->query($sql, $params);
            }

            public function queryFirst(string $sql, array $params = []): ?array
            {
                $this->queries++;
                return $this->inner->queryFirst($sql, $params);
            }
        };

        (new CrmSearchService($counting))->search($this->workspaceId, $this->userId, 'many', 'note', 1, 50);
        $many = $counting->queries;
        $counting->queries = 0;
        (new CrmSearchService($counting))->search($this->workspaceId, $this->userId, 'zephyr');

        $this->assertLessThanOrEqual(5, $many);
        $this->assertLessThanOrEqual(19, $counting->queries);
    }

    public function testSearchWritesNothing(): void
    {
        $tables = ['contacts', 'leads', 'organizations', 'deals', 'activities', 'tasks', 'notes', 'audit_logs'];
        $before = array_map(fn (string $t): int => $this->rows($t), $tables);

        $this->search->search($this->workspaceId, $this->userId, 'zephyr');
        $this->search->search($this->workspaceId, $this->userId, 'zephyr', 'note', 2, 1);

        $this->assertSame($before, array_map(fn (string $t): int => $this->rows($t), $tables));
    }
}
