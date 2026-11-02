<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ActivityService;
use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Domain\Entities\Activity;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

/**
 * Activities admin screen: list, log and delete activities of the session workspace.
 * Same pattern as the other screens: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 * The linked record is checked here for a clear notice and again by ActivityRepository.
 */
final class ActivitiesPage
{
    public const SLUG = 'vendre-crm-activities';
    public const POST_ACTION = 'vendre_activity';
    public const ACTION_CREATE = 'vendre_activity_create';
    public const ACTION_DELETE = 'vendre_activity_delete';
    public const PER_PAGE = 25;

    /** Posted field => max length. "related" is "type:id". */
    public const FIELDS = [
        'activity_type' => 20,
        'related' => 80,
        'date_time' => 16,
        'outcome' => 255,
        'notes' => 2000,
    ];

    public const TYPES = ['call', 'meeting', 'followup', 'email', 'note', 'other'];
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
        private ActivityService $service,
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
            'created' => I18n::t('Activity logged.'),
            'deleted' => I18n::t('Activity deleted.'),
            'not_found' => I18n::t('Activity not found in this workspace.'),
            'invalid' => I18n::t('Please check the activity type, date and lengths.'),
            'invalid_related' => I18n::t('The linked record does not belong to this workspace.'),
            default => '',
        };
    }

    private static function typeLabel(string $type): string
    {
        return match ($type) {
            'call' => I18n::t('Call'),
            'meeting' => I18n::t('Meeting'),
            'followup' => I18n::t('Follow-up'),
            'email' => I18n::t('Email'),
            'note' => I18n::t('Note'),
            'other' => I18n::t('Other'),
            default => $type,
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

    /**
     * Records of the workspace that an activity may point at.
     *
     * @return array<string, array<string, string>> related type => [id => name]
     */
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
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'activity');
        $canCreate = $this->guard->allows($user, $ws, 'create', 'activity');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'activity');
        $page = max(1, (int) (is_string($query['paged'] ?? null) ? $query['paged'] : 1));

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Activities')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        $related = $this->relatedOptions($ws->id);
        $activities = array_values(array_filter(
            $this->service->listActivities($ws->id, [], $page, self::PER_PAGE),
            static fn (mixed $a): bool => $a instanceof Activity && $a->workspaceId === $ws->id,
        ));

        $out .= '<table class="widefat striped"><thead><tr>'
            . '<th>' . Html::e(I18n::t('Date')) . '</th>'
            . '<th>' . Html::e(I18n::t('Type')) . '</th>'
            . '<th>' . Html::e(I18n::t('Linked record')) . '</th>'
            . '<th>' . Html::e(I18n::t('Outcome')) . '</th>'
            . '<th>' . Html::e(I18n::t('Notes')) . '</th>'
            . ($canDelete ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '')
            . '</tr></thead><tbody>';
        if ($activities === []) {
            $out .= '<tr><td colspan="' . ($canDelete ? 6 : 5) . '">' . Html::e(I18n::t('No activities yet.')) . '</td></tr>';
        }
        foreach ($activities as $a) {
            $name = $related[$a->relatedType][$a->relatedId] ?? I18n::t('(not available)');
            $out .= '<tr>'
                . '<td>' . Html::e($a->dateTime->format('Y-m-d H:i')) . '</td>'
                . '<td>' . Html::e(self::typeLabel($a->activityType)) . '</td>'
                . '<td>' . Html::e(self::relatedLabel($a->relatedType) . ': ' . $name) . '</td>'
                . '<td>' . Html::e($a->outcome ?? '') . '</td>'
                . '<td>' . Html::e($a->notes ?? '') . '</td>';
            if ($canDelete) {
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE)
                    . '<input type="hidden" name="id" value="' . Html::e((string) $a->id) . '">'
                    . '<button type="submit" class="button button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td>';
            }
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        if ($canCreate) {
            $out .= '<h2>' . Html::e(I18n::t('Log an activity')) . '</h2>' . $this->formStart('create', self::ACTION_CREATE)
                . '<table class="form-table"><tbody>'
                . '<tr><th><label for="vendre-activity-type">' . Html::e(I18n::t('Type')) . '</label></th><td><select id="vendre-activity-type" name="activity_type">';
            foreach (self::TYPES as $type) {
                $out .= '<option value="' . Html::e($type) . '">' . Html::e(self::typeLabel($type)) . '</option>';
            }
            $out .= '</select></td></tr>'
                . '<tr><th><label for="vendre-activity-related">' . Html::e(I18n::t('Linked record')) . '</label></th><td><select id="vendre-activity-related" name="related" required>';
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
                . '<tr><th><label for="vendre-activity-date">' . Html::e(I18n::t('Date and time')) . '</label></th><td><input type="datetime-local" id="vendre-activity-date" name="date_time"></td></tr>'
                . '<tr><th><label for="vendre-activity-outcome">' . Html::e(I18n::t('Outcome')) . '</label></th><td><input type="text" id="vendre-activity-outcome" name="outcome" maxlength="255" class="regular-text"></td></tr>'
                . '<tr><th><label for="vendre-activity-notes">' . Html::e(I18n::t('Notes')) . '</label></th><td><textarea id="vendre-activity-notes" name="notes" maxlength="2000" rows="4" class="large-text"></textarea></td></tr>'
                . '</tbody></table><p><button type="submit" class="button button-primary">' . Html::e(I18n::t('Log activity')) . '</button></p></form>';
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
        $ws = $this->guard->workspace($user, $workspaceId, $permission, 'activity');

        if ($op === 'delete') {
            $id = is_string($post['id'] ?? null) ? trim($post['id']) : '';
            if ($id === '' || strlen($id) > 64) {
                return 'not_found';
            }
            return $this->service->deleteActivity($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
        }

        $v = [];
        foreach (self::FIELDS as $field => $max) {
            $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
            if (strlen($value) > $max) {
                return 'invalid';
            }
            $v[$field] = $value;
        }
        if (!in_array($v['activity_type'], self::TYPES, true)) {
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
        $dateTime = '';
        if ($v['date_time'] !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v['date_time']);
            if ($parsed === false || $parsed->format('Y-m-d\TH:i') !== $v['date_time']) {
                return 'invalid';
            }
            $dateTime = $parsed->format('Y-m-d H:i:s');
        }

        try {
            $this->service->createActivity($ws->id, [
                'activity_type' => $v['activity_type'],
                'related_type' => $relatedType,
                'related_id' => $relatedId,
                'date_time' => $dateTime,
                'outcome' => $v['outcome'] !== '' ? $v['outcome'] : null,
                'notes' => $v['notes'] !== '' ? $v['notes'] : null,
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
