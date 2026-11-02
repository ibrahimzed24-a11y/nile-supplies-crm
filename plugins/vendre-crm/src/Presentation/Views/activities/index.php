<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Activities</h2>
  </div>

  <form method="GET" action="<?= $base ?>/activities" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <select name="type" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="">All types</option>
      <option value="call" <?= ($type ?? '') === "call" ? "selected" : "" ?>>Call</option>
      <option value="meeting" <?= ($type ?? '') === "meeting" ? "selected" : "" ?>>Meeting</option>
      <option value="followup" <?= ($type ?? '') === "followup" ? "selected" : "" ?>>Follow-up</option>
      <option value="email" <?= ($type ?? '') === "email" ? "selected" : "" ?>>Email</option>
      <option value="note" <?= ($type ?? '') === "note" ? "selected" : "" ?>>Note</option>
      <option value="other" <?= ($type ?? '') === "other" ? "selected" : "" ?>>Other</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-secondary">Filter</button>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No activities found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Type</th><th>Related</th><th>Date/time</th><th>Outcome</th><th>Owner</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $a): ?>
          <tr>
            <td><?= htmlspecialchars($a->activityType, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($a->relatedType . ' #' . substr($a->relatedId, 0, 8), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($a->dateTime, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($a->outcome ?? '—', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($a->ownerId ?? '—', ENT_QUOTES) ?></td>
            <td>
              <form method="POST" action="<?= $base ?>/activities/<?= htmlspecialchars($a->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this activity?');">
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