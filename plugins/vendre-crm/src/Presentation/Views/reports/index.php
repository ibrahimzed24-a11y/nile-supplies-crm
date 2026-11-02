<section>
  <h2 style="margin: 0 0 1rem 0;">Reports</h2>
  <p style="font-size: 0.875rem; color: var(--vendre-muted);">All calculations are documented and scoped to the current workspace.</p>

  <form method="GET" action="<?= $base ?>/reports" style="margin-bottom: 1.5rem; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
    <select name="report" style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line);">
      <option value="leads" <?= ($report ?? '') === "leads" ? "selected" : "" ?>>Lead generation</option>
      <option value="qualification" <?= ($report ?? '') === "qualification" ? "selected" : "" ?>>Lead qualification</option>
      <option value="deals" <?= ($report ?? '') === "deals" ? "selected" : "" ?>>Deals</option>
      <option value="conversion" <?= ($report ?? '') === "conversion" ? "selected" : "" ?>>Conversion rates</option>
      <option value="followup" <?= ($report ?? '') === "followup" ? "selected" : "" ?>>Follow-up completion</option>
      <option value="performance" <?= ($report ?? '') === "performance" ? "selected" : "" ?>>Sales performance</option>
    </select>
    <button type="submit" class="vendre-btn vendre-btn-primary">View report</button>
  </form>

  <?php if ($data): ?>
    <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1.5rem;">
      <h3 style="margin-top: 0; font-size: 1.125rem;"><?= htmlspecialchars(ucfirst(str_replace("_", " ", $report)), ENT_QUOTES) ?></h3>
      <p style="font-size: 0.8125rem; color: var(--vendre-muted);"><strong>Formula:</strong> <?= htmlspecialchars($data["formula"] ?? '', ENT_QUOTES) ?></p>
      <table class="vendre-table" style="margin-top: 1rem;">
        <tbody>
          <?php foreach ($data as $key => $value): ?>
            <?php if ($key === "formula") continue; ?>
            <tr>
              <td><?= htmlspecialchars(ucfirst(str_replace("_", " ", $key)), ENT_QUOTES) ?></td>
              <td style="text-align:right;">
                <?php if (is_array($value)): ?>
                  <?php foreach ($value as $k => $v): ?>
                    <div><?= htmlspecialchars(ucfirst(str_replace("_", " ", $k)), ENT_QUOTES) ?>: <strong><?= is_float($v) ? number_format($v, 2) : $v ?></strong></div>
                  <?php endforeach; ?>
                <?php else: ?>
                  <?= is_float($value) ? number_format($value, 2) : htmlspecialchars((string) $value, ENT_QUOTES) ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>