<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

/**
 * Lead-to-deal conversion: owner and author come from the server, the actor must
 * be a member, and every linked record must be in the same workspace and fit.
 */
final class LeadConversionSecurityTest extends IntegrationTestCase
{
    private string $memberId = 'user-member';
    private string $outsiderId = 'user-outsider';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->execute(
            'INSERT INTO `users` (`id`, `email`, `password_hash`, `name`, `role`, `is_active`) VALUES (?, ?, ?, ?, ?, 1), (?, ?, ?, ?, ?, 1)',
            [$this->memberId, 'member@vendre.test', 'x', 'Member', 'sales', $this->outsiderId, 'outsider@vendre.test', 'x', 'Outsider', 'sales']
        );
        // user-member belongs to workspace A only; user-outsider to none.
        $this->db->execute(
            'INSERT INTO `workspace_members` (`id`, `workspace_id`, `user_id`, `role`) VALUES (?, ?, ?, ?)',
            ['wm3', $this->workspaceId, $this->memberId, 'sales']
        );
        foreach (['st-a' => $this->workspaceId, 'st-b' => $this->workspaceIdB] as $id => $ws) {
            $this->db->execute(
                'INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`, `is_default`, `is_closed_won`, `is_closed_lost`) VALUES (?, ?, ?, ?, 1, 0, 0, 0)',
                [$id, $ws, 'New', 'new-' . $id]
            );
        }
    }

    /** @param array<string, mixed> $raw */
    private function lead(string $workspaceId, array $raw = [], ?string $by = null): string
    {
        return (string) $this->leadService()->createLead($workspaceId, $raw + ['name' => 'Lead'], $by ?? $this->userId)->id;
    }

    private function org(string $workspaceId, string $name): string
    {
        return (string) $this->orgService()->createOrganization($workspaceId, ['name' => $name], $this->userId)->id;
    }

    private function contact(string $workspaceId, string $orgId): string
    {
        return (string) $this->contactService()->createContact($workspaceId, ['first_name' => 'Ann', 'last_name' => 'Lee', 'organization_id' => $orgId], $this->userId)->id;
    }

    private function assertLeadUntouched(string $workspaceId, string $leadId): void
    {
        $lead = $this->leadService()->getLead($workspaceId, $leadId);
        $this->assertNotNull($lead);
        $this->assertFalse($lead->isConverted());
        $this->assertNull($lead->convertedDealId);
        $this->assertSame(0, $this->dealService()->countDeals($workspaceId));
    }

    public function testLegitimateConversionKeepsLeadOwnerAndRecordsActorAsAuthor(): void
    {
        $org = $this->org($this->workspaceId, 'Acme');
        $contact = $this->contact($this->workspaceId, $org);
        $leadId = $this->lead($this->workspaceId, ['organization_id' => $org, 'contact_id' => $contact], $this->memberId);

        $deal = $this->leadService()->convertToDeal($this->workspaceId, $leadId, [
            'pipeline_stage_id' => 'st-a', 'name' => 'Acme deal', 'value' => '2500', 'currency' => 'EGP', 'probability' => '30',
        ], $this->userId)['deal'];

        $this->assertSame($this->workspaceId, $deal->workspaceId);
        $this->assertSame('st-a', $deal->pipelineStageId);
        $this->assertSame($org, $deal->organizationId);
        $this->assertSame($contact, $deal->contactId);
        $this->assertSame($leadId, $deal->leadId);
        $this->assertSame($this->memberId, $deal->ownerId);
        $this->assertSame($this->userId, $deal->createdBy);
        $this->assertSame(2500.0, $deal->value);
        $stored = $this->leadService()->getLead($this->workspaceId, $leadId);
        $this->assertNotNull($stored);
        $this->assertTrue($stored->isConverted());
        $this->assertSame($deal->id, $stored->convertedDealId);
        $this->assertSame($this->memberId, $stored->ownerId);
    }

    public function testManipulatedOwnerCreatedByAndWorkspaceAreIgnored(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $deal = $this->leadService()->convertToDeal($this->workspaceId, $leadId, [
            'pipeline_stage_id' => 'st-a',
            'owner_id' => $this->outsiderId,
            'created_by' => $this->outsiderId,
            'updated_by' => $this->outsiderId,
            'workspace_id' => $this->workspaceIdB,
        ], $this->userId)['deal'];

        $this->assertSame($this->userId, $deal->ownerId);
        $this->assertSame($this->userId, $deal->createdBy);
        $this->assertSame($this->userId, $deal->updatedBy);
        $this->assertSame($this->workspaceId, $deal->workspaceId);
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceIdB));
    }

    public function testMemberCannotTakeOverTheLeadOwnerByConverting(): void
    {
        $leadId = $this->lead($this->workspaceId);
        $deal = $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a', 'owner_id' => $this->memberId], $this->memberId)['deal'];
        $this->assertSame($this->userId, $deal->ownerId);
        $this->assertSame($this->memberId, $deal->createdBy);
    }

    public function testOwnerWhoLeftTheWorkspaceIsReplacedByTheActor(): void
    {
        $leadId = $this->lead($this->workspaceId, [], $this->memberId);
        $this->db->execute('DELETE FROM `workspace_members` WHERE `id` = ?', ['wm3']);
        $deal = $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], $this->userId)['deal'];
        $this->assertSame($this->userId, $deal->ownerId);
    }

    public function testDirectCallWithoutUserIsRefused(): void
    {
        $leadId = $this->lead($this->workspaceId);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a']);
            $this->fail('A conversion without a user must be refused.');
        } catch (CrossWorkspaceAccessException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
    }

    public function testDirectCallByNonMemberIsRefused(): void
    {
        $leadId = $this->lead($this->workspaceId);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], $this->outsiderId);
            $this->fail('A non-member must not convert.');
        } catch (CrossWorkspaceAccessException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
    }

    public function testMemberOfAnotherWorkspaceIsRefused(): void
    {
        $leadId = $this->lead($this->workspaceIdB);
        try {
            $this->leadService()->convertToDeal($this->workspaceIdB, $leadId, ['pipeline_stage_id' => 'st-b'], $this->memberId);
            $this->fail('A member of A must not convert in B.');
        } catch (CrossWorkspaceAccessException) {
        }
        $this->assertLeadUntouched($this->workspaceIdB, $leadId);
    }

    public function testLeadOfAnotherWorkspaceIsNotFound(): void
    {
        $leadId = $this->lead($this->workspaceIdB);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], $this->userId);
            $this->fail('A lead of another workspace must not convert.');
        } catch (\DomainException) {
        }
        $this->assertLeadUntouched($this->workspaceIdB, $leadId);
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }

    public function testStageOfAnotherWorkspaceIsRefusedAndNothingIsWritten(): void
    {
        $leadId = $this->lead($this->workspaceId);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-b'], $this->userId);
            $this->fail('A foreign stage must be refused.');
        } catch (CrossWorkspaceAccessException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceIdB));
    }

    public function testMissingStageIsRefused(): void
    {
        $leadId = $this->lead($this->workspaceId);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => ''], $this->userId);
            $this->fail('A conversion without a stage must be refused.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
    }

    public function testLegacyLeadWithMismatchedContactCannotBeConverted(): void
    {
        $orgX = $this->org($this->workspaceId, 'Org X');
        $contactY = $this->contact($this->workspaceId, $this->org($this->workspaceId, 'Org Y'));
        $leadId = $this->lead($this->workspaceId);
        // A legacy row written before the repository check existed.
        $this->db->execute('UPDATE `leads` SET `organization_id` = ?, `contact_id` = ? WHERE `id` = ?', [$orgX, $contactY, $leadId]);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], $this->userId);
            $this->fail('A lead whose contact is in another organization must not convert.');
        } catch (InvalidRelationshipException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
    }

    public function testLegacyLeadWithForeignOrganizationCannotBeConverted(): void
    {
        $foreignOrg = $this->org($this->workspaceIdB, 'Foreign Org');
        $leadId = $this->lead($this->workspaceId);
        $this->db->execute('UPDATE `leads` SET `organization_id` = ? WHERE `id` = ?', [$foreignOrg, $leadId]);
        try {
            $this->leadService()->convertToDeal($this->workspaceId, $leadId, ['pipeline_stage_id' => 'st-a'], $this->userId);
            $this->fail('A lead linked to another workspace must not convert.');
        } catch (CrossWorkspaceAccessException) {
        }
        $this->assertLeadUntouched($this->workspaceId, $leadId);
    }

    public function testDealRepositoryRefusesContactOfAnotherOrganization(): void
    {
        $orgX = $this->org($this->workspaceId, 'Org X');
        $contactY = $this->contact($this->workspaceId, $this->org($this->workspaceId, 'Org Y'));
        try {
            $this->dealService()->createDeal($this->workspaceId, [
                'name' => 'Mismatch', 'pipeline_stage_id' => 'st-a', 'organization_id' => $orgX, 'contact_id' => $contactY,
            ], $this->userId);
            $this->fail('A deal whose contact is in another organization must be refused.');
        } catch (InvalidRelationshipException) {
        }
        $this->assertSame(0, $this->dealService()->countDeals($this->workspaceId));
    }
}
