<section>
  <h2 style="margin: 0 0 1rem 0;">Duplicate matches for review</h2>
  <p style="font-size: 0.875rem; color: var(--vendre-muted);">Matches are detected on email, phone, organization name, website domain, and contact name. Review manually &mdash; nothing is merged automatically.</p>

  <?php if (empty($pending)): ?>
    <div class="vendre-empty">No pending duplicate matches.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Entity</th><th>Entity ID</th><th>Matched with</th><th>Match field</th><th>Match value</th><th>Status</th><th>Action</th></tr>
      </thead>
      <tbody>
        <?php foreach ($pending as $d): ?>
          <tr>
            <td><?= htmlspecialchars($d->entityType, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars(substr($d->entityId, 0, 8), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($d->matchedType . ' #' . substr($d->matchedId, 0, 8), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($d->matchField, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($d->matchValue, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($d->status, ENT_QUOTES) ?></td>
            <td>
              <form method="POST" action="<?= $base ?>/duplicates/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>/resolve" style="display:inline;">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <input type="hidden" name="status" value="reviewed">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-secondary" data-resolve-dup data-dup-id="<?= htmlspecialchars($d->id, ENT_QUOTES) ?>" data-status="reviewed">Reviewed</button>
              </form>
              <form method="POST" action="<?= $base ?>/duplicates/<?= htmlspecialchars($d->id, ENT_QUOTES) ?>/resolve" style="display:inline;">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <input type="hidden" name="status" value="dismissed">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-secondary" data-resolve-dup data-dup-id="<?= htmlspecialchars($d->id, ENT_QUOTES) ?>" data-status="dismissed">Dismiss</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>