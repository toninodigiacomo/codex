<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/AppLog.php';
AppLog::bootstrap();
require_once __DIR__ . '/../src/Asset.php';
require_once __DIR__ . '/../src/I18n.php';
require_once __DIR__ . '/../src/Theme.php';
require_once __DIR__ . '/../src/WebAuthn.php';
require_once __DIR__ . '/../src/Passkeys.php';

Auth::bootSession();
I18n::boot();
// These auth pages iterate quickly during setup/testing — an explicit
// no-store beats letting a browser (mobile Safari especially) silently
// keep serving a stale copy after a real fix has already shipped.
header('Cache-Control: no-store, must-revalidate');

if (Auth::isLoggedIn()) {
    header('Location: ' . (Auth::isAdmin() ? '/admin.php' : '/library.php'));
    exit;
}

$pending = Auth::pendingLogin();
if ($pending === null) {
    header('Location: /login.php');
    exit;
}
if (isset($_GET['cancel'])) {
    Auth::cancelPendingLogin();
    header('Location: /login.php');
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::isLockedOut()) {
        $error = t('login.error_locked_out', ['minutes' => (int) ceil(Auth::secondsUntilUnlock() / 60)]);
    } elseif (Auth::completePendingWithTotp((string) ($_POST['totp_code'] ?? ''))) {
        header('Location: ' . (Auth::isAdmin() ? '/admin.php' : '/library.php'));
        exit;
    } else {
        $pending = Auth::pendingLogin();
        if ($pending === null) { // trop d'essais : retour au premier écran
            header('Location: /login.php');
            exit;
        }
        $error = t('login2.error_invalid');
    }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(I18n::locale()) ?>" data-theme="<?= htmlspecialchars(Theme::current()) ?>">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<link rel="icon" type="image/x-icon" href="<?= asset("favicon.ico") ?>" />
