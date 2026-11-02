<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Contacts</h2>
    <a href="<?= $base ?>/contacts/create" class="vendre-btn vendre-btn-primary">Add contact</a>
  </div>

  <form method="GET" action="<?= $base ?>/contacts" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <input type="search" name="search" placeholder="Search contacts..." value="<?= htmlspecialchars($search ?? '', ENT_QUOTES) ?>" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 260px;">
    <button type="submit" class="vendre-btn vendre-btn-secondary">Search</button>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No contacts found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Name</th><th>Job title</th><th>Organization</th><th>Email</th><th>Phone</th><th>WhatsApp</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $c): ?>
          <tr>
            <td><a href="<?= $base ?>/contacts/<?= htmlspecialchars($c->id, ENT_QUOTES) ?>"><?= htmlspecialchars($c->fullName(), ENT_QUOTES) ?></a></td>
            <td><?= htmlspecialchars($c->jobTitle ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($c->organizationId ?? '—', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($c->email ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($c->phone ?? '', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($c->whatsapp ?? '', ENT_QUOTES) ?></td>
            <td>
              <a href="<?= $base ?>/contacts/<?= htmlspecialchars($c->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-sm vendre-btn-secondary">Edit</a>
              <form method="POST" action="<?= $base ?>/contacts/<?= htmlspecialchars($c->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this contact?');">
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