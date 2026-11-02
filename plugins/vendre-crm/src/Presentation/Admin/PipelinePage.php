<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;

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
    public const DEALS_PER_STAGE = 50;

    /** Seeding stages changes workspace configuration: owner/admin only (cap vendre_manage_workspaces). */
    public const SEED_PERMISSION = 'manage_stages';

    private const NOTICE_TYPES = [
        'moved' => 'success',
        'seeded' => 'success',
        'exists' => 'warning',
        'not_found' => 'warning',
        'invalid_stage' => 'error',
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
            return $out . '</div>';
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
        return $out . '</div></div>';
    }

    /**
     * Handles the move and seed forms. Returns a notice code for the redirect.
     *
     * @param array<string, mixed> $post already unslashed
     */
    public function handle(User $user, ?string $workspaceId, array $post, ?string $ip = null): string
    {
        $op = is_string($post['op'] ?? null) ? $post['op'] : '';
        [$nonceAction, $permission, $resource] = match ($op) {
            'move' => [self::ACTION_MOVE, 'edit', 'deal'],
            'seed' => [self::ACTION_SEED, self::SEED_PERMISSION, 'pipeline_stage'],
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

    private function formStart(string $op, string $nonceAction): string
    {
        return '<form method="post" action="' . Html::e($this->postUrl) . '">'
            . '<input type="hidden" name="action" value="' . self::POST_ACTION . '">'
            . '<input type="hidden" name="op" value="' . $op . '">'
            . ($this->nonceField)($nonceAction);
    }
}
