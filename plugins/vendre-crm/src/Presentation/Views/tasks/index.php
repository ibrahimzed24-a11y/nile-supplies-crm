<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;">Tasks &amp; follow-ups</h2>
  </div>

  <form method="GET" action="<?= $base ?>/tasks" style="margin-bottom: 1rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <select name="filter" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="all" <?= ($filter ?? '') === "all" ? "selected" : "" ?>>All tasks</option>
      <option value="today" <?= ($filter ?? '') === "today" ? "selected" : "" ?>>Due today</option>
      <option value="overdue" <?= ($filter ?? '') === "overdue" ? "selected" : "" ?>>Overdue</option>
      <option value="completed" <?= ($filter ?? '') === "completed" ? "selected" : "" ?>>Completed</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-secondary">Filter</button>
  </form>

  <?php if (empty($rows)): ?>
    <div class="vendre-empty">No tasks found.</div>
  <?php else: ?>
    <table class="vendre-table">
      <thead>
        <tr><th>Title</th><th>Priority</th><th>Status</th><th>Due date</th><th>Related</th><th>Owner</th><th>Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $t): ?>
          <tr>
            <td><?= htmlspecialchars($t->title, ENT_QUOTES) ?></td>
            <td><span class="vendre-badge vendre-badge-<?= htmlspecialchars($t->priority, ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst($t->priority), ENT_QUOTES) ?></span></td>
            <td><span class="vendre-badge vendre-badge-<?= htmlspecialchars($t->status, ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst($t->status), ENT_QUOTES) ?></span></td>
            <td><?= htmlspecialchars($t->dueDate?->format("Y-m-d") ?? '—', ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($t->relatedType . ' #' . substr($t->relatedId, 0, 8), ENT_QUOTES) ?></td>
            <td><?= htmlspecialchars($t->ownerId ?? '—', ENT_QUOTES) ?></td>
            <td>
              <form method="POST" action="<?= $base ?>/tasks/<?= htmlspecialchars($t->id, ENT_QUOTES) ?>" style="display:inline;">
                <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                <input type="hidden" name="status" value="<?= $t->status === "completed" ? "pending" : "completed" ?>">
                <button type="submit" class="vendre-btn vendre-btn-sm" data-task-toggle data-task-id="<?= htmlspecialchars($t->id, ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($t->status, ENT_QUOTES) ?>">
                  <?= $t->status === "completed" ? "Reopen" : "Complete" ?>
                </button>
              </form>
              <form method="POST" action="<?= $base ?>/tasks/<?= htmlspecialchars($t->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this task?');">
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
    <h3 style="margin-top: 0; font-size: 1rem;">Create task</h3>
    <form method="POST" action="<?= $base ?>/tasks">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <input type="text" name="title" placeholder="Task title" required style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 220px;">
        <input type="date" name="due_date" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 140px;">
        <select name="priority" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 110px;">
          <option value="medium">Medium</option>
          <option value="high">High</option>
          <option value="urgent">Urgent</option>
          <option value="low">Low</option>
        </select>
        <button type="submit" class="vendre-btn vendre-btn-primary">Create</button>
      </div>
    </form>
  </div>
</section>