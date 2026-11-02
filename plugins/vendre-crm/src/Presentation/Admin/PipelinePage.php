<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;

/**
 * Pipeline (kanban) admin screen: one column per stage of the session workspace,
 * a "move to stage" form on each deal, and seeding the default stages when there are none.
 * Same pattern as the other screens: AdminGuard for workspace, role and nonce;
 * every value printed through Html::e; strings through I18n::t.
 */
final class PipelinePage
{
    public const SLUG = 'vendre-crm-pipeline';
    public const POST_ACTION = 'vendre_pipeline';
    public const ACTION_MOVE = 'vendre_pipeline_move';
    public const ACTION_SEED = 'vendre_pipeline_seed';
    public const ACTION_STAGE_CREATE = 'vendre_pipeline_stage_create';
    public const ACTION_STAGE_UPDATE = 'vendre_pipeline_stage_update';
    public const ACTION_STAGE_REORDER = 'vendre_pipeline_stage_reorder';
    public const ACTION_STAGE_DELETE = 'vendre_pipeline_stage_delete';
    public const DEALS_PER_STAGE = 50;

    /** Seeding stages changes workspace configuration: owner/admin only (cap vendre_manage_workspaces). */
    public const SEED_PERMISSION = 'manage_stages';

    private const NOTICE_TYPES = [
        'moved' => 'success',
        'seeded' => 'success',
        'exists' => 'warning',
        'not_found' => 'warning',
        'invalid_stage' => 'error',
        'stage_created' => 'success',
        'stage_updated' => 'success',
        'stage_reordered' => 'success',
        'stage_deleted' => 'success',
        'stage_not_found' => 'warning',
        'blocked' => 'error',
        'invalid' => 'error',
    ];

    /** @param \Closure(string): string $nonceField returns the hidden nonce input for an action */
    public function __construct(
        private DealService $deals,
        private PipelineStageService $stages,
        private AdminGuard $guard,
        private \Closure $nonceField,
        private string $postUrl,
    ) {
    }

    private static function notice(string $code): string
    {
        return match ($code) {
            'moved' => I18n::t('Deal moved.'),
            'seeded' => I18n::t('Default pipeline stages created.'),
            'exists' => I18n::t('This workspace already has pipeline stages.'),
            'not_found' => I18n::t('Deal not found in this workspace.'),
            'invalid_stage' => I18n::t('That stage does not belong to this workspace.'),
            'stage_created' => I18n::t('Stage created.'),
            'stage_updated' => I18n::t('Stage updated.'),
            'stage_reordered' => I18n::t('Stage order updated.'),
            'stage_deleted' => I18n::t('Stage deleted.'),
            'stage_not_found' => I18n::t('Stage not found in this workspace.'),
            'blocked' => I18n::t('This stage still has deals. Move them to another stage first.'),
            'invalid' => I18n::t('Check the stage name (1 to 100 characters), the colour (#RRGGBB) and that it is not both won and lost.'),
            default => '',
        };
    }

