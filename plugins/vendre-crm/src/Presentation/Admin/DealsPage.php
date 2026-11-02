<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Domain\Entities\Contact;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;

/**
 * Deals admin screen: list, create, delete.
 * Same pattern as LeadsPage: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 * Stage, organization, contact and lead must all belong to the session workspace.
 */
final class DealsPage
{
    public const SLUG = 'vendre-crm-deals';
    public const POST_ACTION = 'vendre_deal';
    public const ACTION_CREATE = 'vendre_deal_create';
    public const ACTION_DELETE = 'vendre_deal_delete';
    public const PER_PAGE = 25;

    /** @var array<string, int> field => max length */
    public const FIELDS = [
        'name' => 255,
        'pipeline_stage_id' => 64,
        'value' => 16,
        'currency' => 3,
        'probability' => 3,
        'expected_close_date' => 10,
        'organization_id' => 64,
        'contact_id' => 64,
        'lead_id' => 64,
        'notes' => 2000,
    ];

    private const NOTICE_TYPES = [
        'created' => 'success',
        'deleted' => 'success',
        'not_found' => 'warning',
        'invalid' => 'error',
        'invalid_stage' => 'error',
        'invalid_org' => 'error',
        'invalid_contact' => 'error',
        'invalid_lead' => 'error',
        'blocked' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private DealService $service,
        private PipelineStageRepository $stages,
        private OrganizationService $organizations,
        private ContactService $contacts,
        private LeadService $leads,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'created' => I18n::t('Deal created.'),
            'deleted' => I18n::t('Deal deleted.'),
            'not_found' => I18n::t('Deal not found in this workspace.'),
            'invalid' => I18n::t('Please check the name, value, currency, probability (0-100) and date (YYYY-MM-DD).'),
            'invalid_stage' => I18n::t('The selected pipeline stage does not belong to this workspace.'),
            'invalid_org' => I18n::t('The selected organization does not belong to this workspace.'),
            'invalid_contact' => I18n::t('The selected contact does not belong to this workspace.'),
            'invalid_lead' => I18n::t('The selected lead does not belong to this workspace.'),
            'blocked' => I18n::t('This deal cannot be deleted.'),
            default => '',
        };
    }

    private static function label(string $field): string
    {
        return match ($field) {
            'name' => I18n::t('Name'),
            'pipeline_stage_id' => I18n::t('Stage'),
            'value' => I18n::t('Value'),
            'currency' => I18n::t('Currency'),
            'probability' => I18n::t('Probability (%)'),
            'expected_close_date' => I18n::t('Expected close date'),
            'organization_id' => I18n::t('Organization'),
            'contact_id' => I18n::t('Contact'),
            'lead_id' => I18n::t('Lead'),
            'notes' => I18n::t('Notes'),
            default => $field,
        };
    }

    /** @return array<string, string> id => name, this workspace only */
    private function stageNames(string $workspaceId): array
    {
        $names = [];
        foreach ($this->stages->findByWorkspace($workspaceId, [], 1, 200) as $stage) {
            if ($stage instanceof PipelineStage && $stage->workspaceId === $workspaceId && $stage->id !== null) {
                $names[$stage->id] = $stage->name;
            }
        }
        return $names;
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'deal');
        $page = max(1, min(10000, (int) (is_scalar($query['paged'] ?? null) ? $query['paged'] : 1)));
        $deals = $this->service->listDeals($ws->id, [], $page, self::PER_PAGE);
        $canCreate = $this->guard->allows($user, $ws, 'create', 'deal');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'deal');

        $stageNames = $this->stageNames($ws->id);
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
        $leadNames = [];
        foreach ($this->leads->listLeads($ws->id, [], 1, 500) as $lead) {
            if ($lead instanceof Lead && $lead->workspaceId === $ws->id && $lead->id !== null) {
                $leadNames[$lead->id] = $lead->name;
            }
        }

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Deals')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        if ($canCreate && $stageNames === []) {
            $out .= '<p>' . Html::e(I18n::t('This workspace has no pipeline stages yet, so deals cannot be added.')) . '</p>';
        } elseif ($canCreate) {
            $selects = ['pipeline_stage_id' => $stageNames, 'organization_id' => $orgNames, 'contact_id' => $contactNames, 'lead_id' => $leadNames];
            $out .= '<h2>' . Html::e(I18n::t('Add deal')) . '</h2>' . $this->formStart('create', self::ACTION_CREATE) . '<table class="form-table">';
            foreach (self::FIELDS as $field => $max) {
                $id = 'vendre-deal-' . $field;
                $out .= '<tr><th><label for="' . $id . '">' . Html::e(self::label($field)) . '</label></th><td>';
                if (isset($selects[$field])) {
                    $out .= '<select id="' . $id . '" name="' . $field . '"' . ($field === 'pipeline_stage_id' ? ' required' : '') . '>';
                    if ($field !== 'pipeline_stage_id') {
                        $out .= '<option value="">' . Html::e(I18n::t('None')) . '</option>';
                    }
                    foreach ($selects[$field] as $optionId => $name) {
                        $out .= '<option value="' . Html::e((string) $optionId) . '">' . Html::e($name) . '</option>';
                    }
                    $out .= '</select>';
                } elseif ($field === 'notes') {
                    $out .= '<textarea id="' . $id . '" name="notes" maxlength="' . $max . '" rows="3" class="large-text"></textarea>';
                } else {
                    $type = match ($field) { 'expected_close_date' => 'date', 'value', 'probability' => 'number', default => 'text' };
                    $required = $field === 'name' ? ' required' : '';
                    $out .= '<input id="' . $id . '" type="' . $type . '" name="' . $field . '" maxlength="' . $max . '"' . $required . ' class="regular-text">';
                }
                $out .= '</td></tr>';
            }
            $out .= '</table><p><button type="submit" class="button button-primary">' . Html::e(I18n::t('Add deal')) . '</button></p></form>';
        }

        $out .= '<table class="widefat striped"><thead><tr><th>' . Html::e(I18n::t('Name')) . '</th><th>' . Html::e(I18n::t('Stage'))
            . '</th><th>' . Html::e(I18n::t('Value')) . '</th><th>' . Html::e(I18n::t('Organization')) . '</th><th>' . Html::e(I18n::t('Expected close date')) . '</th>'
            . ($canDelete ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '') . '</tr></thead><tbody>';
        $shown = 0;
        foreach ($deals as $deal) {
            if (!$deal instanceof Deal || $deal->workspaceId !== $ws->id) {
                continue;
            }
            $shown++;
            $orgName = $deal->organizationId !== null ? ($orgNames[$deal->organizationId] ?? '') : '';
            $out .= '<tr><td>' . Html::e($deal->name) . '</td><td>' . Html::e($stageNames[$deal->pipelineStageId] ?? '')
                . '</td><td>' . Html::e(number_format($deal->value, 2) . ' ' . $deal->currency) . '</td><td>' . Html::e($orgName)
                . '</td><td>' . Html::e($deal->expectedCloseDate?->format('Y-m-d')) . '</td>';
            if ($canDelete) {
                $confirm = Html::e(json_encode(I18n::t('Delete this deal?'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '""');
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE, ' onsubmit="return confirm(' . $confirm . ');"')
                    . '<input type="hidden" name="id" value="' . Html::e((string) $deal->id) . '">'
                    . '<button type="submit" class="button button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td>';
            }
            $out .= '</tr>';
        }
        if ($shown === 0) {
            $out .= '<tr><td colspan="' . ($canDelete ? 6 : 5) . '">' . Html::e(I18n::t('No deals found.')) . '</td></tr>';
        }
        $out .= '</tbody></table>';

        $base = '?page=' . self::SLUG;
        $out .= '<p class="tablenav">';
        if ($page > 1) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page - 1)) . '">' . Html::e(I18n::t('Previous')) . '</a> ';
        }
        if (count($deals) === self::PER_PAGE) {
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
        $ws = $this->guard->workspace($user, $workspaceId, $op, 'deal');

        if ($op === 'create') {
            $raw = [];
            foreach (self::FIELDS as $field => $max) {
                $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
                if (mb_strlen($value) > $max) {
                    return 'invalid';
                }
                $raw[$field] = $value === '' ? null : $value;
            }
            $raw['value'] ??= '0';
            $raw['currency'] = strtoupper($raw['currency'] ?? 'USD');
            $raw['probability'] ??= '0';
            if ($raw['name'] === null
                || preg_match('/^\d{1,13}(\.\d{1,2})?$/', $raw['value']) !== 1
                || preg_match('/^[A-Z]{3}$/', $raw['currency']) !== 1
                || preg_match('/^\d{1,3}$/', $raw['probability']) !== 1
                || (int) $raw['probability'] > 100) {
                return 'invalid';
            }
            if ($raw['expected_close_date'] !== null) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw['expected_close_date']);
                if ($date === false || $date->format('Y-m-d') !== $raw['expected_close_date']) {
                    return 'invalid';
                }
            }
            // Every reference must exist in the session workspace; another workspace's id is rejected.
            if ($raw['pipeline_stage_id'] === null || !isset($this->stageNames($ws->id)[$raw['pipeline_stage_id']])) {
                return 'invalid_stage';
            }
            if ($raw['organization_id'] !== null && $this->organizations->getOrganization($ws->id, $raw['organization_id']) === null) {
                return 'invalid_org';
            }
            if ($raw['contact_id'] !== null && $this->contacts->getContact($ws->id, $raw['contact_id']) === null) {
                return 'invalid_contact';
            }
            if ($raw['lead_id'] !== null && $this->leads->getLead($ws->id, $raw['lead_id']) === null) {
                return 'invalid_lead';
            }
            $raw['value'] = (float) $raw['value'];
            $raw['probability'] = (int) $raw['probability'];
            try {
                $this->service->createDeal($ws->id, $raw, $user->id, $ip);
            } catch (CrossWorkspaceAccessException) {
                return 'invalid';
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
            return $this->service->deleteDeal($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
        } catch (\DomainException) {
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
