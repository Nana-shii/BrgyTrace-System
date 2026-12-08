  </main>
</div>
<?php if (current_user()):
    $idleMinutes = (int)app_setting($pdo, 'session_timeout_minutes', '10');
    if (!in_array($idleMinutes, [5, 10, 15, 30, 60], true)) { $idleMinutes = 10; }
?>
<script>
(() => {
  const timeoutMs = <?= $idleMinutes ?> * 60 * 1000;
  const pingEveryMs = 60 * 1000;
  let lastPing = Date.now();
  let idleTimer;

  const signOut = () => { window.location.href = 'login.php?expired=1'; };

  const resetTimer = () => {
    clearTimeout(idleTimer);
    idleTimer = setTimeout(signOut, timeoutMs);
    if (Date.now() - lastPing >= pingEveryMs) {
      lastPing = Date.now();
      fetch('keepalive.php', {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).catch(() => {});
    }
  };

  ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart', 'click']
    .forEach(name => window.addEventListener(name, resetTimer, { passive: true }));

  resetTimer();
})();
</script>
<?php endif; ?>
<script src="assets/vendor/bootstrap.bundle.min.js"></script>
<div class="modal fade" id="confirm-modal" tabindex="-1" aria-labelledby="confirm-modal-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content confirm-modal">
      <div class="modal-header">
        <span class="cm-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path class="cm-warn" d="M12 3.5 2.8 19.5h18.4z"/><path class="cm-warn" d="M12 10v4.5M12 17h.01"/><circle class="cm-info" cx="12" cy="12" r="9"/><path class="cm-info" d="M9 12.5l2 2 4-4.5"/></svg></span>
        <h2 class="modal-title h5" id="confirm-modal-title">Please confirm</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button>
      </div>
      <div class="modal-body">
        <div id="confirm-modal-body" class="cm-text"></div>
        <div id="confirm-modal-input" class="mt-3" hidden>
          <label class="form-label" for="confirm-modal-field" id="confirm-modal-label"></label>
          <textarea class="form-control" id="confirm-modal-field" rows="2" maxlength="255"></textarea>
          <div class="invalid-feedback">Please fill this in.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-teal" data-bs-dismiss="modal" id="confirm-modal-cancel">Cancel</button>
        <button type="button" class="btn btn-teal" id="confirm-modal-ok">Continue</button>
      </div>
    </div>
  </div>
</div>
<script>
// Confirmation popup for actions that are hard to undo.
//   <form data-confirm="Text" data-confirm-title="..." data-confirm-ok="..." data-confirm-tone="danger">
//   <form data-confirm-builder="name">  with window.BrgyConfirmBuilders[name] = (form, submitter) => options or null
//   BrgyConfirm.ask({ title, text or html, ok, tone, input: { label } })  resolves to null (cancelled) or the typed text ('' without input)
window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
window.BrgyConfirm = (() => {
  const el = document.getElementById('confirm-modal');
  if (!el || !window.bootstrap) return null;
  const modal = bootstrap.Modal.getOrCreateInstance(el);
  const title = document.getElementById('confirm-modal-title');
  const body = document.getElementById('confirm-modal-body');
  const inputBox = document.getElementById('confirm-modal-input');
  const inputLabel = document.getElementById('confirm-modal-label');
  const field = document.getElementById('confirm-modal-field');
  const ok = document.getElementById('confirm-modal-ok');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let pending = null;
  function ask(o) {
    return new Promise(resolve => {
      title.textContent = o.title || 'Please confirm';
      if (o.html !== undefined) { body.innerHTML = o.html; } else { body.textContent = o.text || ''; }
      inputBox.hidden = !o.input;
      field.value = ''; field.classList.remove('is-invalid');
      if (o.input) { inputLabel.textContent = o.input.label || ''; }
      ok.textContent = o.ok || 'Continue';
      document.getElementById('confirm-modal-cancel').textContent = o.cancel || 'Cancel';
      ok.className = 'btn ' + (o.tone === 'danger' ? 'btn-danger' : 'btn-teal');
      el.querySelector('.confirm-modal').dataset.tone = o.tone === 'danger' ? 'danger' : (o.tone === 'warning' ? 'warning' : 'info');
      pending = { resolve, result: null, input: !!o.input };
      el.addEventListener('hidden.bs.modal', () => { const p = pending; pending = null; if (p) p.resolve(p.result); }, { once: true });
      modal.show();
      if (o.input) { el.addEventListener('shown.bs.modal', () => field.focus(), { once: true }); }
    });
  }
  ok.addEventListener('click', () => {
    if (!pending) return;
    if (pending.input) {
      const v = field.value.trim();
      if (!v) { field.classList.add('is-invalid'); field.focus(); return; }
      pending.result = v;
    } else {
      pending.result = '';
    }
    const p = pending; pending = null;
    modal.hide();
    p.resolve(p.result);
  });
  document.addEventListener('submit', async e => {
    const form = e.target;
    if (e.defaultPrevented || !(form instanceof HTMLFormElement)) return;
    if (!form.hasAttribute('data-confirm') && !form.hasAttribute('data-confirm-builder')) return;
    if (form.dataset.confirmed === '1') { delete form.dataset.confirmed; return; }
    let o;
    if (form.dataset.confirmBuilder) {
      const build = window.BrgyConfirmBuilders[form.dataset.confirmBuilder];
      o = build ? build(form, e.submitter) : null;
      if (o === false) { e.preventDefault(); return; }   // the builder found a problem and showed it
      if (!o) return;
    } else {
      o = { title: form.dataset.confirmTitle, text: form.dataset.confirm, ok: form.dataset.confirmOk, tone: form.dataset.confirmTone };
    }
    e.preventDefault();
    const submitter = e.submitter && e.submitter.form === form ? e.submitter : null;
    if (await ask(o) === null) return;
    form.dataset.confirmed = '1';
    submitter ? form.requestSubmit(submitter) : form.requestSubmit();
  });
  return { ask, esc };
})();
</script>
<script>
// Eye icon on every password box: click to show or hide what was typed.
(() => {
  const eye = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
  const eyeOff = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
  document.querySelectorAll('input[type="password"]').forEach(input => {
    if (input.closest('.password-field')) return;
    const wrap = document.createElement('div');
    wrap.className = 'password-field';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'password-toggle';
    btn.setAttribute('aria-label', 'Show password');
    btn.setAttribute('aria-pressed', 'false');
    btn.innerHTML = eye;
    btn.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? eyeOff : eye;
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.setAttribute('aria-pressed', String(show));
    });
    wrap.appendChild(btn);
  });
})();
</script>
<script>
// Numbers on the summary cards count up when the page opens (skipped when the computer asks to reduce motion).
(() => {
  if (!window.matchMedia || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const re = /^(₱?)([\d,]+)(\.\d+)?(\s*pcs)?$/;
  document.querySelectorAll('.admin-overview-card strong, .admin-receipt-counts strong').forEach(el => {
    const m = el.textContent.trim().match(re);
    if (!m) return;
    const target = parseFloat(m[2].replace(/,/g, '') + (m[3] || ''));
    if (!(target > 0)) return;
    const dec = m[3] ? m[3].length - 1 : 0;
    const fmt = v => m[1] + v.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec }) + (m[4] || '');
    const final = el.textContent;
    const start = performance.now(), dur = 700;
    const step = now => {
      const t = Math.min(1, (now - start) / dur), e = 1 - Math.pow(1 - t, 3);
      el.textContent = t < 1 ? fmt(dec ? target * e : Math.round(target * e)) : final;
      if (t < 1) requestAnimationFrame(step);
    };
    el.textContent = fmt(0);
    requestAnimationFrame(step);
  });
})();
</script>
<script>
// Fade the page out when moving to another BrgyTrace page (normal left clicks on plain links only).
(() => {
  if (!window.matchMedia || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const content = document.querySelector('.content');
  if (!content) return;
  document.addEventListener('click', ev => {
    const a = ev.target.closest('a[href]');
    if (!a || ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    if (a.target || a.hasAttribute('download') || a.getAttribute('href').startsWith('#')) return;
    const url = new URL(a.href, location.href);
    if (url.origin !== location.origin || !/\.php$/.test(url.pathname) || /logout|export|download|backup_cron/.test(url.pathname) || /download|export|print/.test(url.search)) return;
    if (url.pathname === location.pathname && url.search === location.search) return;
    ev.preventDefault();
    content.classList.add('bt-leaving');
    setTimeout(() => { location.href = a.href; }, 150);
    setTimeout(() => content.classList.remove('bt-leaving'), 3000);   // in case the link did not leave the page
  });
  window.addEventListener('pageshow', () => content.classList.remove('bt-leaving'));
})();
</script>
</body>
</html>
