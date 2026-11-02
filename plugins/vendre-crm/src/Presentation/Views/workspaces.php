<section class="vendre-form">
  <h2>Select a workspace</h2>
  <?php if (empty($workspaces)): ?>
    <div class="vendre-empty">No workspaces available. Please contact an administrator.</div>
  <?php else: ?>
    <div class="vendre-table">
      <table>
        <thead><tr><th>Workspace</th><th>Code</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($workspaces as $ws): ?>
            <tr>
              <td><?= htmlspecialchars($ws['name'], ENT_QUOTES) ?></td>
              <td><?= htmlspecialchars($ws['code'], ENT_QUOTES) ?></td>
              <td>
                <form method="POST" action="<?= $base ?>/workspaces/switch" style="display:inline;">
                  <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
                  <input type="hidden" name="workspace_id" value="<?= htmlspecialchars($ws['id'], ENT_QUOTES) ?>">
                  <button type="submit" class="vendre-btn vendre-btn-sm vendre-btn-primary">Switch</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <div class="vendre-actions" style="margin-top: 1rem;">
    <a href="<?= $base ?>/logout" class="vendre-btn vendre-btn-secondary">Back to sign in</a>
  </div>
</section>