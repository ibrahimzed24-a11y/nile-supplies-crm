<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Leads</h2>
    <a href="<?= $base ?>/leads/create" class="vendre-btn vendre-btn-primary">Add lead</a>
  </div>

  <form method="GET" action="<?= $base ?>/leads" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <input type="search" name="search" placeholder="Search leads..." value="<?= htmlspecialchars($search ?? '', ENT_QUOTES) ?>" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 240px;">
    <select name="status" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="">All statuses</option>
      <option value="new" <?= ($status ?? '') === "new" ? "selected" : "" ?>>New</option>
      <option value="researching" <?= ($status ?? '') === "researching" ? "selected" : "" ?>>Researching</option>
      <option value="contacted" <?= ($status ?? '') === "contacted" ? "selected" : "" ?>>Contacted</option>
      <option value="qualified" <?= ($status ?? '') === "qualified" ? "selected" : "" ?>>Qualified</option>
      <option value="unqualified" <?= ($status ?? '') === "unqualified" ? "selected" : "" ?>>Unqualified</option>
      <option value="converted" <?= ($status ?? '') === "converted" ? "selected" : "" ?>>Converted</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-secondary">Filter</button>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No leads found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Name</th><th>Status</th><th>Priority</th><th>Score</th><th>Email</th><th>Phone</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $l): ?>
          <tr>
            <td><a href="<?= $base ?>/leads/<?= htmlspecialchars($l->id, ENT_QUOTES) ?>"><?= htmlspecialchars($l->name, ENT_QUOTES) ?></a></td>
            <td><span class="vendre-badge vendre-badge-<?= htmlspecialchars($l->qualificationStatus, ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst($l->qualificationStatus), ENT_QUOTES) ?></span></td>
            <td><?= htmlspecialchars($l->leadPriority ?? '—', ENT_QUOTES) ?></td>
            <td><?= $l->leadScore !== null ? (int) $l->leadScore : '—' ?></td>
            <td><?= htmlspecialchars($l->email ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($l->phone ?? '', ENT_QUOTES) ?></td>
            <td>
              <a href="<?= $base ?>/leads/<?= htmlspecialchars($l->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-sm vendre-btn-secondary">Edit</a>
              <?php if (!$l->isConverted()): ?>
                <form method="POST" action="<?= $base ?>/leads/<?= htmlspecialchars($l->id, ENT_QUOTES) ?>/convert" style="display:inline;">
                  <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                  <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-primary">Convert to deal</button>
                </form>
              <?php endif; ?>
              <form method="POST" action="<?= $base ?>/leads/<?= htmlspecialchars($l->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this lead?');">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-danger">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <div style="margin-top: 1rem;">
    <h3 style="font-size: 1rem;">Leads by status</h3>
    <?php foreach ($by_status ?? [] as $s => $count): ?>
      <span class="vendre-badge vendre-badge-<?= htmlspecialchars($s, ENT_QUOTES) ?>" style="margin-right: 0.5rem;">
        <?= htmlspecialchars(ucfirst($s), ENT_QUOTES) ?>: <?= (int) $count ?>
      </span>
    <?php endforeach; ?>
  </div>
</section>