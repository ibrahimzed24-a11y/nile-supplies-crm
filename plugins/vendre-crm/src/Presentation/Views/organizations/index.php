<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Organizations</h2>
    <a href="<?= $base ?>/organizations/create" class="vendre-btn vendre-btn-primary">Add organization</a>
  </div>

  <form method="GET" action="<?= $base ?>/organizations" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <input type="search" name="search" placeholder="Search organizations..." value="<?= htmlspecialchars($search ?? '', ENT_QUOTES) ?>" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 260px;">
    <button type="submit" class="vendre-btn vendre-btn-secondary">Search</button>
    <?php if ($search !== ''): ?>
      <a href="<?= $base ?>/organizations" class="vendre-btn vendre-btn-secondary">Clear</a>
    <?php endif; ?>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No organizations found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr>
          <th>Name</th><th>Industry</th><th>Country / City</th><th>Email</th><th>Phone</th><th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $o): ?>
          <tr>
            <td><a href="<?= $base ?>/organizations/<?= htmlspecialchars($o->id, ENT_QUOTES) ?>"><?= htmlspecialchars($o->name, ENT_QUOTES) ?></a></td>
            <td><?= htmlspecialchars($o->industry ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars(($o->country ?? '') . ' / ' . ($o->city ?? ''), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($o->businessEmail ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($o->phone ?? '', ENT_QUOTES) ?></td>
            <td>
              <a href="<?= $base ?>/organizations/<?= htmlspecialchars($o->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-sm vendre-btn-secondary">Edit</a>
              <form method="POST" action="<?= $base ?>/organizations/<?= htmlspecialchars($o->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this organization?');">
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