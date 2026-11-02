<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\CrmSearchService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

/**
 * Global Search admin screen: read only, results grouped by entity.
 * The workspace comes from the session. The form is a GET form that carries a nonce for the
 * action "vendre_search"; a search with a missing or wrong nonce runs no query. There is no
 * mutation control on this screen and no admin-post handler.
 */
final class SearchPage
{
    public const SLUG = 'vendre-crm-search';
    public const ACTION_SEARCH = 'vendre_search';

    private const NOTICES = [
        'too_short' => 'Type at least 2 characters.',
        'too_long' => 'The search text is too long (100 characters at most).',
        'invalid' => 'The search text contains characters that cannot be used.',
        'invalid_type' => 'Unknown record type.',
    ];

    /**
     * @param \Closure(string): string $nonceField returns the hidden nonce input for an action
     * @param \Closure(string): string $nonceValue returns the nonce for an action (used in page links)
     */
    public function __construct(
        private CrmSearchService $service,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private \Closure $nonceValue,
    ) {
    }

    /** @return array<string, string> */
    private static function labels(): array
    {
        return [
            'contact' => I18n::t('Contacts'),
            'lead' => I18n::t('Leads'),
            'organization' => I18n::t('Organizations'),
            'deal' => I18n::t('Deals'),
            'activity' => I18n::t('Activities'),
            'task' => I18n::t('Tasks'),
            'note' => I18n::t('Notes'),
        ];
    }

    /** @param array<string, mixed> $query q, type, paged and the nonce, already unslashed */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'search');
        $term = is_string($query['q'] ?? null) ? $query['q'] : '';
        $type = is_string($query['type'] ?? null) ? $query['type'] : '';
        $paged = is_string($query['paged'] ?? null) || is_int($query['paged'] ?? null) ? max(1, (int) $query['paged']) : 1;
        $labels = self::labels();

        $out = self::styles() . '<div class="wrap vendre-crm vendre-search"><h1>' . Html::e(I18n::t('Search')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $out .= $this->form($term, $type, $labels);

        if (trim($term) === '') {
            return $out . '<p class="description">' . Html::e(I18n::t('Search contacts, leads, organizations, deals, activities, tasks and notes.')) . '</p></div>';
        }

        try {
            $this->guard->verifyNonce($query, self::ACTION_SEARCH);
        } catch (AccessDeniedException) {
            return $out . '<div class="notice notice-warning"><p>' . Html::e(I18n::t('The search form expired. Search again.')) . '</p></div></div>';
        }

        try {
            $result = $this->service->search($ws->id, $user->id, $term, $type, $paged);
        } catch (ActionNotAllowedException | CrossWorkspaceAccessException) {
            throw new AccessDeniedException('Not allowed in this workspace.');
        }

        if (isset(self::NOTICES[$result['status']])) {
            return $out . '<div class="notice notice-error"><p>' . Html::e(I18n::t(self::NOTICES[$result['status']])) . '</p></div></div>';
        }

        $any = false;
        $out .= '<div class="vendre-search-grid">';
        foreach ($result['groups'] as $t => $group) {
            if ($group['total'] === 0) {
                continue;
            }
            $any = true;
            $out .= $this->group($t, $labels[$t] ?? $t, $group, $result, $query);
        }
        $out .= '</div>';
        if (!$any) {
            $out .= '<p>' . Html::e(sprintf(I18n::t('No results for "%s".'), $result['term'])) . '</p>';
        }
        return $out . '</div>';
    }

    /** @param array<string, string> $labels */
    private function form(string $term, string $type, array $labels): string
    {
        $out = '<form method="get" action="" class="vendre-search-form" role="search">'
            . '<input type="hidden" name="page" value="' . Html::e(self::SLUG) . '">'
            . ($this->nonceField)(self::ACTION_SEARCH)
            . '<label class="screen-reader-text" for="vendre-search-q">' . Html::e(I18n::t('Search')) . '</label>'
            . '<input type="search" id="vendre-search-q" name="q" maxlength="100" value="' . Html::e($term) . '" placeholder="' . Html::e(I18n::t('Search the CRM')) . '">'
            . '<label class="screen-reader-text" for="vendre-search-type">' . Html::e(I18n::t('Record type')) . '</label>'
            . '<select id="vendre-search-type" name="type"><option value="">' . Html::e(I18n::t('All types')) . '</option>';
        foreach ($labels as $key => $label) {
            $out .= '<option value="' . Html::e($key) . '"' . ($key === $type ? ' selected' : '') . '>' . Html::e($label) . '</option>';
        }
        return $out . '</select><button type="submit" class="button button-primary">' . Html::e(I18n::t('Search')) . '</button></form>';
    }

    /**
     * @param array{total: int, items: list<array<string, string>>} $group
     * @param array<string, mixed> $result
     * @param array<string, mixed> $query
     */
    private function group(string $type, string $label, array $group, array $result, array $query): string
    {
        $out = '<section class="vendre-search-card"><h2>' . Html::e($label) . ' <span class="count">(' . (int) $group['total'] . ')</span></h2><ul>';
        foreach ($group['items'] as $item) {
            $out .= '<li><strong>' . Html::e($item['title'] !== '' ? $item['title'] : I18n::t('(untitled)')) . '</strong>';
            if ($item['subtitle'] !== '') {
                $out .= ' <span class="description">' . Html::e($item['subtitle']) . '</span>';
            }
            if ($item['related_label'] !== '') {
                $out .= '<br><span class="description">' . Html::e(I18n::t('Related to')) . ': ' . Html::e($item['related_label']) . '</span>';
            }
            if ($item['snippet'] !== '') {
                $out .= '<br><span class="vendre-snippet">' . Html::e($item['snippet']) . '</span>';
            }
            $out .= '</li>';
        }
        $out .= '</ul>';

        $links = '';
        if ($result['type'] === null) {
            if ($group['total'] > count($group['items'])) {
                $links .= '<a href="' . Html::e($this->url($result['term'], $type, 1)) . '">' . Html::e(I18n::t('Show all')) . '</a>';
            }
        } else {
            $page = (int) $result['page'];
            $perPage = (int) $result['per_page'];
            if ($page > 1) {
                $links .= '<a href="' . Html::e($this->url($result['term'], $type, $page - 1)) . '">' . Html::e(I18n::t('Previous')) . '</a> ';
            }
            if ($page * $perPage < $group['total']) {
                $links .= '<a href="' . Html::e($this->url($result['term'], $type, $page + 1)) . '">' . Html::e(I18n::t('Next')) . '</a>';
            }
        }
        return $out . ($links !== '' ? '<p class="vendre-search-nav">' . $links . '</p>' : '') . '</section>';
    }

    private function url(string $term, string $type, int $page): string
    {
        return '?' . http_build_query([
            'page' => self::SLUG,
            'q' => $term,
            'type' => $type,
            'paged' => $page,
            AdminGuard::NONCE_FIELD => ($this->nonceValue)(self::ACTION_SEARCH),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function styles(): string
    {
        return '<style>'
            . '.vendre-search-form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:12px 0}'
            . '.vendre-search-form input[type=search]{flex:1 1 240px;min-width:0;max-width:100%}'
            . '.vendre-search-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px}'
            . '.vendre-search-card{background:#fff;border:1px solid #c3c4c7;padding:4px 16px 12px;overflow-wrap:anywhere}'
            . '.vendre-search-card ul{margin:0;padding:0;list-style:none}.vendre-search-card li{padding:8px 0;border-top:1px solid #f0f0f1}'
            . '.vendre-snippet{color:#50575e}'
            . '</style>';
    }
}
