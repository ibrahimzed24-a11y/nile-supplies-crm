<section>
  <h2 style="margin: 0 0 1rem 0;">Pipeline Kanban</h2>
  <div class="vendre-kanban">
    <?php foreach ($columns ?? [] as $colId => $column): ?>
      <div class="vendre-kanban-column">
        <div class="vendre-kanban-column-header">
          <span class="vendre-kanban-column-title"><?= htmlspecialchars($column["stage"]->name, ENT_QUOTES) ?></span>
          <span class="vendre-kanban-column-count"><?= count($column["deals"]) ?></span>
        </div>
        <div class="vendre-kanban-cards">
          <?php foreach ($column["deals"] as $d): ?>
            <div class="vendre-kanban-card" draggable="true">
              <div class="vendre-kanban-card-title"><?= htmlspecialchars($d->name, ENT_QUOTES) ?></div>
              <div class="vendre-kanban-card-meta">
                Value: <?= number_format((float) $d->value, 2) ?> <?= htmlspecialchars($d->currency, ENT_QUOTES) ?> |
                Probability: <?= (int) $d->probability ?>%
              </div>
              <div style="margin-top: 0.5rem; font-size: 0.8125rem; color: var(--vendre-muted);">
                Owner: <?= htmlspecialchars($d->ownerId ?? '—', ENT_QUOTES) ?>
              </div>
              <form method="POST" action="<?= $base ?>/deals/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>/stage" style="display:inline;">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <input type="hidden" name="stage_id" value="<?= htmlspecialchars($colId, ENT_QUOTES) ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-secondary" data-move-stage data-deal-id="<?= htmlspecialchars($d->id, ENT_QUOTES) ?>" data-stage-id="<?= htmlspecialchars($colId, ENT_QUOTES) ?>">Move to this stage</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>