<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Domain\Entities\Contact;
use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

/**
 * Leads admin screen: list, search, create, delete.
 * Same pattern as ContactsPage: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 */
final class LeadsPage
{
    public const SLUG = 'vendre-crm-leads';
    public const POST_ACTION = 'vendre_lead';
    public const ACTION_CREATE = 'vendre_lead_create';
    public const ACTION_DELETE = 'vendre_lead_delete';
    public const PER_PAGE = 25;

    /** @var array<string, int> field => max length */
    public const FIELDS = [
        'name' => 255,
        'organization_id' => 64,
        'contact_id' => 64,
        'industry' => 150,
        'country' => 100,
        'website' => 255,
        'email' => 255,
        'phone' => 50,
        'lead_source' => 100,
        'qualification_status' => 20,
        'next_action' => 255,
        'research_notes' => 2000,
    ];

    /** Statuses a new lead may start in; "converted" is only set by converting to a deal. */
    public const CREATE_STATUSES = ['new', 'researching', 'contacted', 'qualified', 'unqualified'];

    private const NOTICE_TYPES = [
        'created' => 'success',
        'deleted' => 'success',
        'not_found' => 'warning',
        'invalid' => 'error',
        'invalid_org' => 'error',
        'invalid_contact' => 'error',
        'invalid_relation' => 'error',
        'blocked' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private LeadService $service,
        private OrganizationService $organizations,
        private ContactService $contacts,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'created' => I18n::t('Lead created.'),
            'deleted' => I18n::t('Lead deleted.'),
            'not_found' => I18n::t('Lead not found in this workspace.'),
            'invalid' => I18n::t('Please check the name, status, email and website (http or https only).'),
            'invalid_org' => I18n::t('The selected organization does not belong to this workspace.'),
            'invalid_contact' => I18n::t('The selected contact does not belong to this workspace.'),
            'invalid_relation' => I18n::t('The selected contact does not belong to the selected organization.'),
            'blocked' => I18n::t('A converted lead cannot be deleted.'),
            default => '',
        };
    }

    private static function label(string $field): string
    {
        return match ($field) {
            'name' => I18n::t('Name'),
            'organization_id' => I18n::t('Organization'),
            'contact_id' => I18n::t('Contact'),
            'industry' => I18n::t('Industry'),
            'country' => I18n::t('Country'),
            'website' => I18n::t('Website'),
            'email' => I18n::t('Email'),
            'phone' => I18n::t('Phone'),
            'lead_source' => I18n::t('Lead source'),
            'qualification_status' => I18n::t('Status'),
            'next_action' => I18n::t('Next action'),
            'research_notes' => I18n::t('Research notes'),
            default => $field,
        };
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'new' => I18n::t('New'),
            'researching' => I18n::t('Researching'),
            'contacted' => I18n::t('Contacted'),
            'qualified' => I18n::t('Qualified'),
            'unqualified' => I18n::t('Unqualified'),
            'converted' => I18n::t('Converted'),
            default => $status,
        };
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'lead');
        $page = max(1, min(10000, (int) (is_scalar($query['paged'] ?? null) ? $query['paged'] : 1)));
        $term = is_string($query['s'] ?? null) ? mb_substr(trim($query['s']), 0, 100) : '';
        $leads = $term === ''
            ? $this->service->listLeads($ws->id, [], $page, self::PER_PAGE)
            : $this->service->searchLeads($ws->id, $term, $page, self::PER_PAGE);
        $canCreate = $this->guard->allows($user, $ws, 'create', 'lead');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'lead');

        // Organization and contact names for this workspace only.
        $orgNames = [];
        foreach ($this->organizations->listOrganizations($ws->id, [], 1, 500) as $org) {
            if ($org instanceof Organization && $org->workspaceId === $ws->id && $org->id !== null) {
                $orgNames[$org->id] = $org->name;
            }
        }
        $contactNames = [];
        foreach ($this->contacts->listContacts($ws->id, [], 1, 500) as $contact) {
            if ($contact instanceof Contact && $contact->workspaceId === $ws->id && $contact->id !== null) {
                $contactNames[$contact->id] = $contact->fullName();
            }
        }

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Leads')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        $out .= '<form method="get"><input type="hidden" name="page" value="' . self::SLUG . '">'
            . '<input type="search" name="s" maxlength="100" value="' . Html::e($term) . '"> '
            . '<button type="submit" class="button">' . Html::e(I18n::t('Search')) . '</button></form>';

        if ($canCreate) {
            $out .= '<h2>' . Html::e(I18n::t('Add lead')) . '</h2>' . $this->formStart('create', self::ACTION_CREATE) . '<table class="form-table">';
            foreach (self::FIELDS as $field => $max) {
                $id = 'vendre-lead-' . $field;
                $out .= '<tr><th><label for="' . $id . '">' . Html::e(self::label($field)) . '</label></th><td>';
                if ($field === 'organization_id' || $field === 'contact_id') {
                    $options = $field === 'organization_id' ? $orgNames : $contactNames;
                    $out .= '<select id="' . $id . '" name="' . $field . '"><option value="">' . Html::e(I18n::t('None')) . '</option>';
                    foreach ($options as $optionId => $name) {
                        $out .= '<option value="' . Html::e((string) $optionId) . '">' . Html::e($name) . '</option>';
                    }
                    $out .= '</select>';
                } elseif ($field === 'qualification_status') {
                    $out .= '<select id="' . $id . '" name="qualification_status">';
                    foreach (self::CREATE_STATUSES as $status) {
                        $out .= '<option value="' . $status . '">' . Html::e(self::statusLabel($status)) . '</option>';
                    }
                    $out .= '</select>';
                } elseif ($field === 'research_notes') {
                    $out .= '<textarea id="' . $id . '" name="research_notes" maxlength="' . $max . '" rows="3" class="large-text"></textarea>';
                } else {
                    $type = match ($field) { 'website' => 'url', 'email' => 'email', default => 'text' };
                    $required = $field === 'name' ? ' required' : '';
                    $out .= '<input id="' . $id . '" type="' . $type . '" name="' . $field . '" maxlength="' . $max . '"' . $required . ' class="regular-text">';
                }
                $out .= '</td></tr>';
            }
            $out .= '</table><p><button type="submit" class="button button-primary">' . Html::e(I18n::t('Add lead')) . '</button></p></form>';
        }

        $out .= '<table class="widefat striped"><thead><tr><th>' . Html::e(I18n::t('Name')) . '</th><th>' . Html::e(I18n::t('Organization'))
            . '</th><th>' . Html::e(I18n::t('Contact')) . '</th><th>' . Html::e(I18n::t('Status')) . '</th><th>' . Html::e(I18n::t('Next action')) . '</th>'
            . ($canDelete ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '') . '</tr></thead><tbody>';
        $shown = 0;
        foreach ($leads as $lead) {
            if (!$lead instanceof Lead || $lead->workspaceId !== $ws->id) {
                continue;
            }
            $shown++;
            $orgName = $lead->organizationId !== null ? ($orgNames[$lead->organizationId] ?? '') : '';
            $contactName = $lead->contactId !== null ? ($contactNames[$lead->contactId] ?? '') : '';
            $out .= '<tr><td>' . Html::e($lead->name) . '</td><td>' . Html::e($orgName) . '</td><td>' . Html::e($contactName)
                . '</td><td>' . Html::e(self::statusLabel($lead->qualificationStatus)) . '</td><td>' . Html::e($lead->nextAction) . '</td>';
            if ($canDelete) {
                $confirm = Html::e(json_encode(I18n::t('Delete this lead?'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '""');
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE, ' onsubmit="return confirm(' . $confirm . ');"')
                    . '<input type="hidden" name="id" value="' . Html::e((string) $lead->id) . '">'
                    . '<button type="submit" class="button button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td>';
            }
            $out .= '</tr>';
        }
        if ($shown === 0) {
            $out .= '<tr><td colspan="' . ($canDelete ? 6 : 5) . '">' . Html::e(I18n::t('No leads found.')) . '</td></tr>';
        }
        $out .= '</tbody></table>';

        $base = '?page=' . self::SLUG . ($term !== '' ? '&s=' . rawurlencode($term) : '');
        $out .= '<p class="tablenav">';
        if ($page > 1) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page - 1)) . '">' . Html::e(I18n::t('Previous')) . '</a> ';
        }
        if (count($leads) === self::PER_PAGE) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page + 1)) . '">' . Html::e(I18n::t('Next')) . '</a>';
        }
        return $out . '</p></div>';
    }

    /**
     * Handles the create/delete forms. Returns a notice code for the redirect.
     *
     * @param array<string, mixed> $post already unslashed
     */
    public function handle(User $user, ?string $workspaceId, array $post, ?string $ip = null): string
    {
        $op = is_string($post['op'] ?? null) ? $post['op'] : '';
        $nonceAction = match ($op) {
            'create' => self::ACTION_CREATE,
            'delete' => self::ACTION_DELETE,
            default => throw new AccessDeniedException('Unknown operation.'),
        };
        $this->guard->verifyNonce($post, $nonceAction);
        $ws = $this->guard->workspace($user, $workspaceId, $op, 'lead');

        if ($op === 'create') {
            $raw = [];
            foreach (self::FIELDS as $field => $max) {
                $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
                if (mb_strlen($value) > $max) {
                    return 'invalid';
                }
                $raw[$field] = $value === '' ? null : $value;
            }
            $raw['qualification_status'] ??= 'new';
            if ($raw['name'] === null || !in_array($raw['qualification_status'], self::CREATE_STATUSES, true)) {
                return 'invalid';
            }
            if ($raw['website'] !== null && !Html::isWebUrl($raw['website'])) {
                return 'invalid';
            }
            if ($raw['email'] !== null && filter_var($raw['email'], FILTER_VALIDATE_EMAIL) === false) {
                return 'invalid';
            }
            // References must exist in the session workspace; another workspace's id is rejected.
            if ($raw['organization_id'] !== null && $this->organizations->getOrganization($ws->id, $raw['organization_id']) === null) {
                return 'invalid_org';
            }
            $contact = null;
            if ($raw['contact_id'] !== null) {
                $contact = $this->contacts->getContact($ws->id, $raw['contact_id']);
                if ($contact === null) {
                    return 'invalid_contact';
                }
            }
            // Both set: the contact must belong to that organization (or to none).
            if ($contact instanceof Contact && $raw['organization_id'] !== null
                && $contact->organizationId !== null && $contact->organizationId !== $raw['organization_id']) {
                return 'invalid_relation';
            }
            // Only FIELDS are read, so a posted owner_id, created_by or workspace_id never reaches
            // the service; the service makes the authenticated user the owner.
            try {
                $this->service->createLead($ws->id, $raw, $user->id, $ip);
            } catch (CrossWorkspaceAccessException) {
                return 'invalid';
            } catch (InvalidRelationshipException) {
                return 'invalid_relation';
            } catch (\InvalidArgumentException) {
                return 'invalid';
            }
            return 'created';
        }

        $id = is_string($post['id'] ?? null) ? trim($post['id']) : '';
        if ($id === '' || strlen($id) > 64) {
            return 'not_found';
        }
        try {
            return $this->service->deleteLead($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
        } catch (\DomainException) {
            // A converted lead keeps its deal link; it is not deleted.
            return 'blocked';
        }
    }

    private function formStart(string $op, string $nonceAction, string $extra = ''): string
    {
        return '<form method="post" action="' . Html::e($this->postUrl) . '"' . $extra . '>'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="' . $op . '">'
            . ($this->nonceField)($nonceAction);
    }
}
