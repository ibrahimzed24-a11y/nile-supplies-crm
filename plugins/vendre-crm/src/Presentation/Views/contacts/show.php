<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;"><?= htmlspecialchars($contact->fullName(), ENT_QUOTES) ?></h2>
    <div>
      <a href="<?= $base ?>/contacts/<?= htmlspecialchars($contact->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-secondary">Edit</a>
      <form method="POST" action="<?= $base ?>/contacts/<?= htmlspecialchars($contact->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this contact?');">
        <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
        <button type="submit" class="vendre-btn vendre-btn-danger">Delete</button>
      </form>
    </div>
  </div>

  <div class="vendre-grid-2">
    <div>
      <p><strong>Job title:</strong> <?= htmlspecialchars($contact->jobTitle ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Organization:</strong> <?= htmlspecialchars($contact->organizationId ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Country:</strong> <?= htmlspecialchars($contact->country ?? '—', ENT_QUOTES) ?></p>
    </div>
    <div>
      <p><strong>Email:</strong> <?= htmlspecialchars($contact->email ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Phone:</strong> <?= htmlspecialchars($contact->phone ?? '—', ENT_QUOTES) ?></p>
      <p><strong>WhatsApp:</strong> <?= htmlspecialchars($contact->whatsapp ?? '—', ENT_QUOTES) ?></p>
      <p><strong>LinkedIn:</strong> <?= htmlspecialchars($contact->linkedinUrl ?? '—', ENT_QUOTES) ?></p>
    </div>
  </div>

  <?php if ($contact->notes !== null && $contact->notes !== ''): ?>
    <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Notes</h3>
      <p><?= nl2br(htmlspecialchars($contact->notes, ENT_QUOTES)) ?></p>
    </div>
  <?php endif; ?>
</section>