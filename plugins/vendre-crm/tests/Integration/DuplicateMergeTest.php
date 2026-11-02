<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\DuplicateDetectionService;
use Vendre\Crm\Application\Services\DuplicateMergeException;
use Vendre\Crm\Application\Services\DuplicateMergeService;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DuplicateMatchRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;

/**
 * Duplicate merge: one transaction, explicit survivor, workspace from the caller,
 * owner/admin only. SQLite here; the MySQL behaviour is in tests/ci/wp-mysql-smoke.php.
 */
final class DuplicateMergeTest extends IntegrationTestCase
{
    protected function detection(): DuplicateDetectionService
    {
        return new DuplicateDetectionService(
            new OrganizationRepository($this->db),
            new ContactRepository($this->db),
            new DuplicateMatchRepository($this->db)
        );
    }

    protected function mergeService(?AuditLogRepository $audit = null): DuplicateMergeService
    {
        return new DuplicateMergeService($this->db, $audit ?? new AuditLogRepository($this->db), $this->detection());
    }

    /** @param array<string, mixed> $extra */
    protected function contact(string $workspaceId, string $first, string $last, array $extra = []): string
    {
        return (string) $this->contactService()->createContact($workspaceId, ['first_name' => $first, 'last_name' => $last] + $extra, $this->userId)->id;
    }

    protected function org(string $workspaceId, string $name, array $extra = []): string
    {
        return (string) $this->orgService()->createOrganization($workspaceId, ['name' => $name] + $extra, $this->userId)->id;
    }

    protected function setRole(string $workspaceId, string $role): void
    {
        $this->db->execute('UPDATE `workspace_members` SET `role` = ? WHERE `workspace_id` = ? AND `user_id` = ?', [$role, $workspaceId, $this->userId]);
    }

    protected function countRows(string $sql, array $params = []): int
    {
        $row = $this->db->queryFirst($sql, $params);
        return (int) ($row['c'] ?? -1);
    }

    protected function exists(string $table, string $id): bool
    {
        return $this->countRows('SELECT COUNT(*) AS c FROM `' . $table . '` WHERE `id` = ?', [$id]) === 1;
    }

    /** Leads, a deal, an activity, a task, a note and a research record that point at a contact. */
    protected function attachToContact(string $workspaceId, string $contactId, string $tag): void
    {
        $this->db->execute('INSERT INTO `leads` (`id`, `workspace_id`, `name`, `contact_id`) VALUES (?, ?, ?, ?)', ['lead-' . $tag, $workspaceId, 'Lead ' . $tag, $contactId]);
        $this->db->execute('INSERT OR IGNORE INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`) VALUES (?, ?, ?, ?, 1)', ['st-' . $workspaceId, $workspaceId, 'Stage', 'stage-' . $workspaceId]);
        $this->db->execute('INSERT INTO `deals` (`id`, `workspace_id`, `pipeline_stage_id`, `contact_id`, `name`) VALUES (?, ?, ?, ?, ?)', ['deal-' . $tag, $workspaceId, 'st-' . $workspaceId, $contactId, 'Deal ' . $tag]);
        $this->attachPolymorphic($workspaceId, 'contact', $contactId, $tag);
    }

    protected function attachPolymorphic(string $workspaceId, string $type, string $id, string $tag): void
    {
        $this->db->execute('INSERT INTO `activities` (`id`, `workspace_id`, `activity_type`, `related_type`, `related_id`, `date_time`) VALUES (?, ?, ?, ?, ?, ?)', ['act-' . $tag, $workspaceId, 'call', $type, $id, '2026-11-02 10:00:00']);
        $this->db->execute('INSERT INTO `tasks` (`id`, `workspace_id`, `title`, `related_type`, `related_id`) VALUES (?, ?, ?, ?, ?)', ['task-' . $tag, $workspaceId, 'Task ' . $tag, $type, $id]);
        $this->db->execute('INSERT INTO `notes` (`id`, `workspace_id`, `related_type`, `related_id`, `content`) VALUES (?, ?, ?, ?, ?)', ['note-' . $tag, $workspaceId, $type, $id, 'Note ' . $tag]);
        $this->db->execute('INSERT INTO `research_records` (`id`, `workspace_id`, `related_type`, `related_id`, `source`) VALUES (?, ?, ?, ?, ?)', ['res-' . $tag, $workspaceId, $type, $id, 'Source ' . $tag]);
    }

