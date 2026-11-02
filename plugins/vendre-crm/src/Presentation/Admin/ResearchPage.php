<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Application\Services\ResearchService;
use Vendre\Crm\Domain\Entities\ResearchRecord;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

/**
 * Research admin screen: list, add and delete research records of the session workspace.
 * Same pattern as the other screens: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 * The linked record is checked here for a clear notice and again by ResearchRecordRepository.
 * The screen sets no reviewer; a reviewer given through the service must be a workspace member.
 */
final class ResearchPage
{
    public const SLUG = 'vendre-crm-research';
    public const POST_ACTION = 'vendre_research';
    public const ACTION_CREATE = 'vendre_research_create';
    public const ACTION_DELETE = 'vendre_research_delete';
    public const PER_PAGE = 25;

    /** Posted field => max length. "related" is "type:id". */
    public const FIELDS = [
        'related' => 80,
        'source' => 255,
        'reference_url' => 2048,
        'date_researched' => 10,
        'evidence' => 2000,
        'verification_status' => 20,
        'confidence_level' => 3,
        'next_verification_date' => 10,
    ];

    public const STATUSES = ['researched', 'partially_verified', 'verified'];
    public const RELATED_TYPES = ['organization', 'contact', 'lead', 'deal'];

    private const NOTICE_TYPES = [
        'created' => 'success',
        'deleted' => 'success',
        'not_found' => 'warning',
        'invalid' => 'error',
        'invalid_related' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private ResearchService $service,
        private OrganizationService $organizations,
        private ContactService $contacts,
        private LeadService $leads,
        private DealService $deals,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'created' => I18n::t('Research record added.'),
            'deleted' => I18n::t('Research record deleted.'),
            'not_found' => I18n::t('Research record not found in this workspace.'),
            'invalid' => I18n::t('Please check the source, link, dates, status and confidence.'),
            'invalid_related' => I18n::t('The linked record does not belong to this workspace.'),
            default => '',
        };
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'researched' => I18n::t('Researched'),
            'partially_verified' => I18n::t('Partially verified'),
            'verified' => I18n::t('Verified'),
            default => $status,
        };
    }

    private static function relatedLabel(string $type): string
    {
        return match ($type) {
            'organization' => I18n::t('Organization'),
            'contact' => I18n::t('Contact'),
            'lead' => I18n::t('Lead'),
            'deal' => I18n::t('Deal'),
            default => $type,
        };
    }

    /** @return array<string, array<string, string>> related type => [id => name] */
    private function relatedOptions(string $workspaceId): array
    {
        $out = array_fill_keys(self::RELATED_TYPES, []);
        foreach ($this->organizations->listOrganizations($workspaceId, [], 1, 500) as $o) {
            if ($o->workspaceId === $workspaceId && $o->id !== null) {
                $out['organization'][$o->id] = $o->name;
            }
        }
        foreach ($this->contacts->listContacts($workspaceId, [], 1, 500) as $c) {
            if ($c->workspaceId === $workspaceId && $c->id !== null) {
                $out['contact'][$c->id] = trim($c->firstName . ' ' . $c->lastName);
            }
        }
        foreach ($this->leads->listLeads($workspaceId, [], 1, 500) as $l) {
            if ($l->workspaceId === $workspaceId && $l->id !== null) {
                $out['lead'][$l->id] = $l->name;
            }
        }
        foreach ($this->deals->listDeals($workspaceId, [], 1, 500) as $d) {
            if ($d->workspaceId === $workspaceId && $d->id !== null) {
                $out['deal'][$d->id] = $d->name;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'research_record');
        $canCreate = $this->guard->allows($user, $ws, 'create', 'research_record');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'research_record');
        $page = max(1, (int) (is_string($query['paged'] ?? null) ? $query['paged'] : 1));

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Research')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        $related = $this->relatedOptions($ws->id);
        $records = array_values(array_filter(
            $this->service->listResearch($ws->id, [], $page, self::PER_PAGE),
            static fn (mixed $r): bool => $r instanceof ResearchRecord && $r->workspaceId === $ws->id,
        ));

        $out .= '<table class="widefat striped"><thead><tr>'
            . '<th>' . Html::e(I18n::t('Linked record')) . '</th>'
            . '<th>' . Html::e(I18n::t('Source')) . '</th>'
            . '<th>' . Html::e(I18n::t('Reference')) . '</th>'
            . '<th>' . Html::e(I18n::t('Status')) . '</th>'
            . '<th>' . Html::e(I18n::t('Confidence')) . '</th>'
            . '<th>' . Html::e(I18n::t('Researched on')) . '</th>'
            . '<th>' . Html::e(I18n::t('Next verification')) . '</th>'
            . ($canDelete ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '')
            . '</tr></thead><tbody>';
        if ($records === []) {
            $out .= '<tr><td colspan="' . ($canDelete ? 8 : 7) . '">' . Html::e(I18n::t('No research records yet.')) . '</td></tr>';
        }
        foreach ($records as $r) {
            $name = $related[$r->relatedType][$r->relatedId] ?? I18n::t('(not available)');
            $link = Html::isWebUrl($r->referenceUrl)
                ? '<a href="' . Html::e($r->referenceUrl) . '" target="_blank" rel="noopener noreferrer nofollow">' . Html::e($r->referenceUrl) . '</a>'
                : Html::e($r->referenceUrl ?? '');
            $out .= '<tr>'
                . '<td>' . Html::e(self::relatedLabel($r->relatedType) . ': ' . $name) . '</td>'
                . '<td>' . Html::e($r->source) . ($r->evidence !== null && $r->evidence !== '' ? '<br><small>' . Html::e($r->evidence) . '</small>' : '') . '</td>'
                . '<td>' . $link . '</td>'
                . '<td>' . Html::e(self::statusLabel($r->verificationStatus)) . '</td>'
                . '<td>' . Html::e($r->confidenceLevel !== null ? $r->confidenceLevel . '%' : '') . '</td>'
                . '<td>' . Html::e($r->dateResearched?->format('Y-m-d') ?? '') . '</td>'
                . '<td>' . Html::e($r->nextVerificationDate?->format('Y-m-d') ?? '') . '</td>';
            if ($canDelete) {
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE)
                    . '<input type="hidden" name="id" value="' . Html::e((string) $r->id) . '">'
                    . '<button type="submit" class="button button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td>';
            }
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        if ($canCreate) {
            $out .= '<h2>' . Html::e(I18n::t('Add research')) . '</h2>' . $this->formStart('create', self::ACTION_CREATE)
                . '<table class="form-table"><tbody>'
                . '<tr><th><label for="vendre-research-related">' . Html::e(I18n::t('Linked record')) . '</label></th><td><select id="vendre-research-related" name="related" required>';
            foreach ($related as $type => $records) {
                if ($records === []) {
                    continue;
                }
                $out .= '<optgroup label="' . Html::e(self::relatedLabel($type)) . '">';
                foreach ($records as $id => $name) {
                    $out .= '<option value="' . Html::e($type . ':' . $id) . '">' . Html::e($name) . '</option>';
                }
                $out .= '</optgroup>';
            }
            $out .= '</select></td></tr>'
                . '<tr><th><label for="vendre-research-source">' . Html::e(I18n::t('Source')) . '</label></th><td><input type="text" id="vendre-research-source" name="source" maxlength="255" required class="regular-text"></td></tr>'
                . '<tr><th><label for="vendre-research-url">' . Html::e(I18n::t('Reference URL')) . '</label></th><td><input type="url" id="vendre-research-url" name="reference_url" maxlength="2048" class="regular-text"></td></tr>'
                . '<tr><th><label for="vendre-research-date">' . Html::e(I18n::t('Researched on')) . '</label></th><td><input type="date" id="vendre-research-date" name="date_researched"></td></tr>'
                . '<tr><th><label for="vendre-research-evidence">' . Html::e(I18n::t('Evidence')) . '</label></th><td><textarea id="vendre-research-evidence" name="evidence" maxlength="2000" rows="4" class="large-text"></textarea></td></tr>'
                . '<tr><th><label for="vendre-research-status">' . Html::e(I18n::t('Status')) . '</label></th><td><select id="vendre-research-status" name="verification_status">';
            foreach (self::STATUSES as $status) {
                $out .= '<option value="' . Html::e($status) . '">' . Html::e(self::statusLabel($status)) . '</option>';
            }
            $out .= '</select></td></tr>'
                . '<tr><th><label for="vendre-research-confidence">' . Html::e(I18n::t('Confidence (0-100)')) . '</label></th><td><input type="number" id="vendre-research-confidence" name="confidence_level" min="0" max="100" step="1"></td></tr>'
                . '<tr><th><label for="vendre-research-next">' . Html::e(I18n::t('Next verification')) . '</label></th><td><input type="date" id="vendre-research-next" name="next_verification_date"></td></tr>'
                . '</tbody></table><p><button type="submit" class="button button-primary">' . Html::e(I18n::t('Add research')) . '</button></p></form>';
        }
        return $out . '</div>';
    }

    /**
     * Handles the create and delete forms. Returns a notice code for the redirect.
     *
     * @param array<string, mixed> $post already unslashed
     */
    public function handle(User $user, ?string $workspaceId, array $post, ?string $ip = null): string
    {
        $op = is_string($post['op'] ?? null) ? $post['op'] : '';
        [$nonceAction, $permission] = match ($op) {
            'create' => [self::ACTION_CREATE, 'create'],
            'delete' => [self::ACTION_DELETE, 'delete'],
            default => throw new AccessDeniedException('Unknown operation.'),
        };
        $this->guard->verifyNonce($post, $nonceAction);
        $ws = $this->guard->workspace($user, $workspaceId, $permission, 'research_record');

        if ($op === 'delete') {
            $id = is_string($post['id'] ?? null) ? trim($post['id']) : '';
            if ($id === '' || strlen($id) > 64) {
                return 'not_found';
            }
            return $this->service->deleteResearch($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
        }

        $v = [];
        foreach (self::FIELDS as $field => $max) {
            $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
            if (strlen($value) > $max) {
                return 'invalid';
            }
            $v[$field] = $value;
        }
        if ($v['source'] === '') {
            return 'invalid';
        }
        $status = $v['verification_status'] !== '' ? $v['verification_status'] : 'researched';
        if (!in_array($status, self::STATUSES, true)) {
            return 'invalid';
        }
        if ($v['reference_url'] !== '' && !Html::isWebUrl($v['reference_url'])) {
            return 'invalid';
        }
        $parts = explode(':', $v['related'], 2);
        if (count($parts) !== 2 || !in_array($parts[0], self::RELATED_TYPES, true) || $parts[1] === '' || strlen($parts[1]) > 64) {
            return 'invalid_related';
        }
        [$relatedType, $relatedId] = $parts;
        $found = match ($relatedType) {
            'organization' => $this->organizations->getOrganization($ws->id, $relatedId),
            'contact' => $this->contacts->getContact($ws->id, $relatedId),
            'lead' => $this->leads->getLead($ws->id, $relatedId),
            'deal' => $this->deals->getDeal($ws->id, $relatedId),
        };
        if ($found === null) {
            return 'invalid_related';
        }

        try {
            $this->service->createResearch($ws->id, [
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'source' => $v['source'],
                'reference_url' => $v['reference_url'],
                'date_researched' => $v['date_researched'],
                'evidence' => $v['evidence'],
                'verification_status' => $status,
                'confidence_level' => $v['confidence_level'],
                'next_verification_date' => $v['next_verification_date'],
            ], $user->id, $ip);
        } catch (CrossWorkspaceAccessException) {
            return 'invalid_related';
        } catch (\InvalidArgumentException) {
            return 'invalid';
        }
        return 'created';
    }

    private function formStart(string $op, string $nonceAction): string
    {
        return '<form method="post" action="' . Html::e($this->postUrl) . '">'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="' . $op . '">'
            . ($this->nonceField)($nonceAction);
    }
}
