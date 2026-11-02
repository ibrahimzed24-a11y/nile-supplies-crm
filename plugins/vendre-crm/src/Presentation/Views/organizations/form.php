<section class="vendre-form">
  <h2><?= htmlspecialchars($page_title) ?></h2>
  <?php if (!empty($error)): ?>
    <div class="vendre-flash" style="background:#fdecea; color:var(--vendre-danger); border-color:var(--vendre-danger);"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
  <?php endif; ?>
  <form method="POST" action="<?= $mode === "create" ? $base."/organizations" : $base."/organizations/".htmlspecialchars($org->id ?? "", ENT_QUOTES) ?>">
    <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
    <div class="vendre-field">
      <label>Organization name <span class="text-danger">*</span></label>
      <input type="text" name="name" value="<?= htmlspecialchars($data["name"] ?? ($org->name ?? ""), ENT_QUOTES) ?>" required>
    </div>
    <div class="vendre-field">
      <label>Website</label>
      <input type="url" name="website" value="<?= htmlspecialchars($data["website"] ?? ($org->website ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Industry</label>
      <input type="text" name="industry" value="<?= htmlspecialchars($data["industry"] ?? ($org->industry ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Country</label>
      <input type="text" name="country" value="<?= htmlspecialchars($data["country"] ?? ($org->country ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>City</label>
      <input type="text" name="city" value="<?= htmlspecialchars($data["city"] ?? ($org->city ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Address</label>
      <textarea name="address"><?= htmlspecialchars($data["address"] ?? ($org->address ?? ""), ENT_QUOTES) ?></textarea>
    </div>
    <div class="vendre-field">
      <label>Business email</label>
      <input type="email" name="business_email" value="<?= htmlspecialchars($data["business_email"] ?? ($org->businessEmail ?? ""), ENT_QUOTES) ?>">
      <span class="vendre-field-hint">Used for duplicate detection.</span>
    </div>
    <div class="vendre-field">
      <label>Phone</label>
      <input type="tel" name="phone" value="<?= htmlspecialchars($data["phone"] ?? ($org->phone ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Company size</label>
      <input type="text" name="company_size" value="<?= htmlspecialchars($data["company_size"] ?? ($org->companySize ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Lead source</label>
      <input type="text" name="lead_source" value="<?= htmlspecialchars($data["lead_source"] ?? ($org->leadSource ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-field">
      <label>Notes</label>
      <textarea name="notes"><?= htmlspecialchars($data["notes"] ?? ($org->notes ?? ""), ENT_QUOTES) ?></textarea>
    </div>
    <div class="vendre-field">
      <label>Tags (comma separated)</label>
      <input type="text" name="tags" value="<?= htmlspecialchars(is_array($data["tags"] ?? null) ? implode(", ", $data["tags"]) : ($org->tags ?? ""), ENT_QUOTES) ?>">
    </div>
    <div class="vendre-actions">
      <button type="submit" class="vendre-btn vendre-btn-primary"><?= $mode === "create" ? "Create organization" : "Update organization" ?></button>
      <a href="<?= $base ?>/organizations" class="vendre-btn vendre-btn-secondary">Cancel</a>
    </div>
  </form>
</section>