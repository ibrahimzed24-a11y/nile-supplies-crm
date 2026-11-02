<?php

declare(strict_types=1);

// CI only: runs the WordPress migrations and the workspace isolation checks on the
// temporary MySQL service of GitHub Actions. Never point this at a real database.

use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;
use Vendre\Crm\Infrastructure\Persistence\Migrations\MigrationRunner;
use Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;
use Vendre\Crm\Infrastructure\WordPress\WpMigrationRunner;
use Vendre\Crm\Infrastructure\WordPress\WpPermissionRepository;
use Vendre\Crm\Domain\Entities\ResearchRecord;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ResearchRecordRepository;
use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DealRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function update_option(string $name, mixed $value): bool { return true; }
function user_can(int $userId, string $cap): bool { return true; }

final class CiWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;

    public function __construct(private PDO $pdo) {}

    public function prepare(string $format, mixed $value): string
    {
        return match ($format) {
            '%d' => (string) (int) $value,
            '%f' => (string) (float) $value,
            default => $this->pdo->quote((string) $value),
        };
    }

    public function get_results(string $sql, string $mode): ?array
    {
        $this->last_error = '';
        try {
            return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return null;
        }
    }

    public function query(string $sql): int|false
    {
        $this->last_error = '';
        try {
            $n = $this->pdo->exec($sql);
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return (int) $n;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
}

$pdo = new PDO((string) getenv('VENDRE_CI_DB_DSN'), (string) getenv('VENDRE_CI_DB_USER'), (string) getenv('VENDRE_CI_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = new WpDatabase(new CiWpdb($pdo));
$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    $failed += $ok ? 0 : 1;
};

$runner = new WpMigrationRunner($db, dirname(__DIR__, 2) . '/src/Infrastructure/Persistence/Migrations');
$check('16 migrations applied', count($runner->run()) === 16);
$check('second run applies nothing', $runner->run() === []);
$tables = $pdo->query("SHOW TABLES LIKE 'wp\\_vendre\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$check('15 prefixed tables (14 + migrations)', count($tables) === 15);

$db->execute("INSERT INTO workspaces (id, name, slug, code, is_active) VALUES ('ws-a', 'VENDRE Sales', 'vendre-sales', 'VS', 1), ('ws-b', 'Agency Sales', 'agency-sales', 'AS', 1)");
$db->execute("INSERT INTO users (id, email, password_hash, name, role, is_active) VALUES ('7', 'sales@example.test', '', 'Sales', 'sales', 1)");
$db->execute("INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES ('m-1', 'ws-a', '7', 'sales')");

$perm = new WpPermissionRepository($db);
$user = new User('7', 'sales@example.test', '', 'Sales', 'sales', true, new DateTimeImmutable());
$now = new DateTimeImmutable();
$wsA = new Workspace('ws-a', 'VENDRE Sales', 'vendre-sales', 'VS', true, $now);
$wsB = new Workspace('ws-b', 'Agency Sales', 'agency-sales', 'AS', true, $now);
$ids = array_map(static fn (Workspace $w): string => $w->id, $perm->workspacesFor($user));
$check('sales user sees only VENDRE Sales', $ids === ['ws-a']);
$check('member of ws-a', $perm->isMember('7', 'ws-a'));
$check('not a member of ws-b', !$perm->isMember('7', 'ws-b'));
$check('sales can view in ws-a', $perm->can($user, 'view', 'lead', $wsA));
$check('sales cannot delete in ws-a', !$perm->can($user, 'delete', 'lead', $wsA));
$check('no access to ws-b', !$perm->can($user, 'view', 'lead', $wsB));
try {
    $db->execute("DELETE FROM workspaces WHERE id = 'ws-b'");
    $check('workspace delete blocked without confirmation', false);
} catch (RuntimeException $e) {
    $check('workspace delete blocked without confirmation', true);
}
$check('both workspaces still exist', (int) $pdo->query('SELECT COUNT(*) FROM wp_vendre_workspaces')->fetchColumn() === 2);

// Option C: no CASCADE left; workspace and user foreign keys are RESTRICT.
$rules = $pdo->query("SELECT DELETE_RULE, COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'wp\\_vendre\\_%' GROUP BY DELETE_RULE")->fetchAll(PDO::FETCH_KEY_PAIR);
echo 'delete rules: ' . json_encode($rules) . PHP_EOL;
$check('no ON DELETE CASCADE left', !isset($rules['CASCADE']));
$check('35 RESTRICT foreign keys (12 workspace + 22 user + pipeline stage)', (int) ($rules['RESTRICT'] ?? 0) === 35);

// Cross-workspace ids and manipulated requests.
$orgs = new OrganizationRepository($db);
$orgs->save(new Organization(null, 'ws-a', 'Acme Corp', null, null, null, null, null, null, null, null, null, null, [], '7', null, $now));
$check('cross-workspace: ws-a organization not listed in ws-b', $orgs->findByWorkspace('ws-b') === []);
$check('ws-a lists its organization', count($orgs->findByWorkspace('ws-a')) === 1);
$orgAId = (string) $orgs->findByWorkspace('ws-a')[0]->id;
$check('scoped find: ws-b cannot read the ws-a organization', $orgs->findInWorkspace('ws-b', $orgAId) === null);
$check('scoped find: ws-a reads its organization', $orgs->findInWorkspace('ws-a', $orgAId) !== null);
$check('scoped delete: ws-b cannot delete the ws-a organization', $orgs->deleteInWorkspace('ws-b', $orgAId) === false);
$forged = "ws-b' OR '1'='1";
$check('manipulated workspace id: no membership', !$perm->isMember('7', $forged));
$check('manipulated workspace id: no rows', $orgs->findByWorkspace($forged) === []);
$check('manipulated workspace id: no permission', !$perm->can($user, 'view', 'lead', new Workspace($forged, 'x', 'x', 'X', true, $now)));

// RESTRICT: records keep their workspace and user.
try {
    $db->deleteWorkspace('ws-a');
    $check('workspace with records refused', false);
} catch (DeletionBlockedException $e) {
    $check('workspace with records refused with counts', ($e->counts['organizations'] ?? 0) === 1);
}
try {
    $db->deleteUser('7');
    $check('user with records refused', false);
} catch (DeletionBlockedException $e) {
    $check('user with records refused with counts', ($e->counts['workspace_members'] ?? 0) === 1);
}
try {
    $pdo->exec("DELETE FROM wp_vendre_workspaces WHERE id = 'ws-a'");
    $check('MySQL RESTRICT refuses direct workspace delete', false);
} catch (PDOException $e) {
    $check('MySQL RESTRICT refuses direct workspace delete', str_contains($e->getMessage(), '1451'));
}
try {
    $pdo->exec("DELETE FROM wp_vendre_users WHERE id = '7'");
    $check('MySQL RESTRICT refuses direct user delete', false);
} catch (PDOException $e) {
    $check('MySQL RESTRICT refuses direct user delete', str_contains($e->getMessage(), '1451'));
}
try {
    $db->execute('TRUNCATE TABLE organizations');
    $check('TRUNCATE blocked', false);
} catch (RuntimeException $e) {
    $check('TRUNCATE blocked', true);
}
$check('organization still there', (int) $pdo->query('SELECT COUNT(*) FROM wp_vendre_organizations')->fetchColumn() === 1);

// Organization with dependents: the delete is refused, the dependents stay, and the message is safe.
try {
    $orgs->save(new Organization(null, 'ws-a', 'Has Dependents', null, null, null, null, null, null, null, null, null, null, [], '7', null, $now));
    $depOrgId = '';
    foreach ($orgs->findByWorkspace('ws-a') as $o) {
        if ($o->name === 'Has Dependents') {
            $depOrgId = (string) $o->id;
        }
    }
    $db->execute("INSERT INTO contacts (id, workspace_id, organization_id, first_name, last_name, created_by) VALUES ('ct-dep-1', 'ws-a', " . $pdo->quote($depOrgId) . ", 'Dep', 'Endent', '7')");
    try {
        $orgs->deleteInWorkspace('ws-a', $depOrgId);
        $check('organization with a contact: delete refused', false);
    } catch (DeletionBlockedException $e) {
        $check('organization with a contact: delete refused with counts', ($e->counts['contacts'] ?? 0) === 1);
        $msg = $e->getMessage();
        echo 'organization delete message: ' . $msg . PHP_EOL;
        $check('organization delete message is safe (no SQL, table or id)', $msg === 'This organization still has linked records.' && preg_match('/SQLSTATE|wp_vendre|select|organization_id/i', $msg) === 0 && !str_contains($msg, $depOrgId));
    }
    $check('organization with a contact: organization still there', (int) $pdo->query('SELECT COUNT(*) FROM wp_vendre_organizations WHERE id = ' . $pdo->quote($depOrgId))->fetchColumn() === 1);
    $check('organization with a contact: contact still there and still linked', $pdo->query("SELECT organization_id FROM wp_vendre_contacts WHERE id = 'ct-dep-1'")->fetchColumn() === $depOrgId);
    $pdo->exec("DELETE FROM wp_vendre_contacts WHERE id = 'ct-dep-1'");
    $check('organization without dependents: delete allowed', $orgs->deleteInWorkspace('ws-a', $depOrgId) === true);
} catch (Throwable $e) {
    echo 'organization dependents error: ' . $e->getMessage() . PHP_EOL;
    $check('organization dependents smoke', false);
}

// Research: the linked record must be in the workspace and the reviewer an active member.
try {
    $research = new ResearchRecordRepository($db);
    $pdo->exec("INSERT INTO wp_vendre_contacts (id, workspace_id, first_name, last_name, created_by) VALUES ('ct-res-a', 'ws-a', 'Res', 'A', '7'), ('ct-res-b', 'ws-b', 'Res', 'B', '7')");
    $newResearch = static fn (string $ws, string $type, string $related, ?string $reviewer): ResearchRecord => new ResearchRecord(null, $ws, $type, $related, 'Company website', null, null, null, 'researched', null, $reviewer, null, '7', $now);
    $refused = static function (callable $fn, string $class): bool {
        try {
            $fn();
            return false;
        } catch (Throwable $e) {
            return $e instanceof $class;
        }
    };
    $check('research: contact from another workspace refused', $refused(fn () => $research->save($newResearch('ws-a', 'contact', 'ct-res-b', null)), CrossWorkspaceAccessException::class));
    $check('research: missing related record refused', $refused(fn () => $research->save($newResearch('ws-a', 'contact', 'no-such-contact', null)), CrossWorkspaceAccessException::class));
    $check('research: unknown related type refused', $refused(fn () => $research->save($newResearch('ws-a', 'workspace', 'ws-a', null)), InvalidRelationshipException::class));
    $check('research: reviewer who is not a member refused', $refused(fn () => $research->save($newResearch('ws-b', 'contact', 'ct-res-b', '7')), InvalidRelationshipException::class));
    $check('research: nothing written by refused saves', (int) $pdo->query('SELECT COUNT(*) FROM wp_vendre_research_records')->fetchColumn() === 0);
    $savedId = $research->save($newResearch('ws-a', 'contact', 'ct-res-a', '7'));
    $check('research: own contact with member reviewer saved', $research->findInWorkspace('ws-a', $savedId) !== null);
    $check('research: not visible from another workspace', $research->findInWorkspace('ws-b', $savedId) === null);
    $check('research: deleted in its own workspace', $research->deleteInWorkspace('ws-a', $savedId) === true);
    $pdo->exec("DELETE FROM wp_vendre_contacts WHERE id IN ('ct-res-a', 'ct-res-b')");
} catch (Throwable $e) {
    echo 'research error: ' . $e->getMessage() . PHP_EOL;
    $check('research smoke', false);
}

// Leads: linked organization and contact must be in the workspace and fit together.
try {
    $orgs->save(new Organization(null, 'ws-a', 'Lead Org X', null, null, null, null, null, null, null, null, null, null, [], '7', null, $now));
    $orgs->save(new Organization(null, 'ws-a', 'Lead Org Y', null, null, null, null, null, null, null, null, null, null, [], '7', null, $now));
    $leadOrgX = '';
    $leadOrgY = '';
    foreach ($orgs->findByWorkspace('ws-a') as $o) {
        if ($o->name === 'Lead Org X') {
            $leadOrgX = (string) $o->id;
        } elseif ($o->name === 'Lead Org Y') {
            $leadOrgY = (string) $o->id;
        }
    }
    $db->execute("INSERT INTO contacts (id, workspace_id, organization_id, first_name, last_name, created_by) VALUES ('ct-lead-x', 'ws-a', " . $pdo->quote($leadOrgX) . ", 'Lead', 'Contact', '7')");
    $leads = new LeadRepository($db);
    $newLead = static fn (?string $org, ?string $contact, string $name): Lead => new Lead(
        null, 'ws-a', $org, $contact, $name, null, null, null, null, null, null, 'new', null, null, null,
        'unverified', [], null, '7', null, '7', '7', $now
    );
    try {
        $leads->save($newLead($leadOrgY, 'ct-lead-x', 'Mismatched Lead'));
        $check('lead with a contact of another organization: refused', false);
    } catch (InvalidRelationshipException $e) {
        $check('lead with a contact of another organization: refused', true);
    }
    try {
        $leads->save(new Lead(null, 'ws-b', null, 'ct-lead-x', 'Foreign Contact Lead', null, null, null, null, null, null, 'new', null, null, null, 'unverified', [], null, '7', null, '7', '7', $now));
        $check('lead in ws-b with a ws-a contact: refused', false);
    } catch (CrossWorkspaceAccessException $e) {
        $check('lead in ws-b with a ws-a contact: refused', true);
    }
    $check('refused leads were not written', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_leads WHERE name IN ('Mismatched Lead', 'Foreign Contact Lead')")->fetchColumn() === 0);
    $leads->save($newLead($leadOrgX, 'ct-lead-x', 'Matching Lead'));
    $check('lead with its organization\'s contact: saved', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_leads WHERE name = 'Matching Lead' AND workspace_id = 'ws-a'")->fetchColumn() === 1);
    $pdo->exec("DELETE FROM wp_vendre_leads WHERE name = 'Matching Lead'");
    $pdo->exec("DELETE FROM wp_vendre_contacts WHERE id = 'ct-lead-x'");
    $pdo->exec('DELETE FROM wp_vendre_organizations WHERE id IN (' . $pdo->quote($leadOrgX) . ', ' . $pdo->quote($leadOrgY) . ')');
} catch (Throwable $e) {
    echo 'lead relationship error: ' . $e->getMessage() . PHP_EOL;
    $check('lead relationship smoke', false);
}

// Permission changes take effect on the next check.
$db->execute("UPDATE workspace_members SET role = 'admin' WHERE id = 'm-1'");
$check('promoted to admin: can delete in ws-a', $perm->can($user, 'delete', 'lead', $wsA));
$db->execute("UPDATE workspace_members SET role = 'view_only' WHERE id = 'm-1'");
$check('demoted to view_only: cannot edit in ws-a', !$perm->can($user, 'edit', 'lead', $wsA));
$db->execute("UPDATE workspaces SET is_active = 0 WHERE id = 'ws-a'");
$check('deactivated workspace: membership no longer counts', !$perm->isMember('7', 'ws-a'));
$db->execute("UPDATE workspaces SET is_active = 1 WHERE id = 'ws-a'");
$db->execute("DELETE FROM workspace_members WHERE id = 'm-1'");
$check('membership removed: no access to ws-a', !$perm->isMember('7', 'ws-a') && !$perm->can($user, 'view', 'lead', $wsA));
$check('empty workspace ws-b can be deleted', $db->deleteWorkspace('ws-b') === 1);


// Batch 5d: pipeline stage deletion guard and atomic lead conversion on the MySQL adapter.
try {
    $db->execute("INSERT INTO workspaces (id, name, slug, code, is_active) VALUES ('ws-5d1', 'Batch 5d One', 'batch-5d-one', 'B1', 1), ('ws-5d2', 'Batch 5d Two', 'batch-5d-two', 'B2', 1)");
    $db->execute("INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES ('m-5d1', 'ws-5d1', '7', 'sales')");
    $stageSql = 'INSERT INTO pipeline_stages (id, workspace_id, name, slug, sort_order, is_default, is_closed_won, is_closed_lost) VALUES (?, ?, ?, ?, 1, 0, 0, 0)';
    $db->execute($stageSql, ['st-5d-used', 'ws-5d1', 'Used', 'used']);
    $db->execute($stageSql, ['st-5d-free', 'ws-5d1', 'Free', 'free']);
    $db->execute($stageSql, ['st-5d-other', 'ws-5d2', 'Other', 'other']);
    $dealRepo = new DealRepository($db);
    $stageDealId = $dealRepo->save(new Deal(null, 'ws-5d1', 'st-5d-used', null, null, null, 'Stage guard deal', 10.0, 'USD', null, 5, null, null, null, '7', '7', '7', $now, null));
    $stageRepo = new PipelineStageRepository($db);
    try {
        $stageRepo->deleteInWorkspace('ws-5d1', 'st-5d-used');
        $check('stage with a deal: deletion rejected', false);
    } catch (DeletionBlockedException $e) {
        $check('stage with a deal: deletion rejected', ($e->counts['deals'] ?? 0) === 1);
    }
    $check('stage with a deal still exists', count($db->query("SELECT id FROM pipeline_stages WHERE id = 'st-5d-used'")) === 1);
    $dealRow = $db->queryFirst('SELECT pipeline_stage_id, name, value FROM deals WHERE id = ?', [$stageDealId]);
    $check('deal on the refused stage is unchanged', $dealRow !== null && $dealRow['pipeline_stage_id'] === 'st-5d-used' && $dealRow['name'] === 'Stage guard deal' && (float) $dealRow['value'] === 10.0);
    $check('stage of another workspace is unaffected', count($db->query("SELECT id FROM pipeline_stages WHERE id = 'st-5d-other' AND workspace_id = 'ws-5d2'")) === 1);
    // A stage of another workspace is not found: false, never an exception that would carry its Deal count.
    $foreignResult = 'not-called';
    $foreignRevealedDeals = false;
    try {
        $foreignResult = $stageRepo->deleteInWorkspace('ws-5d2', 'st-5d-used');
    } catch (DeletionBlockedException $e) {
        $foreignRevealedDeals = true;
    }
    $check('foreign stage: rejected as not found, no Deal count revealed', $foreignResult === false && $foreignRevealedDeals === false);
    $check('foreign stage unchanged (still in its workspace)', count($db->query("SELECT id FROM pipeline_stages WHERE id = 'st-5d-used' AND workspace_id = 'ws-5d1'")) === 1);
    $dealRowAfter = $db->queryFirst('SELECT pipeline_stage_id, name FROM deals WHERE id = ?', [$stageDealId]);
    $check('foreign stage: its deal unchanged', $dealRowAfter !== null && $dealRowAfter['pipeline_stage_id'] === 'st-5d-used' && $dealRowAfter['name'] === 'Stage guard deal');
    $check('unused stage is deleted in its own workspace', $stageRepo->deleteInWorkspace('ws-5d1', 'st-5d-free') === true);
    $check('only the unused stage was deleted', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_pipeline_stages WHERE id IN ('st-5d-used', 'st-5d-other')")->fetchColumn() === 2);

    // Lead conversion is one transaction on $wpdb (START TRANSACTION / COMMIT / ROLLBACK).
    $audit = new AuditLogRepository($db);
    $leadSvc = new LeadService(new LeadRepository($db), $dealRepo, $audit, $db);
    $smokeLead = $leadSvc->createLead('ws-5d1', ['name' => 'Smoke Lead'], '7');
    $failingDeals = new class ($db) extends DealRepository {
        public function findInWorkspace(string $workspaceId, string $id): ?object
        {
            throw new RuntimeException('injected');
        }
    };
    $failingSvc = new LeadService(new LeadRepository($db), $failingDeals, $audit, $db);
    try {
        $failingSvc->convertToDeal('ws-5d1', (string) $smokeLead->id, ['pipeline_stage_id' => 'st-5d-used'], '7');
        $check('MySQL conversion: injected failure surfaces', false);
    } catch (RuntimeException $e) {
        $check('MySQL conversion: injected failure surfaces', $e->getMessage() === 'injected');
    }
    $check('MySQL rollback: no deal was left', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_deals WHERE lead_id = " . $pdo->quote((string) $smokeLead->id))->fetchColumn() === 0);
    $leadRow = $db->queryFirst('SELECT qualification_status, converted_deal_id FROM leads WHERE id = ?', [(string) $smokeLead->id]);
    $check('MySQL rollback: lead is not converted', $leadRow !== null && $leadRow['qualification_status'] !== 'converted' && $leadRow['converted_deal_id'] === null);
    $converted = $leadSvc->convertToDeal('ws-5d1', (string) $smokeLead->id, ['pipeline_stage_id' => 'st-5d-used'], '7');
    $check('MySQL conversion commits deal and lead together', $converted['lead']->isConverted() && $converted['lead']->convertedDealId === $converted['deal']->id && $converted['deal']->ownerId === '7');
    try {
        $leadSvc->convertToDeal('ws-5d1', (string) $smokeLead->id, ['pipeline_stage_id' => 'st-5d-used'], '7');
        $check('MySQL: repeated conversion refused', false);
    } catch (DomainException $e) {
        $check('MySQL: repeated conversion refused', true);
    }
    $check('MySQL: still exactly one deal for the lead', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_deals WHERE lead_id = " . $pdo->quote((string) $smokeLead->id))->fetchColumn() === 1);
    $viewLead = $leadSvc->createLead('ws-5d1', ['name' => 'View Only Lead'], '7');
    $db->execute("UPDATE workspace_members SET role = 'view_only' WHERE id = 'm-5d1'");
    try {
        $leadSvc->convertToDeal('ws-5d1', (string) $viewLead->id, ['pipeline_stage_id' => 'st-5d-used'], '7');
        $check('MySQL: view_only cannot convert', false);
    } catch (ActionNotAllowedException $e) {
        $check('MySQL: view_only cannot convert', true);
    }
    $check('MySQL: refused view_only conversion changed nothing', (int) $pdo->query("SELECT COUNT(*) FROM wp_vendre_deals WHERE lead_id = " . $pdo->quote((string) $viewLead->id))->fetchColumn() === 0);
} catch (Throwable $e) {
    echo 'batch 5d smoke error: ' . $e->getMessage() . PHP_EOL;
    $check('batch 5d MySQL smoke', false);
}

// Batch 5e: duplicate merge on $wpdb (one transaction, FOR UPDATE, workspace from the caller).
try {
    $db->execute("INSERT INTO workspaces (id, name, slug, code, is_active) VALUES ('ws-5e1', 'Batch 5e One', 'batch-5e-one', 'E1', 1), ('ws-5e2', 'Batch 5e Two', 'batch-5e-two', 'E2', 1)");
    $db->execute("INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES ('m-5e1', 'ws-5e1', '7', 'owner'), ('m-5e2', 'ws-5e2', '7', 'owner')");
    $db->execute("INSERT INTO pipeline_stages (id, workspace_id, name, slug, sort_order) VALUES ('st-5e', 'ws-5e1', 'Stage', 'stage-5e', 1)");
    $db->execute("INSERT INTO contacts (id, workspace_id, first_name, last_name, email, created_by) VALUES ('ct-5e-keep', 'ws-5e1', 'Ann', 'Lee', 'ann@example.test', '7'), ('ct-5e-drop', 'ws-5e1', 'Ann', 'Lee', NULL, '7'), ('ct-5e-foreign', 'ws-5e2', 'Ann', 'Lee', NULL, '7')");
    $db->execute("UPDATE contacts SET phone = '+20 100' WHERE id = 'ct-5e-drop'");
    $db->execute("INSERT INTO leads (id, workspace_id, name, contact_id) VALUES ('ld-5e', 'ws-5e1', 'Merge lead', 'ct-5e-drop'), ('ld-5e-f', 'ws-5e2', 'Foreign lead', 'ct-5e-foreign')");
    $db->execute("INSERT INTO deals (id, workspace_id, pipeline_stage_id, contact_id, name) VALUES ('dl-5e', 'ws-5e1', 'st-5e', 'ct-5e-drop', 'Merge deal')");
    $db->execute("INSERT INTO activities (id, workspace_id, activity_type, related_type, related_id, date_time) VALUES ('ac-5e', 'ws-5e1', 'call', 'contact', 'ct-5e-drop', '2026-11-02 10:00:00')");
    $db->execute("INSERT INTO notes (id, workspace_id, related_type, related_id, content) VALUES ('nt-5e', 'ws-5e1', 'contact', 'ct-5e-drop', 'Note')");
    $detection = new \Vendre\Crm\Application\Services\DuplicateDetectionService(new OrganizationRepository($db), new \Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository($db), new \Vendre\Crm\Infrastructure\Persistence\Repositories\DuplicateMatchRepository($db));
    $mergeSvc = new \Vendre\Crm\Application\Services\DuplicateMergeService($db, new AuditLogRepository($db), $detection);
    $failingAudit = new class ($db) extends AuditLogRepository {
        public function log(string $workspaceId, string $userId, string $action, string $entityType, string $entityId, ?array $oldValues, ?array $newValues, ?string $ipAddress): void
        {
            throw new RuntimeException('injected');
        }
    };
    $failingMerge = new \Vendre\Crm\Application\Services\DuplicateMergeService($db, $failingAudit, $detection);
    $cell = static fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();
    $pairs = $mergeSvc->candidates('ws-5e1', 'contact', '7');
    $check('MySQL merge: candidates stay in the workspace', $pairs !== [] && !in_array('ct-5e-foreign', array_merge(array_column($pairs, 'a_id'), array_column($pairs, 'b_id')), true));

    try {
        $failingMerge->merge('ws-5e1', 'contact', 'ct-5e-keep', 'ct-5e-drop', '7');
        $check('MySQL merge: injected failure surfaces', false);
    } catch (RuntimeException $e) {
        $check('MySQL merge: injected failure surfaces', $e->getMessage() === 'injected');
    }
    $check('MySQL merge rollback: merged contact still there', $cell("SELECT COUNT(*) FROM wp_vendre_contacts WHERE id = 'ct-5e-drop'") === '1');
    $check('MySQL merge rollback: lead, deal, activity, note not moved', $cell("SELECT contact_id FROM wp_vendre_leads WHERE id = 'ld-5e'") === 'ct-5e-drop' && $cell("SELECT contact_id FROM wp_vendre_deals WHERE id = 'dl-5e'") === 'ct-5e-drop' && $cell("SELECT related_id FROM wp_vendre_activities WHERE id = 'ac-5e'") === 'ct-5e-drop' && $cell("SELECT related_id FROM wp_vendre_notes WHERE id = 'nt-5e'") === 'ct-5e-drop');
    $check('MySQL merge rollback: survivor not filled', $cell("SELECT COALESCE(phone, '') FROM wp_vendre_contacts WHERE id = 'ct-5e-keep'") === '');

    $foreignRefused = 0;
    foreach ([['ct-5e-keep', 'ct-5e-foreign'], ['ct-5e-foreign', 'ct-5e-keep']] as [$s, $m]) {
        try {
            $mergeSvc->merge('ws-5e1', 'contact', $s, $m, '7');
        } catch (\Vendre\Crm\Application\Services\DuplicateMergeException $e) {
            $foreignRefused += $e->reason === \Vendre\Crm\Application\Services\DuplicateMergeException::NOT_FOUND ? 1 : 0;
        }
    }
    $check('MySQL merge: cross-workspace ids are not found', $foreignRefused === 2);
    $check('MySQL merge: foreign contact and its lead untouched', $cell("SELECT COUNT(*) FROM wp_vendre_contacts WHERE id = 'ct-5e-foreign'") === '1' && $cell("SELECT contact_id FROM wp_vendre_leads WHERE id = 'ld-5e-f'") === 'ct-5e-foreign');

    $db->execute("UPDATE workspace_members SET role = 'view_only' WHERE id = 'm-5e1'");
    try {
        $mergeSvc->merge('ws-5e1', 'contact', 'ct-5e-keep', 'ct-5e-drop', '7');
        $check('MySQL merge: view_only refused', false);
    } catch (ActionNotAllowedException $e) {
        $check('MySQL merge: view_only refused', $cell("SELECT COUNT(*) FROM wp_vendre_contacts WHERE id = 'ct-5e-drop'") === '1');
    }
    $db->execute("UPDATE workspace_members SET role = 'manager' WHERE id = 'm-5e1'");
    try {
        $mergeSvc->merge('ws-5e1', 'contact', 'ct-5e-keep', 'ct-5e-drop', '7');
        $check('MySQL merge: manager refused', false);
    } catch (ActionNotAllowedException $e) {
        $check('MySQL merge: manager refused', true);
    }
    $db->execute("UPDATE workspace_members SET role = 'owner' WHERE id = 'm-5e1'");

    $merged = $mergeSvc->merge('ws-5e1', 'contact', 'ct-5e-keep', 'ct-5e-drop', '7');
    $check('MySQL merge: commits', $merged['survivor_id'] === 'ct-5e-keep' && $cell("SELECT COUNT(*) FROM wp_vendre_contacts WHERE id = 'ct-5e-drop'") === '0');
    $check('MySQL merge: related records moved to survivor', $cell("SELECT contact_id FROM wp_vendre_leads WHERE id = 'ld-5e'") === 'ct-5e-keep' && $cell("SELECT contact_id FROM wp_vendre_deals WHERE id = 'dl-5e'") === 'ct-5e-keep' && $cell("SELECT related_id FROM wp_vendre_activities WHERE id = 'ac-5e'") === 'ct-5e-keep' && $cell("SELECT related_id FROM wp_vendre_notes WHERE id = 'nt-5e'") === 'ct-5e-keep');
    $check('MySQL merge: empty survivor field filled, existing kept', $cell("SELECT phone FROM wp_vendre_contacts WHERE id = 'ct-5e-keep'") === '+20 100' && $cell("SELECT email FROM wp_vendre_contacts WHERE id = 'ct-5e-keep'") === 'ann@example.test');
    $check('MySQL merge: one audit entry', $cell("SELECT COUNT(*) FROM wp_vendre_audit_logs WHERE action = 'merge' AND entity_id = 'ct-5e-keep'") === '1');
    $repeatRefused = 0;
    foreach ([['ct-5e-keep', 'ct-5e-drop'], ['ct-5e-drop', 'ct-5e-keep']] as [$s, $m]) {
        try {
            $mergeSvc->merge('ws-5e1', 'contact', $s, $m, '7');
        } catch (\Vendre\Crm\Application\Services\DuplicateMergeException $e) {
            $repeatRefused++;
        }
    }
    $check('MySQL merge: repeated merge refused both ways', $repeatRefused === 2);
    $check('MySQL merge: repeat changed nothing', $cell("SELECT COUNT(*) FROM wp_vendre_contacts WHERE id = 'ct-5e-keep'") === '1' && $cell("SELECT COUNT(*) FROM wp_vendre_audit_logs WHERE action = 'merge'") === '1');
} catch (Throwable $e) {
    echo 'batch 5e smoke error: ' . $e->getMessage() . PHP_EOL;
    $check('batch 5e MySQL smoke', false);
}

// Batch 5f: global search on $wpdb (workspace from the caller, role checked in the service, read only).
try {
    $db->execute("INSERT INTO workspaces (id, name, slug, code, is_active) VALUES ('ws-5f1', 'Batch 5f One', 'batch-5f-one', 'G1', 1), ('ws-5f2', 'Batch 5f Two', 'batch-5f-two', 'G2', 1)");
    $db->execute("INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES ('m-5f1', 'ws-5f1', '7', 'owner'), ('m-5f2', 'ws-5f2', '7', 'owner')");
    $db->execute("INSERT INTO pipeline_stages (id, workspace_id, name, slug, sort_order) VALUES ('st-5f1', 'ws-5f1', 'Stage', 'stage-5f1', 1), ('st-5f2', 'ws-5f2', 'Stage', 'stage-5f2', 1)");
    foreach (['1', '2'] as $k) {
        $w = 'ws-5f' . $k;
        $db->execute("INSERT INTO organizations (id, workspace_id, name) VALUES ('org-5f" . $k . "', '" . $w . "', 'Quokka5f Foods')");
        $db->execute("INSERT INTO contacts (id, workspace_id, first_name, last_name, notes) VALUES ('ct-5f" . $k . "', '" . $w . "', 'Zed', 'Quokka5f', 'Gave 100% sure')");
        $db->execute("INSERT INTO leads (id, workspace_id, name) VALUES ('ld-5f" . $k . "', '" . $w . "', 'Quokka5f lead')");
        $db->execute("INSERT INTO deals (id, workspace_id, pipeline_stage_id, name) VALUES ('dl-5f" . $k . "', '" . $w . "', 'st-5f" . $k . "', 'Quokka5f deal')");
        $db->execute("INSERT INTO activities (id, workspace_id, activity_type, related_type, related_id, date_time, notes) VALUES ('ac-5f" . $k . "', '" . $w . "', 'call', 'contact', 'ct-5f" . $k . "', '2026-11-02 10:00:00', 'Quokka5f call')");
        $db->execute("INSERT INTO tasks (id, workspace_id, title, related_type, related_id) VALUES ('tk-5f" . $k . "', '" . $w . "', 'Call Quokka5f', 'contact', 'ct-5f" . $k . "')");
        $db->execute("INSERT INTO notes (id, workspace_id, related_type, related_id, content) VALUES ('nt-5f" . $k . "', '" . $w . "', 'contact', 'ct-5f" . $k . "', 'Quokka5f note')");
    }
    $db->execute("INSERT INTO notes (id, workspace_id, related_type, related_id, content) VALUES ('nt-5f2-secret', 'ws-5f2', 'contact', 'ct-5f2', 'Foreign5fSecret plan'), ('nt-5f1-cross', 'ws-5f1', 'contact', 'ct-5f2', 'Crossref5f note')");
    $db->execute("INSERT INTO contacts (id, workspace_id, first_name, last_name) VALUES ('ct-5f-ar', 'ws-5f1', 'أحمد', 'حسن')");
    for ($i = 1; $i <= 12; $i++) {
        $db->execute("INSERT INTO contacts (id, workspace_id, first_name, last_name) VALUES ('ct-5f-pg" . sprintf('%02d', $i) . "', 'ws-5f1', 'Pager5f', 'N" . $i . "')");
    }

    $f5 = new \Vendre\Crm\Application\Services\CrmSearchService($db);
    $c5 = static fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();
    $f5Ids = static function (array $r): array {
        $ids = [];
        foreach ($r['groups'] as $g) {
            foreach ($g['items'] as $item) {
                $ids[] = $item['id'];
            }
        }
        sort($ids);
        return $ids;
    };
    $f5Total = static function (array $r): int {
        $n = 0;
        foreach ($r['groups'] as $g) {
            $n += $g['total'];
        }
        return $n;
    };
    $f5Rows = static fn (): string => $c5("SELECT (SELECT COUNT(*) FROM wp_vendre_contacts) + (SELECT COUNT(*) FROM wp_vendre_leads) + (SELECT COUNT(*) FROM wp_vendre_organizations) + (SELECT COUNT(*) FROM wp_vendre_deals) + (SELECT COUNT(*) FROM wp_vendre_activities) + (SELECT COUNT(*) FROM wp_vendre_tasks) + (SELECT COUNT(*) FROM wp_vendre_notes) + (SELECT COUNT(*) FROM wp_vendre_audit_logs)");
    $rowsBefore = $f5Rows();

    $all = $f5->search('ws-5f1', '7', 'Quokka5f');
    $every = $all['status'] === 'ok' && array_keys($all['groups']) === \Vendre\Crm\Application\Services\CrmSearchService::TYPES;
    foreach ($all['groups'] as $g) {
        $every = $every && $g['total'] === 1;
    }
    $check('MySQL search: one hit in each of the seven entities', $every && $f5Ids($all) === ['ac-5f1', 'ct-5f1', 'dl-5f1', 'ld-5f1', 'nt-5f1', 'org-5f1', 'tk-5f1']);

    $foreign = $f5->search('ws-5f1', '7', 'Foreign5fSecret');
    $check('MySQL search: foreign workspace record is not found, count is 0', $f5Total($foreign) === 0 && $f5Ids($foreign) === []);
    $check('MySQL search: the owning workspace finds it', $f5Ids($f5->search('ws-5f2', '7', 'Foreign5fSecret')) === ['nt-5f2-secret']);
    $notes = $f5->search('ws-5f1', '7', 'Quokka5f', 'note');
    $cross = $f5->search('ws-5f1', '7', 'Crossref5f', 'note');
    $check('MySQL search: related label from the same workspace, none for a foreign record', $notes['groups']['note']['items'][0]['related_label'] === 'Zed Quokka5f' && $cross['groups']['note']['items'][0]['related_label'] === '');
    $check('MySQL search: multi-word term needs every word', $f5Total($f5->search('ws-5f1', '7', 'Zed Quokka5f', 'contact')) === 1 && $f5Total($f5->search('ws-5f1', '7', 'Zed Nothing5f', 'contact')) === 0);

    try {
        $f5->search('ws-5f1', '999999', 'Quokka5f');
        $check('MySQL search: non-member refused', false);
    } catch (CrossWorkspaceAccessException $e) {
        $check('MySQL search: non-member refused', true);
    }
    $db->execute("UPDATE workspace_members SET role = 'view_only' WHERE id = 'm-5f1'");
    $check('MySQL search: view_only may search', $f5Total($f5->search('ws-5f1', '7', 'Quokka5f')) === 7);
    $db->execute("UPDATE workspace_members SET role = 'owner' WHERE id = 'm-5f1'");
    $db->execute("UPDATE workspaces SET is_active = 0 WHERE id = 'ws-5f2'");
    try {
        $f5->search('ws-5f2', '7', 'Quokka5f');
        $check('MySQL search: inactive workspace refused', false);
    } catch (CrossWorkspaceAccessException $e) {
        $check('MySQL search: inactive workspace refused', true);
    }
    $db->execute("UPDATE workspaces SET is_active = 1 WHERE id = 'ws-5f2'");

    $wild = true;
    foreach (['%%', '__', '!!', 'z_d'] as $term) {
        $wild = $wild && $f5Total($f5->search('ws-5f1', '7', $term)) === 0;
    }
    $check('MySQL search: LIKE wildcards are literal text', $wild && $f5Total($f5->search('ws-5f1', '7', '0% sure', 'contact')) === 1);
    $inj = $f5->search('ws-5f1', '7', "x'; DROP TABLE wp_vendre_contacts; --");
    $check('MySQL search: quote and SQL text is inert', $inj['status'] === 'ok' && $f5Total($inj) === 0 && $c5("SELECT COUNT(*) FROM wp_vendre_contacts WHERE workspace_id = 'ws-5f1'") !== '0');
    $check('MySQL search: Arabic text (utf8mb4) is found', $f5Ids($f5->search('ws-5f1', '7', 'أحمد', 'contact')) === ['ct-5f-ar']);

    $sizes = [];
    $seen = [];
    $totalOk = true;
    foreach ([1, 2, 3, 4] as $p) {
        $r = $f5->search('ws-5f1', '7', 'Pager5f', 'contact', $p, 5);
        $sizes[] = count($r['groups']['contact']['items']);
        $totalOk = $totalOk && $r['groups']['contact']['total'] === 12;
        $seen = array_merge($seen, $f5Ids($r));
    }
    $check('MySQL search: pagination pages of 5, 5, 2, 0 with total 12', $sizes === [5, 5, 2, 0] && $totalOk && count(array_unique($seen)) === 12);
    $check('MySQL search: limits are clamped', $f5->search('ws-5f1', '7', 'Pager5f', 'contact', 0, 100000)['per_page'] === 50 && $f5->search('ws-5f1', '7', 'Quokka5f')['groups']['contact']['total'] === 1);

    $check('MySQL search: invalid input rejected without a query', $f5->search('ws-5f1', '7', '')['status'] === 'empty' && $f5->search('ws-5f1', '7', 'x')['status'] === 'too_short' && $f5->search('ws-5f1', '7', str_repeat('x', 101))['status'] === 'too_long' && $f5->search('ws-5f1', '7', "\xC3\x28 bad")['status'] === 'invalid' && $f5->search('ws-5f1', '7', 'Quokka5f', 'users')['status'] === 'invalid_type');
    $check('MySQL search: read only (no row added, changed or audited)', $f5Rows() === $rowsBefore);
} catch (Throwable $e) {
    echo 'batch 5f smoke error: ' . $e->getMessage() . PHP_EOL;
    $check('batch 5f MySQL smoke', false);
}

// Engine MigrationRunner (standalone PDO, unprefixed tables) in its own CI database.
try {
    $pdo->exec('CREATE DATABASE IF NOT EXISTS vendre_engine_ci');
    $engineDsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=vendre_engine_ci', (string) getenv('VENDRE_CI_DB_DSN'));
    $engineDb = new Database(['dsn' => $engineDsn, 'username' => (string) getenv('VENDRE_CI_DB_USER'), 'password' => (string) getenv('VENDRE_CI_DB_PASS')]);
    $engine = new MigrationRunner($engineDb, dirname(__DIR__, 2) . '/src/Infrastructure/Persistence/Migrations');
    $check('engine runner: 16 migrations applied', count($engine->run()) === 16);
    $check('engine runner: second run applies nothing', $engine->run() === []);
    $wsTable = $engineDb->getPdo()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workspaces'")->fetchColumn();
    $check('engine runner: workspaces table created (file starts with a comment)', (int) $wsTable === 1);
} catch (Throwable $e) {
    echo 'engine runner error: ' . $e->getMessage() . PHP_EOL;
    $check('engine runner on MySQL', false);
}

exit($failed === 0 ? 0 : 1);
