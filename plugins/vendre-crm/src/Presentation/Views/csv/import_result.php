<section>
  <h2>Import Result</h2>
  <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1.5rem; max-width: 500px;">
    <p><strong>Imported:</strong> <?= (int) ($result["imported"] ?? 0) ?></p>
    <p><strong>Failed:</strong> <?= (int) ($result["failed"] ?? 0) ?></p>
    <?php if (!empty($result["errors"])): ?>
      <h3 style="font-size: 1rem; color: var(--vendre-danger);">Errors:</h3>
      <ul style="color: var(--vendre-danger); font-size: 0.875rem;">
        <?php foreach ($result["errors"] as $err): ?>
          <li>Row <?= htmlspecialchars($err["row"], ENT_QUOTES) ?>: <?= htmlspecialchars($err["error"], ENT_QUOTES) ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
  <a href="<?= $base ?>/csv/import" class="vendre-btn vendre-btn-secondary">Import another file</a>
</section>