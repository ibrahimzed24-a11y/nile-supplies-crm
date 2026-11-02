<section class="vendre-form" style="margin: 2rem auto;">
  <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 2rem; max-width: 400px; margin: 0 auto; box-shadow: var(--vendre-shadow);">
    <h2 style="margin-top: 0; font-size: 1.5rem;">Sign in to VENDRE</h2>
    <?php if (!empty($errors)): ?>
      <div class="vendre-flash" style="background: #fdecea; color: var(--vendre-danger); border-color: var(--vendre-danger);">
        <?php foreach ((array) $errors as $err): ?>
          <div><?= htmlspecialchars($err, ENT_QUOTES) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <form method="POST" action="<?= $base ?>/login">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <div class="vendre-field">
        <label>Email</label>
        <input type="email" name="email" value="<?= htmlspecialchars($email ?? '', ENT_QUOTES) ?>" required>
      </div>
      <div class="vendre-field">
        <label>Password</label>
        <input type="password" name="password" required>
      </div>
      <div class="vendre-actions">
        <button type="submit" class="vendre-btn vendre-btn-primary">Sign in</button>
      </div>
    </form>
  </div>
</section>