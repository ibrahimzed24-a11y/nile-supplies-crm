/* VENDRE CRM - Application JavaScript. Vanilla JS, no external dependencies. */

(function () {
  const base = document.querySelector('meta[name="base-url"]')?.content || '';
  const csrfName = document.querySelector('meta[name="csrf-token-name"]')?.content || 'vendre_csrf_token';
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

  // Sidebar toggle (mobile)
  const toggle = document.querySelector('.vendre-menu-toggle');
  const sidebar = document.querySelector('.vendre-sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', () => {
      document.body.classList.toggle('vendre-sidebar-open');
    });
  }

  // Confirm delete links
  document.addEventListener('click', (e) => {
    const link = e.target.closest('[data-confirm]');
    if (!link) return;
    if (!confirm(link.getAttribute('data-confirm') || 'Are you sure?')) {
      e.preventDefault();
      return false;
    }
  });

  // AJAX CSRF helper
  async function json(url, { method = 'GET', body } = {}) {
    const headers = {};
    if (body) headers['Content-Type'] = 'application/json';
    headers['X-Requested-With'] = 'XMLHttpRequest';
    if (csrfToken) headers[csrfName] = csrfToken;
    const res = await fetch(base + url, { method, headers, body: body ? JSON.stringify(body) : null });
    if (!res.ok) throw new Error(await res.text());
    return res.json();
  }

  // Deal drag-and-drop stage move (kanban)
  document.querySelectorAll('[data-move-stage]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const dealId = btn.getAttribute('data-deal-id');
      const stageId = btn.getAttribute('data-stage-id');
      if (!dealId || !stageId) return;
      try {
        await json('/deals/' + encodeURIComponent(dealId) + '/stage', {
          method: 'POST',
          body: { stage_id: stageId, [csrfName]: csrfToken },
        });
        btn.closest('.vendre-kanban-card').style.opacity = '0.6';
        setTimeout(() => location.reload(), 400);
      } catch (err) {
        alert('Failed to move deal: ' + err.message);
      }
    });
  });

  // Duplicate resolve
  document.querySelectorAll('[data-resolve-dup]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const dupId = btn.getAttribute('data-dup-id');
      const status = btn.getAttribute('data-status');
      if (!confirm('Mark this duplicate as ' + status + '?')) return;
      try {
        await json('/duplicates/' + encodeURIComponent(dupId) + '/resolve', {
          method: 'POST',
          body: { status, [csrfName]: csrfToken },
        });
        location.reload();
      } catch (err) {
        alert('Failed: ' + err.message);
      }
    });
  });

  // Task complete toggle
  document.querySelectorAll('[data-task-toggle]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const taskId = btn.getAttribute('data-task-id');
      const status = btn.getAttribute('data-status');
      try {
        await json('/tasks/' + encodeURIComponent(taskId), {
          method: 'POST',
          body: { status: status === 'completed' ? 'pending' : 'completed', [csrfName]: csrfToken },
        });
        location.reload();
      } catch (err) {
        alert('Failed: ' + err.message);
      }
    });
  });
})();
