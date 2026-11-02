<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\ActionNotAllowedException;
use Vendre\Crm\Application\Services\DuplicateMergeException;
use Vendre\Crm\Application\Services\DuplicateMergeService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

/**
 * Duplicates admin screen: candidate pairs of the active workspace and a manual merge.
 * Every role that can view sees the list; only owner and admin get the merge forms.
 * The workspace comes from the session, the surviving record is chosen by the user.
 */
final class DuplicatesPage
{
    public const SLUG = 'vendre-crm-duplicates';
    public const POST_ACTION = 'vendre_duplicate';
    public const ACTION_MERGE = 'vendre_duplicate_merge';
    public const MAX_SHOWN = 50;

    private const NOTICE_TYPES = [
        'merged' => 'success',
        'not_found' => 'warning',
        'same_record' => 'error',
        'invalid' => 'error',
        'failed' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private DuplicateMergeService $service,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'merged' => I18n::t('Records merged.'),
            'not_found' => I18n::t('Record not found in this workspace.'),
            'same_record' => I18n::t('Choose two different records.'),
            'invalid' => I18n::t('Unknown record type.'),
            'failed' => I18n::t('The merge failed and nothing was changed.'),
            default => '',
        };
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'duplicate');
        $type = is_string($query['type'] ?? null) && in_array($query['type'], DuplicateMergeService::TYPES, true) ? $query['type'] : 'contact';
        $canMerge = $this->guard->allows($user, $ws, 'merge', 'duplicate');
        $pairs = $this->service->candidates($ws->id, $type, $user->id);

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Duplicates')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }
        $out .= '<p>';
        foreach (DuplicateMergeService::TYPES as $t) {
            $label = $t === 'contact' ? I18n::t('Contacts') : I18n::t('Organizations');
            $out .= '<a class="button' . ($t === $type ? ' button-primary' : '') . '" href="' . Html::e('?page=' . self::SLUG . '&type=' . $t) . '">' . Html::e($label) . '</a> ';
        }
        $out .= '</p>';

        $out .= '<table class="widefat striped"><thead><tr><th>' . Html::e(I18n::t('Record A')) . '</th><th>' . Html::e(I18n::t('Record B'))
            . '</th><th>' . Html::e(I18n::t('Matched on')) . '</th>' . ($canMerge ? '<th>' . Html::e(I18n::t('Actions')) . '</th>' : '') . '</tr></thead><tbody>';
        $shown = 0;
        foreach ($pairs as $pair) {
            if ($shown >= self::MAX_SHOWN) {
                break;
            }
            $shown++;
            $out .= '<tr><td>' . Html::e($pair['a_label']) . '</td><td>' . Html::e($pair['b_label']) . '</td><td>' . Html::e($pair['field'] . ': ' . $pair['value']) . '</td>';
            if ($canMerge) {
                $out .= '<td>' . $this->mergeForm($type, $pair['a_id'], $pair['b_id'], I18n::t('Keep A, merge B into it'))
                    . $this->mergeForm($type, $pair['b_id'], $pair['a_id'], I18n::t('Keep B, merge A into it')) . '</td>';
            }
            $out .= '</tr>';
        }
        if ($shown === 0) {
            $out .= '<tr><td colspan="' . ($canMerge ? 4 : 3) . '">' . Html::e(I18n::t('No duplicates found.')) . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    /**
     * Handles the merge form. Returns a notice code for the redirect.
     *
     * @param array<string, mixed> $post already unslashed
     */
    public function handle(User $user, ?string $workspaceId, array $post, ?string $ip = null): string
    {
        $op = is_string($post['op'] ?? null) ? $post['op'] : '';
        if ($op !== 'merge') {
            throw new AccessDeniedException('Unknown operation.');
        }
        $this->guard->verifyNonce($post, self::ACTION_MERGE);
        $ws = $this->guard->workspace($user, $workspaceId, 'merge', 'duplicate');

        $type = is_string($post['type'] ?? null) ? $post['type'] : '';
        $survivorId = is_string($post['survivor_id'] ?? null) ? trim($post['survivor_id']) : '';
        $mergedId = is_string($post['merged_id'] ?? null) ? trim($post['merged_id']) : '';
        try {
            $this->service->merge($ws->id, $type, $survivorId, $mergedId, $user->id, $ip);
        } catch (DuplicateMergeException $e) {
            return match ($e->reason) {
                DuplicateMergeException::SAME_RECORD => 'same_record',
                DuplicateMergeException::INVALID_TYPE => 'invalid',
                default => 'not_found',
            };
        } catch (ActionNotAllowedException | CrossWorkspaceAccessException) {
            throw new AccessDeniedException('Not allowed in this workspace.');
        } catch (\Throwable) {
            return 'failed';
        }
        return 'merged';
    }

    private function mergeForm(string $type, string $survivorId, string $mergedId, string $label): string
    {
        $confirm = Html::e(json_encode(I18n::t('Merge these records? The merged record is deleted.'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '""');
        return '<form method="post" action="' . Html::e($this->postUrl) . '" onsubmit="return confirm(' . $confirm . ');">'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="merge">'
            . '<input type="hidden" name="type" value="' . Html::e($type) . '">'
            . '<input type="hidden" name="survivor_id" value="' . Html::e($survivorId) . '">'
            . '<input type="hidden" name="merged_id" value="' . Html::e($mergedId) . '">'
            . ($this->nonceField)(self::ACTION_MERGE)
            . '<button type="submit" class="button">' . Html::e($label) . '</button></form> ';
    }
}
