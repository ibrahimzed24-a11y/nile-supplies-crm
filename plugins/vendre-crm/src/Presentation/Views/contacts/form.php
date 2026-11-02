<section class="vendre-form">
  <h2><?= htmlspecialchars($page_title) ?></h2>
  <?php if (!empty($error)): ?>
    <div class="vendre-flash" style="background:#fdecea; color:var(--vendre-danger); border-color:var(--vendre-danger);"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>
  <form method="POST" action="<?= $mode === "create" ? $base."/contacts" : $base."/contacts/".htmlspecialchars($contact->id ?? "", ENT_QUOTES) ?>">
    <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
    <div class="vendre-field">
      <label>First name <span class="text-danger">*</span></label>
      <input type="text" name="first_name" value="<?= htmlspecialchars($data["first_name"] ?? ($contact->firstName ?? ""), ENT_QUOTES) ?>" required>
    </div>
    <div class="vendre-field">
      <label>Last name <span class="text-danger">*</span></label>
      <input type="text" name="last_name" value="<?= htmlspecialchars($data["last_name"] ?? ($contact->lastName ?? ""), ENT_QUOTES) ?>" required>
    </div>
    <div class="vendre-field">
      <label>Organization</label>
      <input type="text" name="organization_id" value="<?= htmlspecialchars($data["organization_id"] ?? ($contact->organizationId ?? ""), ENT_QUOTES) ?>">
      <span class="vendre-field-hint">Organization ID. Leave blank if none.</span>
    </div>
    <div class="vendre-field">
      <label>Job title</label>
      <input type="text" name="job_title" value="<?= htmlspecialchars($data["job_title"] ?? ($contact->jobTitle ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Email</label>
      <input type="email" name="email" value="<?= htmlspecialchars($data["email"] ?? ($contact->email ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Phone</label>
      <input type="tel" name="phone" value="<?= htmlspecialchars($data["phone"] ?? ($contact->phone ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>WhatsApp (stored contact info)</label>
      <input type="tel" name="whatsapp" value="<?= htmlspecialchars($data["whatsapp"] ?? ($contact->whatsapp ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Country</label>
      <input type="text" name="country" value="<?= htmlspecialchars($data["country"] ?? ($contact->country ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>LinkedIn URL</label>
      <input type="url" name="linkedin_url" value="<?= htmlspecialchars($data["linkedin_url"] ?? ($contact->linkedinUrl ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Notes</label>
      <textarea name="notes"><?= htmlspecialchars($data["notes"] ?? ($contact->notes ?? ""), ENT_QUOTES) ?></textarea>
    </div>
    <div class="vendre-field">
      <label>Tags (comma separated)</label>
      <input type="text" name="tags" value="<?= htmlspecialchars(is_array($data["tags"] ?? null) ? implode(", ", $data["tags"]) : ($contact->tags ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Owner (user ID)</label>
      <input type="text" name="owner_id" value="<?= htmlspecialchars($data["owner_id"] ?? ($contact->ownerId ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-actions">
      <button type="submit" class="vendre-btn vendre-btn-primary"><?= $mode === "create" ? "Create contact" : "Update contact" ?></button>
      <a href="<?= $base ?>/contacts" class="vendre-btn vendre-btn-secondary">Cancel</a>
    </div>
  </form>
</section>