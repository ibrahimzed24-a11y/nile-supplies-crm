<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Infrastructure\Auth\PermissionRepository;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DealRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository;
use Vendre\Crm\Infrastructure\WordPress\Roles;

/** Batch 5d: deal ownership, deal-to-lead consistency, atomic conversion and service-level roles. */
final class DealConversionHardeningTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $members = ['u-owner' => 'owner', 'u-manager' => 'manager', 'u-sales' => 'sales', 'u-sales2' => 'sales', 'u-view' => 'view_only'];
        foreach ($members as $id => $role) {
            $this->db->execute(
                'INSERT INTO users (id, email, password_hash, name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)',
                [$id, $id . '@vendre.test', 'x', $id, 'sales']
            );
            $this->db->execute(
                'INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES (?, ?, ?, ?)',
                ['wm-' . $id, $this->workspaceId, $id, $role]
            );
        }
        // u-outsider belongs to workspace B only.
        $this->db->execute(
            'INSERT INTO users (id, email, password_hash, name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)',
            ['u-outsider', 'u-outsider@vendre.test', 'x', 'Outsider', 'sales']
        );
        $this->db->execute(
            'INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES (?, ?, ?, ?)',
            ['wm-outsider', $this->workspaceIdB, 'u-outsider', 'sales']
        );
        foreach (['st-a' => $this->workspaceId, 'st-b' => $this->workspaceIdB] as $id => $ws) {
            $this->db->execute(
                'INSERT INTO pipeline_stages (id, workspace_id, name, slug, sort_order, is_default, is_closed_won, is_closed_lost) VALUES (?, ?, ?, ?, 1, 0, 0, 0)',
                [$id, $ws, 'New', 'new-' . $id]
            );
        }
    }

    private function assertRejected(string $class, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, $e->getMessage());
            return;
        }
        $this->fail('Expected ' . $class . ' but nothing was thrown.');
    }

    private function org(string $ws, string $name): string
    {
        return (string) $this->orgService()->createOrganization($ws, ['name' => $name], 'user-admin')->id;
    }

    private function contact(string $ws, string $orgId, string $first = 'Ann'): string
    {
        return (string) $this->contactService()->createContact($ws, ['first_name' => $first, 'last_name' => 'Lee', 'organization_id' => $orgId], 'user-admin')->id;
    }

    private function lead(string $ws, array $raw = [], string $by = 'user-admin'): string
    {
        return (string) $this->leadService()->createLead($ws, $raw + ['name' => 'Lead'], $by)->id;
    }

    private function deal(array $raw = [], string $by = 'user-admin')
    {
        return $this->dealService()->createDeal($this->workspaceId, $raw + ['name' => 'Deal', 'pipeline_stage_id' => 'st-a'], $by);
    }

    private function auditCount(): int
    {
        return (int) ($this->db->queryFirst('SELECT COUNT(*) AS c FROM audit_logs')['c'] ?? 0);
    }

    private function assertLeadUntouched(string $leadId, string $statusBefore): void
    {
        $lead = $this->leadService()->getLead($this->workspaceId, $leadId);
        $this->assertNotNull($lead);
        $this->assertFalse($lead->isConverted());
        $this->assertNull($lead->convertedDealId);
        $this->assertSame($statusBefore, $lead->qualificationStatus);
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    // ---- 1. Deal ownership ----

    public function testCreateDealIgnoresForgedOwnershipAndWorkspaceFields(): void
    {
        $deal = $this->deal([
            'owner_id' => 'u-outsider', 'created_by' => 'u-outsider', 'updated_by' => 'u-outsider', 'workspace_id' => $this->workspaceIdB,
        ], 'u-sales');
        $this->assertSame('u-sales', $deal->ownerId);
        $this->assertSame('u-sales', $deal->createdBy);
        $this->assertSame('u-sales', $deal->updatedBy);
        $this->assertSame($this->workspaceId, $deal->workspaceId);
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceIdB));
    }

    public function testCreateDealForLeadOwnedByActiveMemberKeepsLeadOwner(): void
    {
        $leadId = $this->lead($this->workspaceId, [], 'u-sales2');
        $deal = $this->deal(['lead_id' => $leadId, 'owner_id' => 'u-outsider'], 'user-admin');
        $this->assertSame('u-sales2', $deal->ownerId);
        $this->assertSame('user-admin', $deal->createdBy);
    }

    public function testCreateDealForLeadOwnedByDepartedMemberUsesTheActor(): void
    {
        $leadId = $this->lead($this->workspaceId, [], 'u-sales2');
        $this->db->execute('DELETE FROM workspace_members WHERE id = ?', ['wm-u-sales2']);
        $deal = $this->deal(['lead_id' => $leadId], 'user-admin');
        $this->assertSame('user-admin', $deal->ownerId);
    }

    public function testUpdateDealKeepsOwnerAndAuthorDespiteForgedFields(): void
    {
        $deal = $this->deal([], 'user-admin');
        $updated = $this->dealService()->updateDeal($this->workspaceId, (string) $deal->id, [
            'name' => 'Renamed', 'pipeline_stage_id' => 'st-a',
            'owner_id' => 'u-sales2', 'created_by' => 'u-outsider', 'updated_by' => 'u-outsider', 'workspace_id' => $this->workspaceIdB,
        ], 'u-sales');
        $stored = $this->dealService()->getDeal($this->workspaceId, (string) $deal->id);
        $this->assertNotNull($stored);
        $this->assertSame('Renamed', $updated->name);
        $this->assertSame('user-admin', $stored->ownerId);
        $this->assertSame('user-admin', $stored->createdBy);
        $this->assertSame('u-sales', $stored->updatedBy);
        $this->assertSame($this->workspaceId, $stored->workspaceId);
    }

    public function testManagerCanTransferOwnerToAnActiveMember(): void
    {
        $deal = $this->deal([], 'user-admin');
        $moved = $this->dealService()->transferOwner($this->workspaceId, (string) $deal->id, 'u-sales2', 'u-manager');
        $this->assertSame('u-sales2', $moved->ownerId);
        $stored = $this->dealService()->getDeal($this->workspaceId, (string) $deal->id);
        $this->assertSame('u-sales2', $stored->ownerId);
        $this->assertSame('u-manager', $stored->updatedBy);
        $this->assertSame('user-admin', $stored->createdBy);
    }

    public function testTransferToNonMemberOrMemberOfAnotherWorkspaceIsRejected(): void
    {
        $deal = $this->deal([], 'user-admin');
        foreach (['u-outsider', 'nobody-at-all'] as $target) {
            $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->dealService()->transferOwner($this->workspaceId, (string) $deal->id, $target, 'user-admin'));
        }
        $this->assertSame('user-admin', $this->dealService()->getDeal($this->workspaceId, (string) $deal->id)->ownerId);
    }

    public function testSalesAndViewOnlyCannotTransferOwnership(): void
    {
        $deal = $this->deal([], 'user-admin');
        foreach (['u-sales', 'u-view'] as $actor) {
            $this->assertRejected(ActionNotAllowedException::class, fn () => $this->dealService()->transferOwner($this->workspaceId, (string) $deal->id, 'u-sales2', $actor));
        }
        $this->assertSame('user-admin', $this->dealService()->getDeal($this->workspaceId, (string) $deal->id)->ownerId);
    }

    public function testNonMemberAndMissingActorCannotCreateOrUpdateDeals(): void
    {
        $deal = $this->deal([], 'user-admin');
        foreach (['u-outsider', null, ''] as $actor) {
            $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->dealService()->createDeal($this->workspaceId, ['name' => 'X', 'pipeline_stage_id' => 'st-a'], $actor));
            $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->dealService()->updateDeal($this->workspaceId, (string) $deal->id, ['name' => 'X', 'pipeline_stage_id' => 'st-a'], $actor));
        }
        $this->assertSame(1, $this->dealService()->countDeals($this->workspaceId));
        $this->assertSame('Deal', $this->dealService()->getDeal($this->workspaceId, (string) $deal->id)->name);
    }

    public function testViewOnlyCannotCreateOrUpdateDeals(): void
    {
        $deal = $this->deal([], 'user-admin');
        $this->assertRejected(ActionNotAllowedException::class, fn () => $this->deal(['name' => 'X'], 'u-view'));
        $this->assertRejected(ActionNotAllowedException::class, fn () => $this->dealService()->updateDeal($this->workspaceId, (string) $deal->id, ['name' => 'X', 'pipeline_stage_id' => 'st-a'], 'u-view'));
        $this->assertSame(1, $this->dealService()->countDeals($this->workspaceId));
        $this->assertSame('Deal', $this->dealService()->getDeal($this->workspaceId, (string) $deal->id)->name);
    }

    // ---- 2. Deal to Lead relationships ----

    public function testValidRelationshipsAreAcceptedOnCreateAndUpdate(): void
    {
        $org = $this->org($this->workspaceId, 'Acme');
        $contact = $this->contact($this->workspaceId, $org);
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org, 'contact_id' => $contact]);
        $deal = $this->deal(['organization_id' => $org, 'contact_id' => $contact, 'lead_id' => $leadId]);
        $this->assertSame($org, $deal->organizationId);
        $this->assertSame($contact, $deal->contactId);
        $this->assertSame($leadId, $deal->leadId);
        $again = $this->dealService()->updateDeal($this->workspaceId, (string) $deal->id, [
            'name' => 'Still valid', 'pipeline_stage_id' => 'st-a', 'organization_id' => $org, 'contact_id' => $contact, 'lead_id' => $leadId,
        ], 'user-admin');
        $this->assertSame('Still valid', $again->name);
    }

    public function testOrganizationMismatchWithTheLeadIsRejected(): void
    {
        $org1 = $this->org($this->workspaceId, 'One');
        $org2 = $this->org($this->workspaceId, 'Two');
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org1]);
        $this->assertRejected(InvalidRelationshipException::class, fn () => $this->deal(['organization_id' => $org2, 'lead_id' => $leadId]));
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testContactMismatchWithTheLeadIsRejected(): void
    {
        $org = $this->org($this->workspaceId, 'One');
        $c1 = $this->contact($this->workspaceId, $org, 'Ann');
        $c2 = $this->contact($this->workspaceId, $org, 'Bob');
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org, 'contact_id' => $c1]);
        $this->assertRejected(InvalidRelationshipException::class, fn () => $this->deal(['organization_id' => $org, 'contact_id' => $c2, 'lead_id' => $leadId]));
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testContactOfAnotherOrganizationIsRejected(): void
    {
        $org1 = $this->org($this->workspaceId, 'One');
        $org2 = $this->org($this->workspaceId, 'Two');
        $foreignContact = $this->contact($this->workspaceId, $org2);
        $this->assertRejected(InvalidRelationshipException::class, fn () => $this->deal(['organization_id' => $org1, 'contact_id' => $foreignContact]));
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testCrossWorkspaceLeadIsRejected(): void
    {
        $leadB = $this->lead($this->workspaceIdB);
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->deal(['lead_id' => $leadB]));
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->deal(['lead_id' => 'no-such-lead']));
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testCrossWorkspaceContactAndOrganizationAreRejected(): void
    {
        $orgB = $this->org($this->workspaceIdB, 'Beta');
        $contactB = $this->contact($this->workspaceIdB, $orgB);
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->deal(['organization_id' => $orgB]));
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->deal(['contact_id' => $contactB]));
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testUpdatingAValidDealIntoAnInvalidOneIsRefusedAndChangesNothing(): void
    {
        $org1 = $this->org($this->workspaceId, 'One');
        $org2 = $this->org($this->workspaceId, 'Two');
        $c1 = $this->contact($this->workspaceId, $org1, 'Ann');
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org1, 'contact_id' => $c1]);
        $deal = $this->deal(['organization_id' => $org1, 'contact_id' => $c1, 'lead_id' => $leadId]);
        $foreignLead = $this->lead($this->workspaceIdB);
        $c2 = $this->contact($this->workspaceId, $org2, 'Cy');
        $bad = [
            ['organization_id' => $org2, 'contact_id' => $c1, 'lead_id' => $leadId],
            ['organization_id' => $org1, 'contact_id' => $c2, 'lead_id' => $leadId],
            ['organization_id' => $org1, 'contact_id' => $c1, 'lead_id' => $foreignLead],
        ];
        foreach ($bad as $change) {
            $this->assertRejected(\Throwable::class, fn () => $this->dealService()->updateDeal($this->workspaceId, (string) $deal->id, $change + ['name' => 'Changed', 'pipeline_stage_id' => 'st-a'], 'u-sales'));
        }
        $stored = $this->dealService()->getDeal($this->workspaceId, (string) $deal->id);
        $this->assertSame('Deal', $stored->name);
        $this->assertSame($org1, $stored->organizationId);
        $this->assertSame($c1, $stored->contactId);
        $this->assertSame($leadId, $stored->leadId);
        $this->assertSame('user-admin', $stored->updatedBy);
    }

    // ---- 3. Atomic conversion ----

    private function convert(?string $by = 'user-admin', string $leadId = '', array $extra = []): array
    {
        return $this->leadService()->convertToDeal($this->workspaceId, $leadId, $extra + ['pipeline_stage_id' => 'st-a'], $by);
    }

    public function testFailureAfterTheDealInsertRollsBackEverything(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $failingDeals = new class ($this->db) extends DealRepository {
            public function save(object $entity): string
            {
                parent::save($entity);
                throw new \RuntimeException('injected after insert');
            }
        };
        $svc = new LeadService(new LeadRepository($this->db), $failingDeals, new AuditLogRepository($this->db), $this->db);
        $audit = $this->auditCount();
        $this->assertRejected(\RuntimeException::class, fn () => $svc->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], 'user-admin'));
        $this->assertLeadUntouched($leadId, $before);
        $this->assertSame($audit, $this->auditCount());
    }

    public function testFailureWhileLinkingTheLeadRollsBackTheClaimAndTheDeal(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $failingLeads = new class ($this->db) extends LeadRepository {
            public function linkConvertedDeal(string $workspaceId, string $leadId, string $dealId): void
            {
                throw new \RuntimeException('injected while linking');
            }
        };
        $svc = new LeadService($failingLeads, new DealRepository($this->db), new AuditLogRepository($this->db), $this->db);
        $this->assertRejected(\RuntimeException::class, fn () => $svc->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], 'user-admin'));
        $this->assertLeadUntouched($leadId, $before);
    }

    public function testFailureAfterTheLinkRollsBackAndALaterConversionStillWorks(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $failingDeals = new class ($this->db) extends DealRepository {
            public function findInWorkspace(string $workspaceId, string $id): ?object
            {
                throw new \RuntimeException('injected on read-back');
            }
        };
        $svc = new LeadService(new LeadRepository($this->db), $failingDeals, new AuditLogRepository($this->db), $this->db);
        $audit = $this->auditCount();
        $this->assertRejected(\RuntimeException::class, fn () => $svc->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], 'user-admin'));
        $this->assertLeadUntouched($leadId, $before);
        $this->assertSame($audit, $this->auditCount());
        $ok = $this->convert('user-admin', $leadId);
        $this->assertTrue($ok['lead']->isConverted());
        $this->assertSame(1, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testRepeatedConversionIsRefusedAndKeepsOneDeal(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $first = $this->convert('user-admin', $leadId);
        $this->assertRejected(\DomainException::class, fn () => $this->convert('u-sales', $leadId));
        $this->assertRejected(\DomainException::class, fn () => $this->convert('user-admin', $leadId));
        $this->assertSame(1, $this->dealService()->countDeals($this->workspaceId));
        $this->assertSame($first['deal']->id, $this->leadService()->getLead($this->workspaceId, $leadId)->convertedDealId);
    }

    public function testRequestThatReadTheLeadBeforeAnotherConvertedItLosesTheClaim(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $stale = new class ($this->db) extends LeadRepository {
            private array $snapshot = [];

            public function findInWorkspace(string $workspaceId, string $id): ?object
            {
                return $this->snapshot[$id] ??= parent::findInWorkspace($workspaceId, $id);
            }
        };
        $staleSvc = new LeadService($stale, new DealRepository($this->db), new AuditLogRepository($this->db), $this->db);
        $this->assertFalse($stale->findInWorkspace($this->workspaceId, $leadId)->isConverted());
        $winner = $this->convert('user-admin', $leadId);
        $this->assertRejected(\DomainException::class, fn () => $staleSvc->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], 'u-sales'));
        $this->assertSame(1, $this->dealService()->countDeals($this->workspaceId));
        $this->assertSame($winner['deal']->id, $this->leadService()->getLead($this->workspaceId, $leadId)->convertedDealId);
    }

    public function testClaimForConversionSucceedsOnlyOnce(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $repo = new LeadRepository($this->db);
        $this->assertTrue($repo->claimForConversion($this->workspaceId, $leadId, 'user-admin'));
        $this->assertFalse($repo->claimForConversion($this->workspaceId, $leadId, 'u-sales'));
        $this->assertFalse($repo->claimForConversion($this->workspaceIdB, $leadId, 'user-admin'));
    }

    public function testForeignStageIsRefusedAndRollsTheClaimBack(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->convert('user-admin', $leadId, ['pipeline_stage_id' => 'st-b']));
        $this->assertLeadUntouched($leadId, $before);
    }

    public function testInconsistentLegacyLeadIsRefusedInsideTheTransaction(): void
    {
        $org1 = $this->org($this->workspaceId, 'One');
        $org2 = $this->org($this->workspaceId, 'Two');
        $c1 = $this->contact($this->workspaceId, $org1);
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org1, 'contact_id' => $c1]);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        // The contact moved to another organization after the lead was written.
        $this->db->execute('UPDATE contacts SET organization_id = ? WHERE id = ?', [$org2, $c1]);
        $this->assertRejected(InvalidRelationshipException::class, fn () => $this->convert('user-admin', $leadId));
        $this->assertLeadUntouched($leadId, $before);
    }

    public function testConversionStillAppliesTheOwnerRuleAndIgnoresForgedFields(): void
    {
        $leadId = $this->lead($this->workspaceId, [], 'u-sales2');
        $res = $this->convert('u-manager', $leadId, ['owner_id' => 'u-outsider', 'created_by' => 'u-outsider', 'updated_by' => 'u-outsider', 'workspace_id' => $this->workspaceIdB]);
        $this->assertSame('u-sales2', $res['deal']->ownerId);
        $this->assertSame('u-manager', $res['deal']->createdBy);
        $this->assertSame('u-manager', $res['deal']->updatedBy);
        $this->assertSame($this->workspaceId, $res['deal']->workspaceId);
        $this->assertSame($leadId, $res['deal']->leadId);
    }

    // ---- 4. Service-level authorization ----

    public function testOwnerAdminManagerAndSalesCanConvert(): void
    {
        foreach (['u-owner', 'user-admin', 'u-manager', 'u-sales'] as $actor) {
            $leadId = $this->lead($this->workspaceId, ['name' => 'Lead of ' . $actor]);
            $res = $this->convert($actor, $leadId);
            $this->assertTrue($res['lead']->isConverted(), $actor);
            $this->assertSame($actor, $res['deal']->createdBy);
        }
        $this->assertSame(4, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testViewOnlyCannotConvertEvenThroughTheService(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $audit = $this->auditCount();
        $this->assertRejected(ActionNotAllowedException::class, fn () => $this->convert('u-view', $leadId));
        $this->assertLeadUntouched($leadId, $before);
        $this->assertSame($audit, $this->auditCount());
    }

    public function testNonMemberUnknownRoleAndMissingActorCannotConvert(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $before = $this->leadService()->getLead($this->workspaceId, $leadId)->qualificationStatus;
        $this->db->execute('UPDATE workspace_members SET role = ? WHERE id = ?', ['guest', 'wm-u-sales2']);
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->convert('u-outsider', $leadId));
        $this->assertRejected(CrossWorkspaceAccessException::class, fn () => $this->convert(null, $leadId));
        $this->assertRejected(ActionNotAllowedException::class, fn () => $this->convert('u-sales2', $leadId));
        $this->assertLeadUntouched($leadId, $before);
    }

    public function testRolePolicyForOwnerAdminManagerSalesAndViewOnly(): void
    {
        $expected = [
            'owner' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => true, 'convert' => true],
            'admin' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => true, 'convert' => true],
            'manager' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => true, 'convert' => true],
            'sales' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => false, 'convert' => true],
            'view_only' => ['view' => true, 'create' => false, 'edit' => false, 'delete' => false, 'convert' => false],
        ];
        foreach ($expected as $role => $actions) {
            foreach ($actions as $action => $allowed) {
                $this->assertSame($allowed, Roles::allows($role, $action), $role . ' ' . $action);
            }
        }
        $perm = new PermissionRepository($this->db);
        $ws = new Workspace($this->workspaceId, 'VENDRE Sales', 'vendre-sales', 'VS', true, new \DateTimeImmutable());
        $owner = new User('u-owner', 'u-owner@vendre.test', '', 'Owner', 'sales', true, new \DateTimeImmutable());
        $viewer = new User('u-view', 'u-view@vendre.test', '', 'Viewer', 'sales', true, new \DateTimeImmutable());
        $this->assertTrue($perm->can($owner, 'convert', 'lead', $ws));
        $this->assertTrue($perm->can($owner, 'delete', 'deal', $ws));
        $this->assertTrue($perm->can($viewer, 'view', 'lead', $ws));
        $this->assertFalse($perm->can($viewer, 'convert', 'lead', $ws));
    }
}
