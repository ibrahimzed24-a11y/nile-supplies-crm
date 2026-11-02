<section class="vendre-form">
  <h2><?= htmlspecialchars($page_title) ?></h2>
  <?php if (!empty($error)): ?>
    <div class="vendre-flash" style="background:#fdecea; color:var(--vendre-danger); border-color:var(--vendre-danger);"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>
  <form method="POST" action="<?= $mode === "create" ? $base."/deals" : $base."/deals/".htmlspecialchars($deal->id ?? "", ENT_QUOTES) ?>">
    <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
    <div class="vendre-field">
      <label>Pipeline stage <span class="text-danger">*</span></label>
      <select name="pipeline_stage_id" required>
        <?php foreach ($stages ?? [] as $s): ?>
          <option value="<?= htmlspecialchars($s->id, ENT_QUOTES) ?>" <?= ($data["pipeline_stage_id"] ?? ($deal->pipelineStageId ?? "")) === $s->id ? "selected" : "" ?>><?= htmlspecialchars($s->name, ENT_QUOTES) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="vendre-field">
      <label>Deal name <span class="text-danger">*</span></label>
      <input type="text" name="name" value="<?= htmlspecialchars($data["name"] ?? ($deal->name ?? ""), ENT_QUOTES) ?>" required>
    </div>
    <div class="vendre-field">
      <label>Organization ID</label>
      <input type="text" name="organization_id" value="<?= htmlspecialchars($data["organization_id"] ?? ($deal->organizationId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Contact ID</label>
      <input type="text" name="contact_id" value="<?= htmlspecialchars($data["contact_id"] ?? ($deal->contactId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Lead ID</label>
      <input type="text" name="lead_id" value="<?= htmlspecialchars($data["lead_id"] ?? ($deal->leadId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Value</label>
      <input type="number" step="0.01" name="value" value="<?= htmlspecialchars($data["value"] ?? ($deal->value ?? 0), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Currency</label>
      <input type="text" name="currency" value="<?= htmlspecialchars($data["currency"] ?? ($deal->currency ?? "USD"), ENT_QUOTES) ?>" maxlength="3">
    </div>
    <div class="vendre-field">
      <label>Expected close date</label>
      <input type="date" name="expected_close_date" value="<?= htmlspecialchars($data["expected_close_date"] ?? ($deal->expectedCloseDate?->format("Y-m-d") ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Probability (0-100)</label>
      <input type="number" min="0" max="100" name="probability" value="<?= htmlspecialchars($data["probability"] ?? ($deal->probability ?? 0), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Lost reason</label>
      <input type="text" name="lost_reason" value="<?= htmlspecialchars($data["lost_reason"] ?? ($deal->lostReason ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Next follow-up</label>
      <input type="datetime-local" name="next_follow_up" value="<?= htmlspecialchars($data["next_follow_up"] ?? ($deal->nextFollowUp?->format("Y-m-d\H:i") ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Notes</label>
      <textarea name="notes"><?= htmlspecialchars($data["notes"] ?? ($deal->notes ?? ""), ENT_QUOTES) ?></textarea>
    </div>
    <div class="vendre-field">
      <label>Owner (user ID)</label>
      <input type="text" name="owner_id" value="<?= htmlspecialchars($data["owner_id"] ?? ($deal->ownerId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-actions">
      <button type="submit" class="vendre-btn vendre-btn-primary"><?= $mode === "create" ? "Create deal" : "Update deal" ?></button>
      <a href="<?= $base ?>/deals" class="vendre-btn vendre-btn-secondary">Cancel</a>
    </div>
  </form>
</section>