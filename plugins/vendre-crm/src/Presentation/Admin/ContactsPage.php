<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Domain\Entities\Contact;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

/**
 * Contacts admin screen: list, search, create, delete.
 * Same pattern as OrganizationsPage: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 */
final class ContactsPage
{
    public const SLUG = 'vendre-crm-contacts';
    public const POST_ACTION = 'vendre_contact';
    public const ACTION_CREATE = 'vendre_contact_create';
    public const ACTION_DELETE = 'vendre_contact_delete';
    public const PER_PAGE = 25;

    /** @var array<string, int> field => max length */
    public const FIELDS = [
        'first_name' => 100,
        'last_name' => 100,
        'organization_id' => 64,
        'job_title' => 150,
        'email' => 255,
        'phone' => 50,
        'whatsapp' => 50,
        'country' => 100,
        'linkedin_url' => 255,
        'notes' => 2000,
    ];

    private const NOTICE_TYPES = [
        'created' => 'success',
        'deleted' => 'success',
        'not_found' => 'warning',
        'invalid' => 'error',
        'invalid_org' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private ContactService $service,
        private OrganizationService $organizations,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'created' => I18n::t('Contact created.'),
            'deleted' => I18n::t('Contact deleted.'),
            'not_found' => I18n::t('Contact not found in this workspace.'),
            'invalid' => I18n::t('Please check the names, email and LinkedIn URL (http or https only).'),
            'invalid_org' => I18n::t('The selected organization does not belong to this workspace.'),
            default => '',
        };
    }

    private static function label(string $field): string
    {
        return match ($field) {
            'first_name' => I18n::t('First name'),
            'last_name' => I18n::t('Last name'),
            'organization_id' => I18n::t('Organization'),
            'job_title' => I18n::t('Job title'),
            'email' => I18n::t('Email'),
            'phone' => I18n::t('Phone'),
            'whatsapp' => I18n::t('WhatsApp'),
            'country' => I18n::t('Country'),
            'linkedin_url' => I18n::t('LinkedIn URL'),
            'notes' => I18n::t('Notes'),
            default => $field,
        };
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'contact');
        $page = max(1, min(10000, (int) (is_scalar($query['paged'] ?? null) ? $query['paged'] : 1)));
        $term = is_string($query['s'] ?? null) ? mb_substr(trim($query['s']), 0, 100) : '';
        $contacts = $term === ''
            ? $this->service->listContacts($ws->id, [], $page, self::PER_PAGE)
            : $this->service->searchContacts($ws->id, $term, $page, self::PER_PAGE);
        $canCreate = $this->guard->allows($user, $ws, 'create', 'contact');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'contact');

        // Organization names for this workspace only (used for the column and the select).
        $orgNames = [];
        foreach ($this->organizations->listOrganizations($ws->id, [], 1, 500) as $org) {
            if ($org instanceof Organization && $org->workspaceId === $ws->id && $org->id !== null) {
                $orgNames[$org->id] = $org->name;
            }
        }

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Contacts')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        $out .= '<form method="get"><input type="hidden" name="page" value="' . self::SLUG . '">'
            . '<input type="search" name="s" maxlength="100" value="' . Html::e($term) . '"> '
            . '<button type="submit" class="button">' . Html::e(I18n::t('Search')) . '</button></form>';

        if ($canCreate) {
            $out .= '<h2>' . Html::e(I18n::t('Add contact')) . '</h2>' . $this->formStart('create', self::ACTION_CREATE) . '<table class="form-table">';
            foreach (self::FIELDS as $field => $max) {
                $id = 'vendre-contact-' . $field;
                $out .= '<tr><th><label for="' . $id . '">' . Html::e(self::label($field)) . '</label></th><td>';
                if ($field === 'organization_id') {
                    $out .= '<select id="' . $id . '" name="organization_id"><option value="">' . Html::e(I18n::t('None')) . '</option>';
                    foreach ($orgNames as $orgId => $name) {
                        $out .= '<option value="' . Html::e((string) $orgId) . '">' . Html::e($name) . '</option>';
                    }
                    $out .= '</select>';
                } elseif ($field === 'notes') {
                    $out .= '<textarea id="' . $id . '" name="notes" maxlength="' . $max . '" rows="3" class="large-text"></textarea>';
                } else {
                    $type = match ($field) { 'linkedin_url' => 'url', 'email' => 'email', default => 'text' };
                    $required = in_array($field, ['first_name', 'last_name'], true) ? ' required' : '';
                    $out .= '<input id="' . $id . '" type="' . $type . '" name="' . $field . '" maxlength="' . $max . '"' . $required . ' class="regular-text">';
                }
                $out .= '</td></tr>';
            }
            $out .= '</table><p><button type="submit" class="button button-primary">' . Html::e(I18n::t('Add contact')) . '</button></p></form>';
        }

        $out .= '<table class="widefat striped"><thead><tr><th>' . Html::e(I18n::t('Name')) . '</th><th>' . Html::e(I18n::t('Organization'))
            . '</th><th>' . Html::e(I18n::t('Job title')) . '</th><th>' . Html::e(I18n::t('Email')) . '</th><th>' . Html::e(I18n::t('Phone')) . '</th>'
            . ($canDelete ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '') . '</tr></thead><tbody>';
        $shown = 0;
        foreach ($contacts as $contact) {
            if (!$contact instanceof Contact || $contact->workspaceId !== $ws->id) {
                continue;
            }
            $shown++;
            $orgName = $contact->organizationId !== null ? ($orgNames[$contact->organizationId] ?? '') : '';
            $out .= '<tr><td>' . Html::e($contact->fullName()) . '</td><td>' . Html::e($orgName) . '</td><td>' . Html::e($contact->jobTitle)
                . '</td><td>' . Html::e($contact->email) . '</td><td>' . Html::e($contact->phone) . '</td>';
            if ($canDelete) {
                $confirm = Html::e(json_encode(I18n::t('Delete this contact?'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '""');
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE, ' onsubmit="return confirm(' . $confirm . ');"')
                    . '<input type="hidden" name="id" value="' . Html::e((string) $contact->id) . '">'
                    . '<button type="submit" class="button button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td>';
            }
            $out .= '</tr>';
        }
        if ($shown === 0) {
            $out .= '<tr><td colspan="' . ($canDelete ? 6 : 5) . '">' . Html::e(I18n::t('No contacts found.')) . '</td></tr>';
        }
        $out .= '</tbody></table>';

        $base = '?page=' . self::SLUG . ($term !== '' ? '&s=' . rawurlencode($term) : '');
        $out .= '<p class="tablenav">';
        if ($page > 1) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page - 1)) . '">' . Html::e(I18n::t('Previous')) . '</a> ';
        }
        if (count($contacts) === self::PER_PAGE) {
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
        $ws = $this->guard->workspace($user, $workspaceId, $op, 'contact');

        if ($op === 'create') {
            $raw = [];
            foreach (self::FIELDS as $field => $max) {
                $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
                if (mb_strlen($value) > $max) {
                    return 'invalid';
                }
                $raw[$field] = $value === '' ? null : $value;
            }
            if ($raw['linkedin_url'] !== null && !Html::isWebUrl($raw['linkedin_url'])) {
                return 'invalid';
            }
            // The organization must exist in the session workspace; another workspace's id is rejected.
            if ($raw['organization_id'] !== null && $this->organizations->getOrganization($ws->id, $raw['organization_id']) === null) {
                return 'invalid_org';
            }
            $raw['first_name'] ??= '';
            $raw['last_name'] ??= '';
            try {
                $this->service->createContact($ws->id, $raw, $user->id, $ip);
            } catch (CrossWorkspaceAccessException) {
                return 'invalid_org';
            } catch (\InvalidArgumentException) {
                return 'invalid';
            }
            return 'created';
        }

        $id = is_string($post['id'] ?? null) ? trim($post['id']) : '';
        if ($id === '' || strlen($id) > 64) {
            return 'not_found';
        }
        return $this->service->deleteContact($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
    }

    private function formStart(string $op, string $nonceAction, string $extra = ''): string
    {
        return '<form method="post" action="' . Html::e($this->postUrl) . '"' . $extra . '>'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="' . $op . '">'
            . ($this->nonceField)($nonceAction);
    }
}
