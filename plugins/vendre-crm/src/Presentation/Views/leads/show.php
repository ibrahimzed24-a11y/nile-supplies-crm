<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;"><?= htmlspecialchars($lead->name, ENT_QUOTES) ?></h2>
    <div>
      <a href="<?= $base ?>/leads/<?= htmlspecialchars($lead->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-secondary">Edit</a>
      <form method="POST" action="<?= $base ?>/leads/<?= htmlspecialchars($lead->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this lead?');">
        <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
        <button type="submit" class="vendre-btn vendre-btn-danger">Delete</button>
      </form>
    </div>
  </div>

  <div class="vendre-grid-2">
    <div>
      <p><strong>Organization:</strong> <?= htmlspecialchars($lead->organizationId ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Contact:</strong> <?= htmlspecialchars($lead->contactId ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Industry:</strong> <?= htmlspecialchars($lead->industry ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Country:</strong> <?= htmlspecialchars($lead->country ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Status:</strong> <span class="vendre-badge vendre-badge-<?= htmlspecialchars($lead->qualificationStatus, ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst($lead->qualificationStatus), ENT_QUOTES) ?></span></p>
      <p><strong>Priority:</strong> <?= htmlspecialchars($lead->leadPriority ?? '—', ENT_QUOTES) ?></p>
    </div>
    <div>
      <p><strong>Website:</strong> <?= htmlspecialchars($lead->website ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Email:</strong> <?= htmlspecialchars($lead->email ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Phone:</strong> <?= htmlspecialchars($lead->phone ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Lead source:</strong> <?= htmlspecialchars($lead->leadSource ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Lead score:</strong> <?= $lead->leadScore !== null ? (int) $lead->leadScore : '—' ?></p>
      <p><strong>Verification:</strong> <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $lead->verificationStatus)), ENT_QUOTES) ?></p>
    </div>
  </div>

  <?php if ($lead->researchNotes): ?>
    <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Research notes</h3>
      <p><?= nl2br(htmlspecialchars($lead->researchNotes, ENT_QUOTES)) ?></p>
    </div>
  <?php endif; ?>

  <?php if ($lead->isConverted()): ?>
    <div style="margin-top: 1rem; background: var(--vendre-gold-soft); border: 1px solid var(--vendre-gold); border-radius: 0.75rem; padding: 1rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Converted</h3>
      <p>This lead has been converted to a deal. Lead history is preserved.</p>
    </div>
  <?php else: ?>
    <div style="margin-top: 1rem;">
      <form method="POST" action="<?= $base ?>/leads/<?= htmlspecialchars($lead->id, ENT_QUOTES) ?>/convert">
        <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
        <button type="submit" class="vendre-btn vendre-btn-primary">Convert to deal</button>
      </form>
    </div>
  <?php endif; ?>
</section>