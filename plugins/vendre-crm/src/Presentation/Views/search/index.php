<section>
  <h2 style="margin: 0 0 1rem 0;">Global search</h2>
  <form method="GET" action="<?= $base ?>/search" style="margin-bottom: 1.5rem;">
    <input type="search" name="q" placeholder="Search organizations, contacts, leads, deals..." value="<?= htmlspecialchars($term, ENT_QUOTES) ?>" style="padding: 0.625rem 1rem; border-radius: 0.5rem; border: 1px solid var(--vendre-line); min-width: 340px; font-size: 1rem;">
    <button type="submit" class="vendre-btn vendre-btn-primary">Search</button>
  </form>

  <?php if ($term === ""): ?>
    <div class="vendre-empty">Enter a search term.</div>
  <?php else: ?>
    <?php $empty = true; ?>
    <?php foreach ($results as $type => $items): ?>
      <?php if ($items !== []): $empty = false; ?>
        <h3 style="font-size: 1rem; margin-top: 1rem;"><?= htmlspecialchars(ucfirst($type), ENT_QUOTES) ?> (<?= count($items) ?>)</h3>
        <table class="vendre-table" style="margin-bottom: 1rem;">
          <thead><tr><th>Name</th><th>Detail</th></tr></thead>
          <tbody>
            <?php foreach ($items as $item): ?>
              <tr>
                <td><?= is_object($item) ? htmlspecialchars(($item->name ?? $item->fullName() ?? $item->id), ENT_QUOTES) : htmlspecialchars($item, ENT_QUOTES) ?></td>
                <td style="font-size: 0.85rem; color: var(--vendre-muted);"><?= htmlspecialchars($type, ENT_QUOTES) . ' #' . htmlspecialchars(is_object($item) ? substr($item->id ?? '', 0, 8) : '', ENT_QUOTES) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($empty): ?>
      <div class="vendre-empty">No results found for "<?= htmlspecialchars($term, ENT_QUOTES) ?>".</div>
    <?php endif; ?>
  <?php endif; ?>
</section>