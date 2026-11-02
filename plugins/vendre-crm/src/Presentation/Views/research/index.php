<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Research &amp; verification</h2>
  </div>

  <form method="GET" action="<?= $base ?>/research" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <select name="status" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="">All statuses</option>
      <option value="researched" <?= ($status ?? '') === "researched" ? "selected" : "" ?>>Researched</option>
      <option value="partially_verified" <?= ($status ?? '') === "partially_verified" ? "selected" : "" ?>>Partially verified</option>
      <option value="verified" <?= ($status ?? '') === "verified" ? "selected" : "" ?>>Verified</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-secondary">Filter</button>
  </form>

  <?php if (!empty($due)): ?>
    <div style="background: #fff7e6; border: 1px solid var(--vendre-warning); border-radius: 0.5rem; padding: 0.75rem; margin-bottom: 1rem;">
      <strong style="color: var(--vendre-warning);">Due for verification:</strong>
      <ul style="margin: 0.25rem 0 0 1rem; color: var(--vendre-warning);">
        <?php foreach ($due as $r): ?>
          <li><?= htmlspecialchars($r->source, ENT_QUOTES) ?> &mdash; verify by <?= htmlspecialchars($r->nextVerificationDate?->format("Y-m-d") ?? '', ENT_QUOTES) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No research records found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Source</th><th>Related</th><th>Date</th><th>Verification</th><th>Confidence</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= htmlspecialchars($r->source, ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($r->relatedType . ' #' . substr($r->relatedId, 0, 8), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($r->dateResearched?->format("Y-m-d") ?? '—', ENT_QUOTES) ?></td>
            <td><span class="vendre-badge vendre-badge-<?= htmlspecialchars(str_replace(" ", "_", $r->verificationStatus), ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst(str_replace("_", " ", $r->verificationStatus)), ENT_QUOTES) ?></span></td>
            <td><?= $r->confidenceLevel !== null ? (int) $r->confidenceLevel : '—' ?></td>
            <td>
              <form method="POST" action="<?= $base ?>/research/<?= htmlspecialchars($r->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this research record?');">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-danger">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
    <h3 style="margin-top: 0; font-size: 1rem;">Log research</h3>
    <p style="font-size: 0.875rem; color: var(--vendre-muted); margin-bottom: 0.75rem;">Record research sources and evidence. Never fabricate results.</p>
    <form method="POST" action="<?= $base ?>/research">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <input type="text" name="source" placeholder="Research source" required style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 200px;">
        <input type="url" name="reference_url" placeholder="Reference URL" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 200px;">
        <select name="verification_status" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 140px;">
          <option value="researched">Researched</option>
          <option value="partially_verified">Partially verified</option>
          <option value="verified">Verified</option>
        </select>
        <button type="submit" class="vendre-btn vendre-btn-primary">Log</button>
      </div>
    </form>
  </div>
</section>