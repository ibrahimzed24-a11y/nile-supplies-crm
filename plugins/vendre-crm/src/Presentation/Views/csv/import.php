<section class="vendre-form">
  <h2>CSV Import</h2>
  <p style="font-size: 0.875rem; color: var(--vendre-muted);">Upload a CSV file. Column headers are mapped automatically by name. Values are validated and duplicates are flagged before import. Nothing is imported until you confirm.</p>
  <p style="font-size: 0.875rem; color: var(--vendre-muted);"><strong>Security:</strong> CSV formula injection is blocked &mdash; cells beginning with =, +, -, @, or tab are sanitized.</p>

  <form method="POST" action="<?= $base ?>/csv/import" enctype="multipart/form-data">
    <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
    <div class="vendre-field">
      <label>Entity type</label>
      <select name="entity_type">
        <option value="organization">Organization</option>
        <option value="contact">Contact</option>
        <option value="lead">Lead</option>
        <option value="deal">Deal</option>
      </select>
    </div>
    <div class="vendre-field">
      <label>CSV file <span class="text-danger">*</span></label>
      <input type="file" name="csv_file" accept=".csv" required>
    </div>
    <div class="vendre-actions">
      <button type="submit" class="vendre-btn vendre-btn-primary">Parse and preview</button>
    </div>
  </form>
</section>