    /** @param array<string, mixed> $query */
    public function render(User $user, ?string $workspaceId, array $query): string
    {
        $ws = $this->guard->workspace($user, $workspaceId, 'view', 'deal');
        $canMove = $this->guard->allows($user, $ws, 'edit', 'deal');
        $canSeed = $this->guard->allows($user, $ws, self::SEED_PERMISSION, 'pipeline_stage');

        $out = '<div class="wrap vendre-crm"><h1>' . Html::e(I18n::t('Pipeline')) . ' <small>' . Html::e($ws->name) . '</small></h1>';
        $code = is_string($query['vendre_notice'] ?? null) ? $query['vendre_notice'] : '';
        if (isset(self::NOTICE_TYPES[$code])) {
            $out .= '<div class="notice notice-' . self::NOTICE_TYPES[$code] . '"><p>' . Html::e(self::notice($code)) . '</p></div>';
        }

        $stages = array_values(array_filter(
            $this->stages->listStages($ws->id),
            static fn (mixed $s): bool => $s instanceof PipelineStage && $s->workspaceId === $ws->id,
        ));
        usort($stages, static fn (PipelineStage $a, PipelineStage $b): int => $a->sortOrder <=> $b->sortOrder);

        if ($stages === []) {
            $out .= '<p>' . Html::e(I18n::t('This workspace has no pipeline stages yet.')) . '</p>';
            if ($canSeed) {
                $out .= $this->formStart('seed', self::ACTION_SEED)
                    . '<button type="submit" class="button button-primary">' . Html::e(I18n::t('Create default stages')) . '</button></form>';
            }
            return $out . ($canSeed ? $this->stageCreateForm() : '') . '</div>';
        }

        $out .= '<div class="vendre-kanban" style="display:flex;gap:12px;overflow-x:auto;align-items:flex-start">';
        foreach ($stages as $stage) {
            $deals = array_values(array_filter(
                $this->deals->findDealsByStage($ws->id, (string) $stage->id, 1, self::DEALS_PER_STAGE),
                static fn (mixed $d): bool => $d instanceof Deal && $d->workspaceId === $ws->id && $d->pipelineStageId === $stage->id,
            ));
            $color = $stage->color !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $stage->color) === 1 ? $stage->color : '#6B7280';
            $out .= '<div class="vendre-stage" style="min-width:240px;background:#f6f7f7;border-top:4px solid ' . $color . ';padding:8px">'
                . '<h2 style="margin:0 0 8px">' . Html::e($stage->name) . ' <span class="count">(' . count($deals) . ')</span></h2>';
            if ($deals === []) {
                $out .= '<p class="description">' . Html::e(I18n::t('No deals.')) . '</p>';
            }
            foreach ($deals as $deal) {
                $out .= '<div class="vendre-deal card" style="margin:0 0 8px;padding:8px">'
                    . '<strong>' . Html::e($deal->name) . '</strong><br>'
                    . Html::e(number_format($deal->value, 2) . ' ' . $deal->currency);
                if ($canMove) {
                    $out .= $this->formStart('move', self::ACTION_MOVE)
                        . '<input type="hidden" name="deal_id" value="' . Html::e((string) $deal->id) . '">'
                        . '<label class="screen-reader-text" for="vendre-move-' . Html::e((string) $deal->id) . '">' . Html::e(I18n::t('Move to stage')) . '</label>'
                        . '<select id="vendre-move-' . Html::e((string) $deal->id) . '" name="stage_id">';
                    foreach ($stages as $target) {
                        $out .= '<option value="' . Html::e((string) $target->id) . '"' . ($target->id === $stage->id ? ' selected' : '') . '>'
                            . Html::e($target->name) . '</option>';
                    }
                    $out .= '</select> <button type="submit" class="button button-small">' . Html::e(I18n::t('Move')) . '</button></form>';
                }
                $out .= '</div>';
            }
            $out .= '</div>';
        }
        $out .= '</div>';
        if ($canSeed) {
            $out .= $this->stageManager($stages);
        }
        return $out . '</div>';
    }

    /**
     * Handles the move, seed and stage-management forms. Returns a notice code for the redirect.
     *
     * @param array<string, mixed> $post already unslashed
     */
    public function handle(User $user, ?string $workspaceId, array $post, ?string $ip = null): string
    {
        $op = is_string($post['op'] ?? null) ? $post['op'] : '';
        [$nonceAction, $permission, $resource] = match ($op) {
            'move' => [self::ACTION_MOVE, 'edit', 'deal'],
            'seed' => [self::ACTION_SEED, self::SEED_PERMISSION, 'pipeline_stage'],
            'create_stage' => [self::ACTION_STAGE_CREATE, self::SEED_PERMISSION, 'pipeline_stage'],
            'update_stage' => [self::ACTION_STAGE_UPDATE, self::SEED_PERMISSION, 'pipeline_stage'],
            'reorder_stage' => [self::ACTION_STAGE_REORDER, self::SEED_PERMISSION, 'pipeline_stage'],
            'delete_stage' => [self::ACTION_STAGE_DELETE, self::SEED_PERMISSION, 'pipeline_stage'],
            default => throw new AccessDeniedException('Unknown operation.'),
        };
        $this->guard->verifyNonce($post, $nonceAction);
        $ws = $this->guard->workspace($user, $workspaceId, $permission, $resource);

        if ($op === 'seed') {
            if ($this->stages->listStages($ws->id) !== []) {
                return 'exists';
            }
            $this->stages->seedDefaultStages($ws->id, $user->id, $ip);
            return 'seeded';
        }
        if ($op !== 'move') {
            return $this->handleStage($op, $ws->id, $post, $user, $ip);
        }

        $dealId = is_string($post['deal_id'] ?? null) ? trim($post['deal_id']) : '';
        $stageId = is_string($post['stage_id'] ?? null) ? trim($post['stage_id']) : '';
        if ($stageId === '' || strlen($stageId) > 64 || $this->stages->getStage($ws->id, $stageId) === null) {
            return 'invalid_stage';
        }
        if ($dealId === '' || strlen($dealId) > 64 || $this->deals->getDeal($ws->id, $dealId) === null) {
            return 'not_found';
        }
        try {
            $this->deals->moveDealToStage($ws->id, $dealId, $stageId, $user->id, $ip);
        } catch (CrossWorkspaceAccessException) {
            return 'invalid_stage';
        } catch (\DomainException) {
            return 'not_found';
        }
        return 'moved';
    }

    /**
     * Stage create/update/reorder/delete. The stage id is looked up in the session workspace
     * only, so an id of another workspace answers stage_not_found and changes nothing.
     *
     * @param array<string, mixed> $post
     */
    private function handleStage(string $op, string $workspaceId, array $post, User $user, ?string $ip): string
    {
        $field = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $fields = static fn (): array => [
            'name' => $field('name'),
            'color' => $field('color'),
            'is_closed_won' => $field('is_closed_won'),
            'is_closed_lost' => $field('is_closed_lost'),
        ];
        if ($op === 'create_stage') {
            try {
                $this->stages->createStage($workspaceId, $fields(), $user->id, $ip);
            } catch (\InvalidArgumentException | \PDOException) {
                return 'invalid';
            }
            return 'stage_created';
        }

        $stageId = $field('stage_id');
        if ($stageId === '' || strlen($stageId) > 64 || $this->stages->getStage($workspaceId, $stageId) === null) {
            return 'stage_not_found';
        }
        try {
            match ($op) {
                'update_stage' => $this->stages->updateStage($workspaceId, $stageId, $fields(), $user->id, $ip),
                'reorder_stage' => $this->stages->reorderStage($workspaceId, $stageId, $field('direction'), $user->id, $ip),
                default => $this->stages->deleteStage($workspaceId, $stageId, $user->id, $ip),
            };
        } catch (DeletionBlockedException) {
            return 'blocked';
        } catch (\PDOException) {
            return $op === 'delete_stage' ? 'blocked' : 'invalid';
        } catch (\InvalidArgumentException) {
            return 'invalid';
        } catch (CrossWorkspaceAccessException | \DomainException) {
            return 'stage_not_found';
        }
        return match ($op) {
            'update_stage' => 'stage_updated',
            'reorder_stage' => 'stage_reordered',
            default => 'stage_deleted',
        };
    }

    /** @param list<PipelineStage> $stages */
    private function stageManager(array $stages): string
    {
        $out = '<h2>' . Html::e(I18n::t('Manage stages')) . '</h2>'
            . '<table class="widefat striped vendre-stages"><thead><tr>'
            . '<th>' . Html::e(I18n::t('Stage')) . '</th>'
            . '<th>' . Html::e(I18n::t('Order')) . '</th>'
            . '<th>' . Html::e(I18n::t('Delete')) . '</th>'
            . '</tr></thead><tbody>';
        $last = count($stages) - 1;
        foreach ($stages as $i => $stage) {
            $hidden = '<input type="hidden" name="stage_id" value="' . Html::e((string) $stage->id) . '">';
            $out .= '<tr><td>' . $this->formStart('update_stage', self::ACTION_STAGE_UPDATE) . $hidden
                . $this->stageFields($stage->name, (string) $stage->color, $stage->isClosedWon, $stage->isClosedLost)
                . ' <button type="submit" class="button button-small">' . Html::e(I18n::t('Save')) . '</button></form></td><td>';
            foreach (['up' => I18n::t('Up'), 'down' => I18n::t('Down')] as $direction => $label) {
                if (($direction === 'up' && $i === 0) || ($direction === 'down' && $i === $last)) {
                    continue;
                }
                $out .= $this->formStart('reorder_stage', self::ACTION_STAGE_REORDER) . $hidden
                    . '<input type="hidden" name="direction" value="' . $direction . '">'
                    . '<button type="submit" class="button button-small">' . Html::e($label) . '</button></form>';
            }
            $out .= '</td><td>' . $this->formStart('delete_stage', self::ACTION_STAGE_DELETE) . $hidden
                . '<button type="submit" class="button button-small button-link-delete">' . Html::e(I18n::t('Delete')) . '</button></form></td></tr>';
        }
        return $out . '</tbody></table>' . $this->stageCreateForm();
    }

    private function stageCreateForm(): string
    {
        return '<h3>' . Html::e(I18n::t('Add stage')) . '</h3>'
            . $this->formStart('create_stage', self::ACTION_STAGE_CREATE)
            . $this->stageFields('', '', false, false)
            . ' <button type="submit" class="button button-primary">' . Html::e(I18n::t('Add stage')) . '</button></form>';
    }

    private function stageFields(string $name, string $color, bool $won, bool $lost): string
    {
        return '<input type="text" name="name" required maxlength="100" placeholder="' . Html::e(I18n::t('Stage name')) . '" value="' . Html::e($name) . '"> '
            . '<input type="text" name="color" maxlength="7" size="8" placeholder="#RRGGBB" value="' . Html::e($color) . '"> '
            . '<label><input type="checkbox" name="is_closed_won" value="1"' . ($won ? ' checked' : '') . '> ' . Html::e(I18n::t('Won')) . '</label> '
            . '<label><input type="checkbox" name="is_closed_lost" value="1"' . ($lost ? ' checked' : '') . '> ' . Html::e(I18n::t('Lost')) . '</label>';
    }

    private function formStart(string $op, string $nonceAction): string
    {
        return '<form method="post" action="' . Html::e($this->postUrl) . '">'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="' . $op . '">'
            . ($this->nonceField)($nonceAction);
    }
}
