<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;

/**
 * Organizations admin screen: list, search, create, delete.
 * Rendering returns escaped HTML; handle() is the admin-post form handler.
 */
final class OrganizationsPage
{
    public const SLUG = 'vendre-crm-organizations';
    public const POST_ACTION = 'vendre_org';
    public const ACTION_CREATE = 'vendre_org_create';
    public const ACTION_DELETE = 'vendre_org_delete';
    public const PER_PAGE = 25;

    /** @var array<string, int> field => max length */
    private const FIELDS = [
        'name' => 255,
        'website' => 255,
        'industry' => 100,
        'country' => 100,
        'city' => 100,
        'business_email' => 255,
        'phone' => 50,
    ];

    /** @var array<string, array{0: string, 1: string}> */
    private const NOTICES = [
        'created' => ['success', 'Organization created.'],
        'deleted' => ['success', 'Organization deleted.'],
        'not_found' => ['warning', 'Organization not found in this workspace.'],
        'invalid' => ['error', 'Please check the name, email and website (http or https only).'],
        'blocked' => ['error', 'This organization still has linked records and was not deleted.'],
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private OrganizationService $service,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'organization');
        $page = max(1, min(10000, (int) (is_scalar($query['paged'] ?? null) ? $query['paged'] : 1)));
        $term = is_string($query['s'] ?? null) ? mb_substr(trim($query['s']), 0, 100) : '';
        $orgs = $term === ''
            ? $this->service->listOrganizations($ws->id, [], $page, self::PER_PAGE)
            : $this->service->searchOrganizations($ws->id, $term, $page, self::PER_PAGE);
        $canCreate = $this->guard->allows($user, $ws, 'create', 'organization');
        $canDelete = $this->guard->allows($user, $ws, 'delete', 'organization');

        $out = '<div class="wrap vendre-crm"><h1>Organizations <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICES[$code])) {
            [$type, $text] = self::NOTICES[$code];
            $out .= '<div class="notice notice-' . $type . '"><p>' . Html::e($text) . '</p></div>';
        }

        $out .= '<form method="get"><input type="hidden" name="page" value="' . self::SLUG . '">'
            . '<input type="search" name="s" maxlength="100" value="' . Html::e($term) . '"> '
            . '<button type="submit" class="button">Search</button></form>';

        if ($canCreate) {
            $out .= '<h2>Add organization</h2>' . $this->formStart('create', self::ACTION_CREATE) . '<table class="form-table">';
            foreach (self::FIELDS as $field => $max) {
                $type = match ($field) { 'website' => 'url', 'business_email' => 'email', default => 'text' };
                $label = ucfirst(str_replace('_', ' ', $field));
                $out .= '<tr><th><label for="vendre-org-' . $field . '">' . Html::e($label) . '</label></th><td>'
                    . '<input id="vendre-org-' . $field . '" type="' . $type . '" name="' . $field . '" maxlength="' . $max . '"'
                    . ($field === 'name' ? ' required' : '') . ' class="regular-text"></td></tr>';
            }
            $out .= '</table><p><button type="submit" class="button button-primary">Add organization</button></p></form>';
        }

        $out .= '<table class="widefat striped"><thead><tr><th>Name</th><th>Website</th><th>Industry</th><th>Country</th><th>Email</th>'
            . ($canDelete ? '<th>Actions</th>' : '') . '</tr></thead><tbody>';
        $shown = 0;
        foreach ($orgs as $org) {
            if (!$org instanceof Organization || $org->workspaceId !== $ws->id) {
                continue;
            }
            $shown++;
            $site = Html::isWebUrl($org->website)
                ? '<a href="' . Html::e($org->website) . '" rel="noopener noreferrer" target="_blank">' . Html::e($org->website) . '</a>'
                : Html::e($org->website);
            $out .= '<tr><td>' . Html::e($org->name) . '</td><td>' . $site . '</td><td>' . Html::e($org->industry)
                . '</td><td>' . Html::e($org->country) . '</td><td>' . Html::e($org->businessEmail) . '</td>';
            if ($canDelete) {
                $out .= '<td>' . $this->formStart('delete', self::ACTION_DELETE, ' onsubmit="return confirm(\'Delete this organization?\');"')
                    . '<input type="hidden" name="id" value="' . Html::e((string) $org->id) . '">'
                    . '<button type="submit" class="button button-link-delete">Delete</button></form></td>';
            }
            $out .= '</tr>';
        }
        if ($shown === 0) {
            $out .= '<tr><td colspan="' . ($canDelete ? 6 : 5) . '">No organizations found.</td></tr>';
        }
        $out .= '</tbody></table>';

        $base = '?page=' . self::SLUG . ($term !== '' ? '&s=' . rawurlencode($term) : '');
        $out .= '<p class="tablenav">';
        if ($page > 1) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page - 1)) . '">Previous</a> ';
        }
        if (count($orgs) === self::PER_PAGE) {
            $out .= '<a class="button" href="' . Html::e($base . '&paged=' . ($page + 1)) . '">Next</a>';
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
        $ws = $this->guard->workspace($user, $workspaceId, $op, 'organization');

        if ($op === 'create') {
            $raw = [];
            foreach (self::FIELDS as $field => $max) {
                $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
                if (mb_strlen($value) > $max) {
                    return 'invalid';
                }
                $raw[$field] = $value === '' ? null : $value;
            }
            if ($raw['website'] !== null && !Html::isWebUrl($raw['website'])) {
                return 'invalid';
            }
            $raw['name'] ??= '';
            try {
                $this->service->createOrganization($ws->id, $raw, $user->id, $ip);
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
            return $this->service->deleteOrganization($ws->id, $id, $user->id, $ip) ? 'deleted' : 'not_found';
        } catch (DeletionBlockedException | \PDOException) {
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
