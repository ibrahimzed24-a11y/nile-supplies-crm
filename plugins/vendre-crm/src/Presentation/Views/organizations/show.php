<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;"><?= htmlspecialchars($org->name, ENT_QUOTES) ?></h2>
    <div>
      <a href="<?= $base ?>/organizations/<?= htmlspecialchars($org->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-secondary">Edit</a>
      <form method="POST" action="<?= $base ?>/organizations/<?= htmlspecialchars($org->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this organization? This cannot be undone.');">
        <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
        <button type="submit" class="vendre-btn vendre-btn-danger">Delete</button>
      </form>
    </div>
  </div>

  <div class="vendre-grid-2">
    <div>
      <p><strong>Website:</strong> <?= htmlspecialchars($org->website ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Industry:</strong> <?= htmlspecialchars($org->industry ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Country:</strong> <?= htmlspecialchars($org->country ?? '—', ENT_QUOTES) ?></p>
      <p><strong>City:</strong> <?= htmlspecialchars($org->city ?? '—', ENT_QUOTES) ?></p>
    </div>
    <div>
      <p><strong>Address:</strong> <?= htmlspecialchars($org->address ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Business email:</strong> <?= htmlspecialchars($org->businessEmail ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Phone:</strong> <?= htmlspecialchars($org->phone ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Company size:</strong> <?= htmlspecialchars($org->companySize ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Lead source:</strong> <?= htmlspecialchars($org->leadSource ?? '—', ENT_QUOTES) ?></p>
    </div>
  </div>

  <?php if ($org->notes !== null && $org->notes !== ''): ?>
    <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Notes</h3>
      <p><?= nl2br(htmlspecialchars($org->notes, ENT_QUOTES)) ?></p>
    </div>
  <?php endif; ?>

  <div style="margin-top: 1rem;">
    <h3 style="font-size: 1rem;">Contacts at this organization</h3>
    <a href="<?= $base ?>/contacts/create?organization=<?= htmlspecialchars($org->id, ENT_QUOTES) ?>" class="vendre-btn vendre-btn-sm vendre-btn-primary">Add contact</a>
    <div class="vendre-empty" style="margin-top: 0.5rem;">Add contacts from the Contacts page.</div>
  </div>
</section>