    protected function relatedId(string $table, string $id): ?string
    {
        $row = $this->db->queryFirst('SELECT `related_id` AS r FROM `' . $table . '` WHERE `id` = ?', [$id]);
        return $row === null ? null : (string) $row['r'];
    }

    protected function column(string $table, string $column, string $id): ?string
    {
        $row = $this->db->queryFirst('SELECT `' . $column . '` AS v FROM `' . $table . '` WHERE `id` = ?', [$id]);
        return $row === null || $row['v'] === null ? null : (string) $row['v'];
    }

    public function testContactMergeMovesEveryRelatedRecordAndRemovesTheMergedContact(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee', ['email' => 'ann@example.test']);
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee', ['phone' => '+20 100 000 0000', 'notes' => 'from the second record']);
        $this->attachToContact($this->workspaceId, $drop, 'd');
        $this->db->execute(
            "INSERT INTO `duplicate_matches` (`id`, `workspace_id`, `entity_type`, `entity_id`, `matched_type`, `matched_id`, `match_field`, `match_value`, `status`) VALUES ('dm-1', ?, 'contact', ?, 'contact', ?, 'contact_name', 'ann lee', 'pending')",
            [$this->workspaceId, $keep, $drop]
        );

        $result = $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);

        $this->assertSame($keep, $result['survivor_id']);
        $this->assertFalse($this->exists('contacts', $drop));
        $this->assertTrue($this->exists('contacts', $keep));
        $this->assertSame($keep, $this->column('leads', 'contact_id', 'lead-d'));
        $this->assertSame($keep, $this->column('deals', 'contact_id', 'deal-d'));
        foreach (['activities' => 'act-d', 'tasks' => 'task-d', 'notes' => 'note-d', 'research_records' => 'res-d'] as $table => $id) {
            $this->assertSame($keep, $this->relatedId($table, $id), $table);
        }
        $this->assertSame('+20 100 000 0000', $this->column('contacts', 'phone', $keep), 'empty survivor field is filled');
        $this->assertSame('ann@example.test', $this->column('contacts', 'email', $keep));
        $this->assertSame('from the second record', $this->column('contacts', 'notes', $keep));
        $this->assertSame('merged', $this->column('duplicate_matches', 'status', 'dm-1'));
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) AS c FROM `audit_logs` WHERE `action` = 'merge' AND `entity_id` = ?", [$keep]));
    }

    public function testConflictingFieldsKeepTheSurvivorAndAreListed(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee', ['email' => 'keep@example.test']);
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee', ['email' => 'drop@example.test']);

        $result = $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);

        $this->assertSame('keep@example.test', $this->column('contacts', 'email', $keep));
        $this->assertSame(['kept' => 'keep@example.test', 'dropped' => 'drop@example.test'], $result['conflicts']['email']);
        $audit = $this->column('audit_logs', 'new_values', (string) $this->db->queryFirst("SELECT `id` FROM `audit_logs` WHERE `action` = 'merge'")['id']);
        $this->assertStringContainsString('drop@example.test', (string) $audit);
    }

    public function testOrganizationMergeMovesContactsLeadsDealsAndActivities(): void
    {
        $keep = $this->org($this->workspaceId, 'Acme Trading', ['website' => 'https://acme.test']);
        $drop = $this->org($this->workspaceId, 'ACME  trading', ['industry' => 'Food']);
        $contact = $this->contact($this->workspaceId, 'Bob', 'Ray', ['organization_id' => $drop]);
        $this->db->execute('INSERT INTO `leads` (`id`, `workspace_id`, `name`, `organization_id`) VALUES (?, ?, ?, ?)', ['lead-o', $this->workspaceId, 'Lead', $drop]);
        $this->db->execute('INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`) VALUES (?, ?, ?, ?, 1)', ['st-o', $this->workspaceId, 'Stage', 'stage-o']);
        $this->db->execute('INSERT INTO `deals` (`id`, `workspace_id`, `pipeline_stage_id`, `organization_id`, `name`) VALUES (?, ?, ?, ?, ?)', ['deal-o', $this->workspaceId, 'st-o', $drop, 'Deal']);
        $this->attachPolymorphic($this->workspaceId, 'organization', $drop, 'o');

        $this->mergeService()->merge($this->workspaceId, 'organization', $keep, $drop, $this->userId);

        $this->assertFalse($this->exists('organizations', $drop));
        $this->assertSame($keep, $this->column('contacts', 'organization_id', $contact));
        $this->assertSame($keep, $this->column('leads', 'organization_id', 'lead-o'));
        $this->assertSame($keep, $this->column('deals', 'organization_id', 'deal-o'));
        $this->assertSame($keep, $this->relatedId('activities', 'act-o'));
        $this->assertSame($keep, $this->relatedId('tasks', 'task-o'));
        $this->assertSame('Food', $this->column('organizations', 'industry', $keep));
        $this->assertSame('https://acme.test', $this->column('organizations', 'website', $keep));
    }

    public function testAnyFailureRollsBackEveryWrite(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee');
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee', ['phone' => '+20 111']);
        $this->attachToContact($this->workspaceId, $drop, 'r');
        $failing = new class ($this->db) extends AuditLogRepository {
            public function log(string $workspaceId, string $userId, string $action, string $entityType, string $entityId, ?array $oldValues, ?array $newValues, ?string $ipAddress): void
            {
                throw new \RuntimeException('injected');
            }
        };

        try {
            $this->mergeService($failing)->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);
            $this->fail('The injected failure did not surface.');
        } catch (\RuntimeException $e) {
            $this->assertSame('injected', $e->getMessage());
        }

        $this->assertTrue($this->exists('contacts', $drop), 'merged record is still there');
        $this->assertNull($this->column('contacts', 'phone', $keep), 'survivor was not filled');
        $this->assertSame($drop, $this->column('leads', 'contact_id', 'lead-r'));
        $this->assertSame($drop, $this->column('deals', 'contact_id', 'deal-r'));
        $this->assertSame($drop, $this->relatedId('activities', 'act-r'));
        $this->assertSame($drop, $this->relatedId('tasks', 'task-r'));
        $this->assertSame($drop, $this->relatedId('notes', 'note-r'));
        $this->assertSame($drop, $this->relatedId('research_records', 'res-r'));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) AS c FROM `audit_logs` WHERE `action` = 'merge'"));

        // The connection is usable afterwards and the same merge now works.
        $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);
        $this->assertFalse($this->exists('contacts', $drop));
    }

    public function testForeignWorkspaceIdsAreNotFoundAndRevealNothing(): void
    {
        $own = $this->contact($this->workspaceId, 'Own', 'Person');
        $foreign = $this->contact($this->workspaceIdB, 'Foreign', 'Person');
        $this->attachToContact($this->workspaceIdB, $foreign, 'f');

        $messages = [];
        foreach ([[$own, $foreign], [$foreign, $own], [$own, 'no-such-id']] as [$survivor, $merged]) {
            try {
                $this->mergeService()->merge($this->workspaceId, 'contact', $survivor, $merged, $this->userId);
                $this->fail('A foreign or missing id was accepted.');
            } catch (DuplicateMergeException $e) {
                $this->assertSame(DuplicateMergeException::NOT_FOUND, $e->reason);
                $messages[] = $e->getMessage();
            }
        }
        $this->assertCount(1, array_unique($messages), 'foreign and missing ids give the same answer');
        $this->assertStringNotContainsString('Foreign', $messages[0]);

        $this->assertTrue($this->exists('contacts', $foreign));
        $this->assertTrue($this->exists('contacts', $own));
        $this->assertSame($foreign, $this->column('leads', 'contact_id', 'lead-f'));
        $this->assertSame($foreign, $this->column('deals', 'contact_id', 'deal-f'));
    }

    public function testCandidatesAreScopedToTheWorkspace(): void
    {
        $a1 = $this->contact($this->workspaceId, 'Ann', 'One', ['email' => 'same@example.test']);
        $a2 = $this->contact($this->workspaceId, 'Ann', 'Two', ['email' => 'SAME@example.test']);
        $this->contact($this->workspaceIdB, 'Other', 'Workspace', ['email' => 'same@example.test']);

        $pairs = $this->mergeService()->candidates($this->workspaceId, 'contact', $this->userId);

        $this->assertCount(1, $pairs, 'one pair, listed once');
        $this->assertEqualsCanonicalizing([$a1, $a2], [$pairs[0]['a_id'], $pairs[0]['b_id']]);
        $this->assertSame('email', $pairs[0]['field']);
        $this->assertSame([], $this->mergeService()->candidates($this->workspaceIdB, 'contact', $this->userId));
    }

    public function testRepeatedMergeChangesNothing(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee');
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee', ['phone' => '+20 222']);
        $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);
        $phone = $this->column('contacts', 'phone', $keep);

        foreach ([[$keep, $drop], [$drop, $keep]] as [$survivor, $merged]) {
            try {
                $this->mergeService()->merge($this->workspaceId, 'contact', $survivor, $merged, $this->userId);
                $this->fail('A repeated merge was accepted.');
            } catch (DuplicateMergeException $e) {
                $this->assertSame(DuplicateMergeException::NOT_FOUND, $e->reason);
            }
        }

        $this->assertTrue($this->exists('contacts', $keep));
        $this->assertSame($phone, $this->column('contacts', 'phone', $keep));
        $this->assertSame(1, $this->countRows('SELECT COUNT(*) AS c FROM `contacts`'));
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) AS c FROM `audit_logs` WHERE `action` = 'merge'"));
    }

    public function testMergingARecordWithItselfIsRefused(): void
    {
        $id = $this->contact($this->workspaceId, 'Ann', 'Lee');
        try {
            $this->mergeService()->merge($this->workspaceId, 'contact', $id, $id, $this->userId);
            $this->fail('A self merge was accepted.');
        } catch (DuplicateMergeException $e) {
            $this->assertSame(DuplicateMergeException::SAME_RECORD, $e->reason);
        }
        $this->assertTrue($this->exists('contacts', $id));
    }

    public function testUnknownTypeIsRefused(): void
    {
        $this->expectException(DuplicateMergeException::class);
        $this->mergeService()->merge($this->workspaceId, 'deal', 'a', 'b', $this->userId);
    }

    public function testOnlyOwnerAndAdminMerge(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee');
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee');
        $this->attachToContact($this->workspaceId, $drop, 'p');

        foreach (['view_only', 'sales', 'manager'] as $role) {
            $this->setRole($this->workspaceId, $role);
            try {
                $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);
                $this->fail($role . ' merged');
            } catch (ActionNotAllowedException) {
                $this->assertTrue($this->exists('contacts', $drop), $role);
                $this->assertSame($drop, $this->column('leads', 'contact_id', 'lead-p'), $role);
            }
        }
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) AS c FROM `audit_logs` WHERE `action` = 'merge'"));

        $this->setRole($this->workspaceId, 'view_only');
        $this->assertIsArray($this->mergeService()->candidates($this->workspaceId, 'contact', $this->userId), 'View Only can still read');

        $this->setRole($this->workspaceId, 'owner');
        $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $this->userId);
        $this->assertFalse($this->exists('contacts', $drop));
    }

    public function testNonMembersAndAnonymousCallersAreRefused(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'Lee');
        $drop = $this->contact($this->workspaceId, 'Ann', 'Lee');
        foreach ([null, '', 'someone-else'] as $actor) {
            try {
                $this->mergeService()->merge($this->workspaceId, 'contact', $keep, $drop, $actor);
                $this->fail('A caller without membership merged.');
            } catch (CrossWorkspaceAccessException) {
                $this->assertTrue($this->exists('contacts', $drop));
            }
        }
    }

    public function testReviewStatusMergedCannotBeSetByHand(): void
    {
        $this->db->execute(
            "INSERT INTO `duplicate_matches` (`id`, `workspace_id`, `entity_type`, `entity_id`, `matched_type`, `matched_id`, `match_field`, `match_value`, `status`) VALUES ('dm-9', ?, 'contact', 'x', 'contact', 'y', 'email', 'e', 'pending')",
            [$this->workspaceId]
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->detection()->resolveDuplicate($this->workspaceId, 'dm-9', 'merged', $this->userId);
    }
}
