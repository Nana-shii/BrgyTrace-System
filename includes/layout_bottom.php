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
</body>
</html>
