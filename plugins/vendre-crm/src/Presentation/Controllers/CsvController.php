<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\CsvService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class CsvController extends Controller
{
    public function __construct(
        private CsvService $csvService,
        private \Vendre\Crm\Application\Services\OrganizationService $orgService,
        private \Vendre\Crm\Application\Services\ContactService $contactService,
        private \Vendre\Crm\Application\Services\LeadService $leadService,
        private \Vendre\Crm\Application\Services\DealService $dealService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function importForm(Request $request): Response
    {
        $this->requireWorkspace();
        return $this->view('csv/import.php', ['page_title' => 'CSV Import']);
    }

    public function import(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();

        $file = $request->file('csv_file');
        if ($file === null || !isset($file['tmp_name'])) {
            return $this->redirect('/csv/import', 'No file uploaded.');
        }

        $entityType = $this->input($request, 'entity_type', 'organization');
        try {
            $parsed = $this->csvService->parse($file['tmp_name']);
        } catch (\Throwable $e) {
            return $this->redirect('/csv/import', $e->getMessage());
        }

        // Build column map: target -> source (same name by default)
        $columnMap = [];
        foreach ($parsed['headers'] as $header) {
            $columnMap[$header] = $header;
        }

        $validation = $this->csvService->validateImport($entityType, $parsed['rows'], $columnMap, $ws);

        // If confirmed import
        if ($this->input($request, 'confirm', '') === '1') {
            $creator = function (array $row, string $userId) use ($ws, $entityType) {
                switch ($entityType) {
                    case 'organization':
                        $this->orgService->createOrganization($ws, $row, $userId);
                        break;
                    case 'contact':
                        $this->contactService->createContact($ws, $row, $userId);
                        break;
                    case 'lead':
                        $this->leadService->createLead($ws, $row, $userId);
                        break;
                    case 'deal':
                        $this->dealService->createDeal($ws, $row, $userId);
                        break;
                }
            };
            $result = $this->csvService->importRows($validation['rows'], $creator, $this->user()->id);
            return $this->view('csv/import_result.php', [
                'page_title' => 'Import Result', 'result' => $result,
            ]);
        }

        return $this->view('csv/preview.php', [
            'page_title' => 'CSV Import Preview',
            'headers' => $parsed['headers'],
            'rows' => $parsed['rows'],
            'entity_type' => $entityType,
            'column_map' => $columnMap,
            'validation' => $validation,
        ]);
    }

    public function export(Request $request, array $params): Response
    {
        $this->requireWorkspace();
        $ws = $this->workspaceId();
        $entity = $params['entity'] ?? 'organization';

        $columns = [];
        $rows = [];

        switch ($entity) {
            case 'organization':
                $columns = ['id', 'name', 'website', 'industry', 'country', 'city', 'address', 'business_email', 'phone', 'company_size', 'lead_source', 'notes', 'tags'];
                $data = $this->orgService->listOrganizations($ws, [], 1, 1000);
                foreach ($data as $o) {
                    $rows[] = [
                        'id' => $o->id, 'name' => $o->name, 'website' => $o->website,
                        'industry' => $o->industry, 'country' => $o->country, 'city' => $o->city,
                        'address' => $o->address, 'business_email' => $o->businessEmail,
                        'phone' => $o->phone, 'company_size' => $o->companySize,
                        'lead_source' => $o->leadSource, 'notes' => $o->notes,
                        'tags' => implode('|', $o->tags),
                    ];
                }
                break;
            case 'contact':
                $columns = ['id', 'first_name', 'last_name', 'job_title', 'email', 'phone', 'whatsapp', 'country', 'linkedin_url', 'notes', 'tags', 'owner_id'];
                $data = $this->contactService->listContacts($ws, [], 1, 1000);
                foreach ($data as $c) {
                    $rows[] = [
                        'id' => $c->id, 'first_name' => $c->firstName, 'last_name' => $c->lastName,
                        'job_title' => $c->jobTitle, 'email' => $c->email, 'phone' => $c->phone,
                        'whatsapp' => $c->whatsapp, 'country' => $c->country, 'linkedin_url' => $c->linkedinUrl,
                        'notes' => $c->notes, 'tags' => implode('|', $c->tags), 'owner_id' => $c->ownerId,
                    ];
                }
                break;
            case 'lead':
                $columns = ['id', 'name', 'organization_id', 'contact_id', 'industry', 'country', 'website', 'email', 'phone', 'lead_source', 'qualification_status', 'lead_priority', 'lead_score', 'research_notes', 'verification_status', 'next_action', 'owner_id'];
                $data = $this->leadService->listLeads($ws, [], 1, 1000);
                foreach ($data as $l) {
                    $rows[] = [
                        'id' => $l->id, 'name' => $l->name, 'organization_id' => $l->organizationId,
                        'contact_id' => $l->contactId, 'industry' => $l->industry, 'country' => $l->country,
                        'website' => $l->website, 'email' => $l->email, 'phone' => $l->phone,
                        'lead_source' => $l->leadSource, 'qualification_status' => $l->qualificationStatus,
                        'lead_priority' => $l->leadPriority, 'lead_score' => $l->leadScore,
                        'research_notes' => $l->researchNotes, 'verification_status' => $l->verificationStatus,
                        'next_action' => $l->nextAction, 'owner_id' => $l->ownerId,
                    ];
                }
                break;
            case 'deal':
                $columns = ['id', 'name', 'value', 'currency', 'pipeline_stage_id', 'organization_id', 'contact_id', 'lead_id', 'expected_close_date', 'probability', 'lost_reason', 'next_follow_up', 'notes', 'owner_id'];
                $data = $this->dealService->listDeals($ws, [], 1, 1000);
                foreach ($data as $d) {
                    $rows[] = [
                        'id' => $d->id, 'name' => $d->name, 'value' => $d->value, 'currency' => $d->currency,
                        'pipeline_stage_id' => $d->pipelineStageId, 'organization_id' => $d->organizationId,
                        'contact_id' => $d->contactId, 'lead_id' => $d->leadId,
                        'expected_close_date' => $d->expectedCloseDate?->format('Y-m-d'),
                        'probability' => $d->probability, 'lost_reason' => $d->lostReason,
                        'next_follow_up' => $d->nextFollowUp?->format('Y-m-d H:i:s'),
                        'notes' => $d->notes, 'owner_id' => $d->ownerId,
                    ];
                }
                break;
            default:
                return $this->redirect('/csv/import', 'Invalid export entity.');
        }

        $csv = $this->csvService->export($columns, $rows);
        $response = new Response($csv, 200, 'text/csv; charset=utf-8');
        $response->header('Content-Disposition', 'attachment; filename="' . $entity . '_export.csv"');
        return $response;
    }
}
