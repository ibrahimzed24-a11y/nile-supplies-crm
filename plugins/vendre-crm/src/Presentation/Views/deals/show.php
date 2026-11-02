<section>
  <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
    <h2 style="margin: 0;"><?= htmlspecialchars($deal->name, ENT_QUOTES) ?></h2>
    <div>
      <a href="<?= $base ?>/deals/<?= htmlspecialchars($deal->id, ENT_QUOTES) ?>/edit" class="vendre-btn vendre-btn-secondary">Edit</a>
      <form method="POST" action="<?= $base ?>/deals/<?= htmlspecialchars($deal->id, ENT_QUOTES) ?>/delete" style="display:inline;" onsubmit="return confirm('Delete this deal?');">
        <input type="hidden" name="<?= $csrf_token_name ?>" value="<?= $csrf_token ?>">
        <button type="submit" class="vendre-btn vendre-btn-danger">Delete</button>
      </form>
    </div>
  </div>

  <div class="vendre-grid-2">
    <div>
      <p><strong>Stage:</strong> <?= htmlspecialchars($deal->pipelineStageId, ENT_QUOTES) ?></p>
      <p><strong>Organization:</strong> <?= htmlspecialchars($deal->organizationId ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Contact:</strong> <?= htmlspecialchars($deal->contactId ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Lead:</strong> <?= htmlspecialchars($deal->leadId ?? '—', ENT_QUOTES) ?></p>
    </div>
    <div>
      <p><strong>Value:</strong> <?= number_format((float) $deal->value, 2) ?> <?= htmlspecialchars($deal->currency, ENT_QUOTES) ?></p>
      <p><strong>Probability:</strong> <?= (int) $deal->probability ?>%</p>
      <p><strong>Expected close:</strong> <?= htmlspecialchars($deal->expectedCloseDate?->format("Y-m-d") ?? '—', ENT_QUOTES) ?></p>
      <p><strong>Next follow-up:</strong> <?= htmlspecialchars($deal->nextFollowUp?->format("Y-m-d H:i") ?? '—', ENT_QUOTES) ?></p>
    </div>
  </div>

  <?php if ($deal->lostReason): ?>
    <p><strong>Lost reason:</strong> <?= htmlspecialchars($deal->lostReason, ENT_QUOTES) ?></p>
  <?php endif; ?>

  <?php if ($deal->notes): ?>
    <div style="margin-top: 1rem; background: var(--vendre-surface); border: 1px solid var(--vendre-line); border-radius: 0.75rem; padding: 1rem;">
      <h3 style="margin-top: 0; font-size: 1rem;">Notes</h3>
      <p><?= nl2br(htmlspecialchars($deal->notes, ENT_QUOTES)) ?></p>
    </div>
  <?php endif; ?>
</section>