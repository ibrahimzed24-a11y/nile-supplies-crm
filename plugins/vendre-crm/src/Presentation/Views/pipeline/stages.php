<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Pipeline stages</h2>
    <a href="<?= $base ?>/pipeline/kanban" class="vendre-btn vendre-btn-secondary">View Kanban</a>
  </div>

  <?php if (!empty($error)): ?>
    <div class="vendre-flash" style="background:#fdecea; color:var(--vendre-danger); border-color:var(--vendre-danger);"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>

  <?php if (empty($stages)): ?>
    <div class="vendre-empty">No stages defined. Add your first stage below.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Name</th><th>Slug</th><th>Sort order</th><th>Color</th><th>Type</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($stages as $s): ?>
          <tr>
            <td><?= htmlspecialchars($s->name, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($s->slug, ENT_QUOTES) ?></td>
            <td><?= (int) $s->sortOrder ?></td>
            <td><?= htmlspecialchars($s->color ?? '—', ENT_QUOTES) ?></td>
            <td>
              <?php if ($s->isClosedWon): echo 'Closed - Won'; elseif ($s->isClosedLost): echo 'Closed - Lost'; else: echo 'Open'; endif ?>
            </td>
            <td>
              <form method="POST" action="<?= $base ?>/pipeline/stages/<?= htmlspecialchars($s->id, ENT_QUOTES) ?>" style="display:inline;">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <input type="hidden" name="name" value="<?= htmlspecialchars($s->name, ENT_QUOTES) ?>">
                <input type="hidden" name="slug" value="<?= htmlspecialchars($s->slug, ENT_QUOTES) ?>">
                <input type="hidden" name="sort_order" value="<?= (int) $s->sortOrder ?>">
                <input type="hidden" name="color" value="<?= htmlspecialchars($s->color ?? "", ENT_QUOTES) ?>">
                <input type="hidden" name="is_default" value="0">
                <input type="hidden" name="is_closed_won" value="<?= $s->isClosedWon ? "1" : "0" ?>">
                <input type="hidden" name="is_closed_lost" value="<?= $s->isClosedLost ? "1" : "0" ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-secondary">Update</button>
              </form>
              <form method="POST" action="<?= $base ?>/pipeline/stages/<?= htmlspecialchars($s->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this stage? Deals in this stage cannot be moved.');">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-danger">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <div style="margin-top: 1.5rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
    <h3 style="margin-top: 0; font-size: 1rem;">Add a new stage</h3>
    <form method="POST" action="<?= $base ?>/pipeline/stages">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <input type="text" name="name" placeholder="Stage name" required style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 180px;">
        <input type="text" name="slug" placeholder="slug" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 140px;">
        <input type="number" name="sort_order" value="0" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); width: 80px;">
        <label style="display: flex; align-items: center; gap: 0.375rem; font-size: 0.875rem;">
          <input type="checkbox" name="is_closed_won" value="1"> Closed - Won
        </label>
        <label style="display: flex; align-items: center; gap: 0.375rem; font-size: 0.875rem;">
          <input type="checkbox" name="is_closed_lost" value="1"> Closed - Lost
        </label>
        <button type="submit" class="vendre-btn vendre-btn-primary">Add stage</button>
      </div>
    </form>
    <form method="POST" action="<?= $base ?>/pipeline/seed" style="margin-top: 1rem; display: inline;">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <button type="submit" class="vendre-btn vendre-btn-secondary" onclick="return confirm('Seed the default 8 pipeline stages?');">Seed default stages</button>
    </form>
  </div>
</section>