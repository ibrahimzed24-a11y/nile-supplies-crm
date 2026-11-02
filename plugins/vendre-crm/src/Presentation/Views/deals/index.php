<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <div>
      <h2 style="margin: 0;">Deals</h2>
      <div style="font-size: 0.875rem; color: var(--vendre-muted);">Pipeline value: <strong><?= number_format((float) ($pipeline_value ?? 0), 2) ?></strong></div>
    </div>
    <a href="<?= $base ?>/deals/create" class="vendre-btn vendre-btn-primary">Add deal</a>
  </div>

  <form method="GET" action="<?= $base ?>/deals" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <select name="stage" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="">All stages</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-secondary">Filter</button>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No deals found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Name</th><th>Stage</th><th>Value</th><th>Currency</th><th>Probability</th><th>Expected close</th><th>Owner</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $d): ?>
          <tr>
            <td><a href="<?= $base ?>/deals/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>"><?= htmlspecialchars($d->name, ENT_QUOTES) ?></a></td>
            <td><?= htmlspecialchars($d->pipelineStageId, ENT_QUOTES) ?></td>
            <td><?= number_format((float) $d->value, 2) ?></td>
            <td><?= htmlspecialchars($d->currency, ENT_QUOTES) ?></td>
            <td><?= (int) $d->probability ?>%</td>
            <td><?= htmlspecialchars($d->expectedCloseDate?->format("Y-m-d") ?? '—', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($d->ownerId ?? '—', ENT_QUOTES) ?></td>
            <td>
              <a href="<?= $base ?>/deals/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-sm vendre-btn-secondary">Edit</a>
              <form method="POST" action="<?= $base ?>/deals/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this deal?');">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-danger">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>