<link rel="icon" type="image/png" sizes="32x32" href="<?= asset("assets/icons/favicon-32x32.png") ?>" />
<link rel="icon" type="image/png" sizes="16x16" href="<?= asset("assets/icons/favicon-16x16.png") ?>" />
<link rel="apple-touch-icon" sizes="180x180" href="<?= asset("assets/icons/apple-touch-icon.png") ?>" />
<link rel="manifest" href="<?= asset("site.webmanifest") ?>" />
<title><?= htmlspecialchars(t('login2.title')) ?></title>
<link rel="stylesheet" href="<?= asset('css/style.css') ?>" />
<style>
  body { margin: 0; overflow-x: hidden; }
  .split { display: grid; grid-template-columns: minmax(360px, 44%) 1fr; min-height: 100vh; }

  .pitch {
    background:
      radial-gradient(120% 90% at 15% 100%, color-mix(in srgb, var(--color-accent) 30%, transparent), transparent 60%),
      var(--color-neutral-900);
    color: var(--color-neutral-100);
    padding: 34px 34px 27px; display: flex; flex-direction: column;
  }
  /* Logo pinned at its natural top position; this second (and now only
     other) child grows to fill the rest of the panel and centers its own
     content within that space — same "logo top, pitch centered" feel as
     when a third block (the old spec-row) sat at the bottom keeping the
     middle one roughly centered by itself; removing that block without
     this would leave just two items pinned to opposite ends instead. */
  .pitch > .pitch-text { flex: 1; display: flex; flex-direction: column; justify-content: center; }
  .pitch-brand { display: flex; align-items: baseline; gap: 9px; }
  .pitch-brand .name { font-family: var(--font-heading); font-weight: 900; font-size: 22px; letter-spacing: -0.02em; }
  .pitch-brand .sub { font-size: 10px; font-weight: 600; letter-spacing: 0.14em; text-transform: uppercase; opacity: 0.55; }
  .pitch h1 { font-size: clamp(34px, 5vw, 56px); line-height: 1.02; letter-spacing: -0.03em; margin: 0; }
  .pitch p { margin: 20px 0 0; font-size: 14.5px; line-height: 1.6; opacity: 0.75; max-width: 340px; }
  .pitch-footer { margin: 0; font-size: 11.5px; opacity: 0.5; }
  .pitch-footer a { color: inherit; text-decoration: underline; }
  .pitch-footer a:hover { opacity: 0.8; }
  .spec-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; font-size: 11px; line-height: 1.5; }
  .spec-row div { border-top: 1px solid rgba(242,242,240,0.16); padding-top: 8px; }
  .spec-row .k { opacity: 0.5; letter-spacing: 0.08em; text-transform: uppercase; font-size: 9.5px; font-weight: 600; }
  .spec-row .v { font-family: var(--font-heading); font-weight: 700; font-size: 15px; margin-top: 3px; }

  .form-side { display: flex; align-items: center; justify-content: center; padding: 40px 36px calc(40px + var(--footer-h)); }
  .form-wrap { width: 100%; max-width: 352px; }
  .step-label { margin: 0 0 10px; color: var(--color-accent); font-size: 13px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
  .form-wrap h2 { margin: 0 0 6px; }
  .form-wrap .lead { font-size: 13.5px; margin-bottom: 20px; }
  .field-stack { display: flex; flex-direction: column; gap: 12px; }
  .remember-row { display: flex; align-items: center; gap: 8px; font-size: 13px; }
  .remember-row input { width: auto; }
  .password-field { position: relative; }
  .password-field .input { padding-right: 42px; }
  .password-toggle {
    position: absolute; right: 4px; top: 50%; transform: translateY(-50%);
    background: none; border: none; cursor: pointer; font-size: 16px;
    padding: 6px 8px; line-height: 1; opacity: 0.6;
  }
  .password-toggle:hover { opacity: 1; }
  .error-box { background: color-mix(in srgb, #ff3b3b 15%, var(--color-surface)); color: #ff8a8a; padding: 10px 14px; border-radius: var(--radius-md); font-size: 13.5px; font-weight: 600; margin-bottom: 16px; }
  .alt-sep { display: flex; align-items: center; gap: 10px; margin: 16px 0 12px; font-size: 12px; opacity: 0.55; }
  .alt-sep::before, .alt-sep::after { content: ''; flex: 1; height: 1px; background: currentColor; opacity: 0.4; }
  .success-box { background: color-mix(in srgb, #2fbf71 18%, var(--color-surface)); color: #7be3ab; padding: 10px 14px; border-radius: var(--radius-md); font-size: 13.5px; font-weight: 600; margin-bottom: 16px; }

  /* Placed LAST, deliberately — and matched to the SAME specificity as
     the rules being overridden (.pitch .pitch-text, not .pitch-text
     alone): .pitch > .pitch-text above is two classes, so a plain
     .pitch-text selector here would keep losing to it regardless of
     position in the file — specificity outranks source order, source
     order only breaks a genuine tie. This bit me twice already: moving
     this block to the end alone would NOT have been enough on its own. */
  @media (max-width: 860px) {
    .split { grid-template-columns: 1fr; }
    .pitch { padding: 16px 20px 10px; }
    .pitch .pitch-text, .pitch .pitch-footer { display: none; }
    .form-side { padding: 28px 20px; }
  }
</style>
</head>
<body>

<div class="split">
  <div class="pitch">
    <div class="pitch-brand">
      <span class="name"><?= htmlspecialchars(t('app.name')) ?></span>
      <span class="sub"><?= htmlspecialchars(t('login.pitch_sub')) ?></span>
    </div>
    <div class="pitch-text">
      <h1><?= str_replace('{br}', '<br>', htmlspecialchars(t('login.pitch_h1'))) ?></h1>
      <p><?= htmlspecialchars(t('login.pitch_p')) ?></p>
    </div>
  </div>

  <div class="form-side">
    <div class="form-wrap">
      <p class="step-label"><?= htmlspecialchars(t('login2.step_label')) ?></p>
      <h2><?= htmlspecialchars(t('login2.heading')) ?></h2>
      <p class="text-muted lead"><?= htmlspecialchars(t('login2.lead', ['name' => $pending['username']])) ?></p>

      <?php if ($error): ?>
        <div class="error-box"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <?php if ($pending['passkeys'] > 0): ?>
        <button type="button" class="btn btn-primary btn-block" id="passkeyBtn" hidden><?= htmlspecialchars(t('login2.passkey_btn')) ?></button>
        <div class="error-box" id="passkeyError" hidden style="margin-top:12px;"></div>
        <?php if ($pending['has_totp']): ?><p class="alt-sep"><span><?= htmlspecialchars(t('login.or')) ?></span></p><?php endif; ?>
      <?php endif; ?>

      <?php if ($pending['has_totp']): ?>
      <form class="field-stack" method="post">
        <div class="field">
          <label for="totp_code"><?= htmlspecialchars(t('login2.totp_label')) ?></label>
          <input class="input" id="totp_code" name="totp_code" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" required <?= $pending['passkeys'] > 0 ? '' : 'autofocus' ?> />
        </div>
        <button type="submit" class="btn btn-secondary btn-block"><?= htmlspecialchars(t('login2.verify')) ?></button>
      </form>
      <?php endif; ?>
      <?php if ($pending['remember']): ?>
        <p class="text-muted" style="font-size:12.5px;margin-top:14px;"><?= htmlspecialchars(t('login2.trust_note')) ?></p>
      <?php endif; ?>
      <p style="margin-top:14px;font-size:13px;"><a href="/login-mfa.php?cancel=1"><?= htmlspecialchars(t('login2.back')) ?></a></p>
      <p style="margin-top:18px;font-size:12.5px;opacity:0.6;">
        <a href="#" data-lang-switch="fr" style="<?= I18n::locale() === 'fr' ? 'font-weight:700;' : '' ?>">Français</a>
        &nbsp;·&nbsp;
        <a href="#" data-lang-switch="en" style="<?= I18n::locale() === 'en' ? 'font-weight:700;' : '' ?>">English</a>
      </p>
    </div>
  </div>
</div>

<script>window.I18N = <?= json_encode(I18n::all(), JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= asset('js/i18n.js') ?>"></script>
<script src="<?= asset('js/security.js') ?>"></script>
<script>
  // Second facteur par passkey.
  (function () {
    var btn = document.getElementById('passkeyBtn');
    if (!btn) return;
    if (!window.CodexSecurity || !CodexSecurity.passkeysSupported()) return;
    btn.hidden = false;
    btn.addEventListener('click', async function () {
      var box = document.getElementById('passkeyError');
      box.hidden = true;
      btn.disabled = true;
      try {
        var res = await CodexSecurity.passkeyMfa();
        window.location.href = res.redirect;
      } catch (e) {
        box.textContent = e.message;
        box.hidden = false;
        btn.disabled = false;
      }
    });
  })();
</script>

<?= Theme::footerHtml() ?>
</body>
</html>
