<section>
  <div class="vendre-metrics">
    <div class="vendre-metric">
      <div class="vendre-metric-label">Total Leads</div>
      <div class="vendre-metric-value"><?= (int) ($metrics["total_leads"] ?? 0) ?></div>
    </div>
    <div class="vendre-metric">
      <div class="vendre-metric-label">Total Deals</div>
      <div class="vendre-metric-value"><?= (int) ($metrics["total_deals"] ?? 0) ?></div>
    </div>
    <div class="vendre-metric">
      <div class="vendre-metric-label">Pipeline Value</div>
      <div class="vendre-metric-value"><?= number_format((float) ($metrics["total_pipeline_value"] ?? 0), 2) ?></div>
    </div>
    <div class="vendre-metric">
      <div class="vendre-metric-label">Conversion Rate</div>
      <div class="vendre-metric-value"><?= (float) ($metrics["conversion_rate"] ?? 0) ?>%</div>
    </div>
  </div>

  <div class="vendre-grid-2">
    <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem 1.25rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Leads by status</h3>
      <table class="vendre-table" style="margin-bottom: 0;">
        <tbody>
          <?php foreach (["new" => "New", "researching" => "Researching", "contacted" => "Contacted", "qualified" => "Qualified", "unqualified" => "Unqualified", "converted" => "Converted"] as $key => $label): ?>
            <tr>
              <td><?= htmlspecialchars($label) ?></td>
              <td style="text-align:right;"><?= (int) (($metrics["leads_by_status"][$key] ?? 0)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem 1.25rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Deals</h3>
      <table class="vendre-table" style="margin-bottom: 0;">
        <tbody>
          <tr><td>Open deals</td><td style="text-align:right;"><?= (int) ($metrics["open_deals"] ?? 0) ?></td></tr>
          <tr><td>Won deals</td><td style="text-align:right;"><?= (int) ($metrics["won_deals"] ?? 0) ?></td></tr>
          <tr><td>Lost deals</td><td style="text-align:right;"><?= (int) ($metrics["lost_deals"] ?? 0) ?></td></tr>
          <tr><td>Won rate</td><td style="text-align:right;"><?= (float) ($metrics["won_rate"] ?? 0) ?>%</td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="vendre-grid-2" style="margin-top: 1rem;">
    <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem 1.25rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Tasks due today</h3>
      <div class="vendre-badge <?= count($today_tasks) ? "vendre-badge-overdue" : "vendre-badge-completed" ?>">
        <?= count($today_tasks) ?>
      </div>
      <?php foreach ($today_tasks as $t): ?>
        <div style="font-size: 0.875rem; margin-top: 0.375rem;">• <?= htmlspecialchars($t->title ?? '', ENT_QUOTES) ?></div>
      <?php endforeach; ?>
      <?php if (count($today_tasks) === 0): ?><div style="font-size: 0.875rem; color: var(--vendre-muted); margin-top: 0.375rem;">None due today.</div><?php endif; ?>
    </div>

    <div style="background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem 1.25rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Overdue tasks</h3>
      <div class="vendre-badge vendre-badge-overdue"><?= count($overdue_tasks) ?></div>
      <?php foreach ($overdue_tasks as $t): ?>
        <div style="font-size: 0.875rem; margin-top: 0.375rem;">• <?= htmlspecialchars($t->title ?? '', ENT_QUOTES) ?></div>
      <?php endforeach; ?>
      <?php if (count($overdue_tasks) === 0): ?><div style="font-size: 0.875rem; color: var(--vendre-muted); margin-top: 0.375rem;">None overdue.</div><?php endif; ?>
    </div>
  </div>

  <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem 1.25rem;">
    <h3 style="margin-top: 0; font-size: 1rem;">Recent activities</h3>
    <?php if (empty($recent)): ?>
      <div class="vendre-empty">No recent activities.</div>
    <?php else: ?>
      <table class="vendre-table" style="margin-bottom: 0;">
        <thead><tr><th>Type</th><th>Related</th><th>Date</th><th>Owner</th></tr></thead>
        <tbody>
          <?php foreach ($recent as $a): ?>
            <tr>
              <td><?= htmlspecialchars($a->activityType ?? '', ENT_QUOTES) ?></td>
              <td><?= htmlspecialchars(($a->relatedType ?? '') . ' #' . substr($a->relatedId ?? '', 0, 8), ENT_QUOTES) ?></td>
              <td><?= htmlspecialchars($a->dateTime ?? '', ENT_QUOTES) ?></td>
              <td><?= htmlspecialchars($a->ownerId ?? '', ENT_QUOTES) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>