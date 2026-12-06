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
</body>
</html>
