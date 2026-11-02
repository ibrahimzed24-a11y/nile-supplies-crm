<section class="vendre-form">
  <h2><?= htmlspecialchars($page_title) ?></h2>
  <?php if (!empty($error)): ?>
    <div class="vendre-flash" style="background:#fdecea; color:var(--vendre-danger); border-color:var(--vendre-danger);"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>
  <form method="POST" action="<?= $mode === "create" ? $base."/leads" : $base."/leads/".htmlspecialchars($lead->id ?? "", ENT_QUOTES) ?>">
    <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
    <div class="vendre-field">
      <label>Lead name <span class="text-danger">*</span></label>
      <input type="text" name="name" value="<?= htmlspecialchars($data["name"] ?? ($lead->name ?? ""), ENT_QUOTES) ?>" required>
    </div>
    <div class="vendre-field">
      <label>Organization ID</label>
      <input type="text" name="organization_id" value="<?= htmlspecialchars($data["organization_id"] ?? ($lead->organizationId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Contact ID</label>
      <input type="text" name="contact_id" value="<?= htmlspecialchars($data["contact_id"] ?? ($lead->contactId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Industry</label>
      <input type="text" name="industry" value="<?= htmlspecialchars($data["industry"] ?? ($lead->industry ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Country</label>
      <input type="text" name="country" value="<?= htmlspecialchars($data["country"] ?? ($lead->country ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Website</label>
      <input type="url" name="website" value="<?= htmlspecialchars($data["website"] ?? ($lead->website ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Email</label>
      <input type="email" name="email" value="<?= htmlspecialchars($data["email"] ?? ($lead->email ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Phone</label>
      <input type="tel" name="phone" value="<?= htmlspecialchars($data["phone"] ?? ($lead->phone ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Lead source</label>
      <input type="text" name="lead_source" value="<?= htmlspecialchars($data["lead_source"] ?? ($lead->leadSource ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Qualification status</label>
      <select name="qualification_status">
        <option value="new" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "new" ? "selected" : "" ?>>New</option>
        <option value="researching" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "researching" ? "selected" : "" ?>>Researching</option>
        <option value="contacted" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "contacted" ? "selected" : "" ?>>Contacted</option>
        <option value="qualified" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "qualified" ? "selected" : "" ?>>Qualified</option>
        <option value="unqualified" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "unqualified" ? "selected" : "" ?>>Unqualified</option>
        <option value="converted" <?= ($data["qualification_status"] ?? ($lead->qualificationStatus ?? "new")) === "converted" ? "selected" : "" ?>>Converted</option>
      </select>
    </div>
    <div class="vendre-field">
      <label>Lead priority</label>
      <input type="text" name="lead_priority" value="<?= htmlspecialchars($data["lead_priority"] ?? ($lead->leadPriority ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Lead score (optional)</label>
      <input type="number" name="lead_score" value="<?= htmlspecialchars($data["lead_score"] ?? ($lead->leadScore ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Verification status</label>
      <select name="verification_status">
        <option value="unverified" <?= ($data["verification_status"] ?? ($lead->verificationStatus ?? "unverified")) === "unverified" ? "selected" : "" ?>>Unverified</option>
        <option value="partially_verified" <?= ($data["verification_status"] ?? ($lead->verificationStatus ?? "unverified")) === "partially_verified" ? "selected" : "" ?>>Partially verified</option>
        <option value="verified" <?= ($data["verification_status"] ?? ($lead->verificationStatus ?? "unverified")) === "verified" ? "selected" : "" ?>>Verified</option>
      </select>
    </div>
    <div class="vendre-field">
      <label>Research notes</label>
      <textarea name="research_notes"><?= htmlspecialchars($data["research_notes"] ?? ($lead->researchNotes ?? ""), ENT_QUOTES) ?></textarea>
    </div>
    <div class="vendre-field">
      <label>Evidence references (comma separated)</label>
      <input type="text" name="evidence_references" value="<?= htmlspecialchars(is_array($data["evidence_references"] ?? null) ? implode(", ", $data["evidence_references"]) : ($lead->evidenceReferences ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Next action</label>
      <input type="text" name="next_action" value="<?= htmlspecialchars($data["next_action"] ?? ($lead->nextAction ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Owner (user ID)</label>
      <input type="text" name="owner_id" value="<?= htmlspecialchars($data["owner_id"] ?? ($lead->ownerId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-actions">
      <button type="submit" class="vendre-btn vendre-btn-primary"><?= $mode === "create" ? "Create lead" : "Update lead" ?></button>
      <a href="<?= $base ?>/leads" class="vendre-btn vendre-btn-secondary">Cancel</a>
    </div>
  </form>
</section>