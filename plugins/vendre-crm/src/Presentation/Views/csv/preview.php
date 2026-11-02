<section class="vendre-form">
  <h2>CSV Import Preview</h2>
  <p>Entity: <strong><?= htmlspecialchars($entity_type, ENT_QUOTES) ?></strong> &mdash; <?= count($rows) ?> row(s) parsed.</p>

  <?php if (!empty($validation["errors"])): ?>
    <div style="background: #fdecea; border: 1px solid var(--vendre-danger); border-radius: 0.5rem; padding: 1rem; margin-bottom: 1rem;">
      <strong style="color: var(--vendre-danger);">Validation errors (fix these before importing):</strong>
      <ul style="margin: 0.25rem 0 0 1rem; color: var(--vendre-danger);">
        <?php foreach ($validation["errors"] as $err): ?>
          <li>Row <?= htmlspecialchars($err["row"], ENT_QUOTES) ?>: <?= htmlspecialchars(implode("; ", $err["errors"]), ENT_QUOTES) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if (!empty($validation["duplicates"])): ?>
    <div style="background: #fff7e6; border: 1px solid var(--vendre-warning); border-radius: 0.5rem; padding: 1rem; margin-bottom: 1rem;">
      <strong style="color: var(--vendre-warning);">Duplicate warnings (review before import):</strong>
      <ul style="margin: 0.25rem 0 0 1rem; color: var(--vendre-warning);">
        <?php foreach ($validation["duplicates"] as $dup): ?>
          <li>Row <?= htmlspecialchars($dup["row"], ENT_QUOTES) ?>: <?= htmlspecialchars($dup["entity"], ENT_QUOTES) ?> <?= htmlspecialchars($dup["field"], ENT_QUOTES) ?> "<?= htmlspecialchars($dup["value"], ENT_QUOTES) ?>" already exists (ID <?= htmlspecialchars($dup["matched_id"], ENT_QUOTES) ?>).</li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <table class="vendre-table" style="margin-bottom: 1rem;">
    <thead>
      <tr>
        <?php foreach ($headers as $h): ?>
          <th><?= htmlspecialchars($h, ENT_QUOTES) ?></th>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $row): ?>
        <tr>
          <?php foreach ($headers as $h): ?>
            <td style="font-size: 0.85rem;"><?= htmlspecialchars((string) ($row[$h] ?? ''), ENT_QUOTES) ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <?php if (empty($validation["errors"]) && !empty($validation["rows"])): ?>
    <form method="POST" action="<?= $base ?>/csv/import">
      <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
      <input type="hidden" name="entity_type" value="<?= htmlspecialchars($entity_type, ENT_QUOTES) ?>">
      <input type="hidden" name="confirm" value="1">
      <button type="submit" class="vendre-btn vendre-btn-primary" onclick="return confirm('Import <?= count($validation["rows"]) ?> row(s)? This writes data to the database.');">Confirm import</button>
      <a href="<?= $base ?>/csv/import" class="vendre-btn vendre-btn-secondary">Start over</a>
    </form>
  <?php endif; ?>
</section>