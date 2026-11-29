<?php
/**
 * admin/change-password.php — a staff member sets their own password.
 *
 * Two jobs:
 *   1. The FORCED change (master prompt §20). staff.php hands out a temporary
 *      password and flags the account must_change_pw; Auth::requireAdmin()
 *      funnels that account here and nowhere else until it is cleared. Before
 *      this page existed the flag was written and displayed but never acted
 *      on, so a shared temporary password stayed valid indefinitely.
 *   2. Voluntary changes, from the "Change password" link in the header.
 *
 * Deliberately NOT gated behind a permission: every role must be able to
 * change its own password, and a scanner or agent who cannot reach any other
 * admin page must still be able to reach this one.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';

// No permission argument: this page is for whoever is signed in.
$admin = admin_boot();
$base  = '';   // root-relative: the panel must stay on the request host (.in or the .network staff door)
$forced = !empty($_SESSION[ADMIN_SESSION_KEY]['must_change_pw']);
$flash  = null;

/* 29 Nov 2026 (fx5): the easy door (code / mobile + password, Auth via = 'easy') opens its session
   with via_otp = true, but that person DID type a password - so a forced change there still asks for
   the current one (FirstName@2026 is accepted while the account is on it, so nobody is stuck). Without
   this, anyone at an unattended easy-door browser could replace the password once the office ticked
   "must change". Only this page reads it; _guard.php's own via_otp uses do not move.
   Switch changepw_easy_needs_current_on (default ON - security fix; 0 = no current password, as before). */
$easyNeedsCurrent = (string) ($_SESSION[ADMIN_SESSION_KEY]['via'] ?? '') === 'easy'
    && Settings::getBool('changepw_easy_needs_current_on', true);

/* 26 Nov 2026 (fx1): an account still on the office's starter password (FirstName@2026, pw_is_default = 1)
   signs in with it at the easy door whatever password_hash holds - so "current password" here must accept
   exactly what that door accepts (EasyLogin::adminPasswordOk), or the person can never set their own.
   And the new password may not be that same starter word again.
   29 Nov 2026 (fx5): defined up here so the two-factor OFF button checks the same rule. */
$fx1CurrentOk = static function (array $r, string $pw): bool {
    if ($pw === '') {
        return false;
    }
    if (Security::verifyPassword($pw, (string) $r['password_hash'])) {
        return true;
    }
    try {
        require_once INCLUDE_PATH . '/easylogin.php';
        return EasyLogin::on() && EasyLogin::adminPasswordOk($r, $pw);
    } catch (Throwable $e) {
        return false;
    }
};

/* 29 Nov 2026 (fx5): a wrong "current password" here used to be free to repeat, so anyone at an
   unattended signed-in browser could walk a password list. Now: 5 wrong tries in 15 minutes per
   account (not per IP) -> the session is signed out and the account waits LOGIN_LOCKOUT_MIN minutes
   before this page checks a current password again. Right tries count nothing.
   Switch changepw_rate_limit_on (default ON - security fix; 0 = unlimited, as before). */
$cpLimitOn = Settings::getBool('changepw_rate_limit_on', true);
$cpKey     = 'admin:' . (int) $admin['id'];
$cpLockSec = (defined('LOGIN_LOCKOUT_MIN') ? (int) LOGIN_LOCKOUT_MIN : 15) * 60;
$cpOut = static function (string $why) use ($admin): never {
    Logger::audit('admin.changepw.locked', 'admin', (string) $admin['id'], null, null, $why);
    Auth::adminLogout();
    Response::redirect('admin/login.php');
};
/* fx5 review: each try is counted BEFORE the password is checked (one atomic step), so a burst of
   requests cannot all read "not locked" first; a right password takes its hit back. While the account
   waits, this page says so (Nepali + English, on GET too) and checks nothing - it does NOT sign the
   person out again, or someone under a forced change would loop between signing in and out. */
$cpMin     = intdiv($cpLockSec + 59, 60);
$cpMinNp   = strtr((string) $cpMin, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
$cpWaitMsg = 'धेरै पटक गलत हालको पासवर्ड — ' . $cpMinNp . ' मिनेटपछि फेरि प्रयास गर्नुहोस् · Too many wrong current passwords: wait '
    . $cpMin . ' minutes, then try again.';
$cpBegin = static function () use ($cpLimitOn, $cpKey, $cpLockSec, $admin): bool {
    if (!$cpLimitOn) {
        return true;
    }
    require_once INCLUDE_PATH . '/easylogin.php';
    if (EasyLogin::precount($cpKey, 'changepw_cur', 5, 900, $cpLockSec)) {
        return true;
    }
    Logger::audit('admin.changepw.locked', 'admin', (string) $admin['id'], null, null,
        'current password asked while the account waits after 5 wrong tries - refused, not checked');
    return false;
};
$cpRight = static function () use ($cpLimitOn, $cpKey): void {
    if ($cpLimitOn) {
        require_once INCLUDE_PATH . '/easylogin.php';
        EasyLogin::refund($cpKey, 'changepw_cur');
    }
};
$cpFail = static function () use ($cpLimitOn, $cpKey, $cpLockSec, $cpOut): void {
    require_once INCLUDE_PATH . '/easylogin.php';
    if ($cpLimitOn && !EasyLogin::failed($cpKey, 'changepw_cur', 5, $cpLockSec)) {
        $cpOut('5 wrong current passwords in 15 minutes - signed out');
    }
};
$cpWrong = 'हालको पासवर्ड मिलेन · Your current password is not correct.';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'twofa') {
    // Self-service two-factor toggle (Point 10). The account is already
    // authenticated to be on this page; enabling needs a phone on file
    // (enforced in Auth::setAdmin2fa). Opt-in only — nothing changes for
    // accounts that leave it off.
    Security::requireCsrf();
    $want = (($_POST['twofa'] ?? '') === 'on');
    /* 29 Nov 2026 (fx5): turning it OFF weakens every later sign-in, so it asks for the current
       password (same rule and same 5-tries limit as a password change). Turning it ON is unchanged.
       Switch twofa_off_needs_pw_on (default ON - security fix; 0 = one click, as before). */
    $offOk = true;
    if (!$want && Settings::getBool('twofa_off_needs_pw_on', true)) {
        $r2 = Database::fetch('SELECT * FROM admins WHERE id = :id LIMIT 1', ['id' => (int) $admin['id']]);
        if (!$cpBegin()) {
            $offOk = false;
            $flash = ['bad', $cpWaitMsg . ' दुई-चरण (two-factor) अझै खुला छ · Two-factor stays ON.'];
        } elseif ($r2 === null || !$fx1CurrentOk($r2, (string) ($_POST['current_password'] ?? ''))) {
            $offOk = false;
            Logger::audit('admin.2fa.disable_fail', 'admin', (string) $admin['id'], null, null, 'wrong current password - two-factor stays ON');
            $flash = ['bad', $cpWrong . ' दुई-चरण (two-factor) अझै खुला छ · Two-factor stays ON.'];
            $cpFail();
        } else {
            $cpRight();
        }
    }
    if ($offOk) {
        try {
            Auth::setAdmin2fa((int) $admin['id'], $want, (int) $admin['id']);
            $flash = ['ok', $want
                ? 'दुई-चरण साइन-इन खुला भयो · Two-factor sign-in is now ON — you will get a code on your mobile at each login.'
                : 'दुई-चरण साइन-इन बन्द भयो · Two-factor sign-in is now OFF for your account.'];
        } catch (Throwable $e) {
            $flash = ['bad', $e->getMessage()];
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    Security::requireCsrf();

    $current = (string) ($_POST['current_password'] ?? '');
    $next    = (string) ($_POST['new_password'] ?? '');
    $again   = (string) ($_POST['confirm_password'] ?? '');

    $row = Database::fetch(
        'SELECT * FROM admins WHERE id = :id LIMIT 1',   // fx1: full row - EasyLogin needs full_name, role, pw_is_default
        ['id' => (int) $admin['id']]
    );

    /* The current password is required in every normal case: it is what stops
       someone who walks up to an unattended signed-in browser from locking the
       real owner out of the account.

       One exception, and only one: a FORCED change on a session that arrived
       through the agent code + mobile-OTP door. That user has never typed a
       password, so requiring the old one would deadlock them — which is
       exactly why Auth::finishAdminSession() used to drop the must_change_pw
       flag for OTP logins altogether, quietly voiding the control. Honouring
       the flag and carving out this one case enforces the change instead of
       skipping it. The unattended-browser risk does not apply here, because
       reaching this session at all required a WhatsApp OTP to the registered
       mobile — a stronger proof than the temporary password being replaced. */
    $otpForced = $forced && !empty($_SESSION[ADMIN_SESSION_KEY]['via_otp']);
    if ($easyNeedsCurrent) {
        $otpForced = false;   // fx5: the easy door is a password door - the person typed one, so they type it again
    }

    $fx1IsStarter = static function (array $r, string $pw): bool {
        try {
            require_once INCLUDE_PATH . '/easylogin.php';
            $def = EasyLogin::defaultFor((string) ($r['full_name'] ?? ''));
            return $def !== '' && mb_strtolower($pw) === mb_strtolower($def);
        } catch (Throwable $e) {
            return false;
        }
    };

    /* fx5: the try is counted before the check (an account that waits is told so, not checked);
       a right current password takes its hit back */
    $cpAllowed = true;
    $curOk     = $otpForced;
    if ($row !== null && !$otpForced) {
        $cpAllowed = $cpBegin();
        if ($cpAllowed) {
            $curOk = $fx1CurrentOk($row, $current);
            if ($curOk) {
                $cpRight();
            }
        }
    }
    if ($row === null) {
        $flash = ['bad', 'खाता खुलेन, फेरि साइन इन गर्नुहोस् · Your account could not be loaded. Please sign in again.'];
    } elseif (!$cpAllowed) {
        $flash = ['bad', $cpWaitMsg];
    } elseif (!$curOk) {
        $flash = ['bad', $cpWrong];
        Logger::audit('admin.changepw.fail', 'admin', (string) $row['username'],
            null, null, 'wrong current password');
        $cpFail();   // the 5th wrong try in 15 min signs this session out
    } elseif (strlen($next) < 8) {
        $flash = ['bad', 'नयाँ पासवर्ड कम्तीमा ८ अक्षर · The new password must be at least 8 characters.'];
    } elseif ($next !== $again) {
        $flash = ['bad', 'दुवै नयाँ पासवर्ड मिलेनन् · The two new passwords do not match.'];
    } elseif (Security::verifyPassword($next, (string) $row['password_hash']) || $fx1IsStarter($row, $next)) {
        /* A forced change that re-sets the same temporary password would
           defeat the whole point of forcing it. */
        $flash = ['bad', 'हालको भन्दा फरक पासवर्ड राख्नुहोस् · Please choose a password different from your current one.'];
    } else {
        Database::update('admins', [
            'password_hash'  => Security::hashPassword($next),
            'must_change_pw' => 0,
        ], 'id = :id', ['id' => (int) $row['id']]);

        // Clear the gate for this session too, or requireAdmin() keeps
        // bouncing them back here on the next click.
        $_SESSION[ADMIN_SESSION_KEY]['must_change_pw'] = false;

        // 22 Oct 2026 (review #11, office part): this session takes the new
        // password stamp and stays signed in; every OTHER session of the
        // account (another phone, a forgotten office PC) ends within 30 s.
        // Re-attack: its WhatsApp staff sign-ins end now (Auth::passwordChanged).
        Auth::passwordChanged((int) $row['id'], 0, (string) $row['password_hash']);

        // A password change is a session-fixation boundary.
        session_regenerate_id(true);

        Logger::audit('admin.changepw', 'admin', (string) $row['username'],
            null, null, 'password changed by the account holder'
                . ($otpForced ? ' (forced change via OTP session — old password not required)' : ''));

        $flash  = ['ok', 'पासवर्ड बदलियो · Your password has been changed.'];
        $forced = false;
    }
}

/* fx5 review: while the account waits, say why (GET too) - signing in again lands here after the
   5th wrong try, and this is where the person learns how long to wait */
if ($flash === null && $cpLimitOn) {
    require_once INCLUDE_PATH . '/easylogin.php';
    if (EasyLogin::lockedOut($cpKey, 'changepw_cur')) {
        $flash = ['bad', $cpWaitMsg];
    }
}

$my2fa   = Auth::admin2faEnabled((int) $admin['id']);
$myPhone = normalisePhone((string) Database::scalar('SELECT phone FROM admins WHERE id = :id', ['id' => (int) $admin['id']], ''));

admin_header('Change password', '');
?>
<style>
  .pwwrap { max-width: 460px; }
  .pwwrap label { display:block; margin:14px 0 4px; font-weight:600; }
  .pwwrap input { width:100%; padding:10px; font-size:16px; }
  .pwnote { background:#fff4d1; color:#8a6d00; border-radius:8px; padding:12px 14px; margin-bottom:6px; }
</style>

<div class="pwwrap">
  <h2 style="margin-top:0">Change password</h2>

  <?php
    // Mirrors the POST-side rule: a forced change on an OTP session does not
    // ask for the old password, because the agent never had one to type.
    $otpForcedView = $forced && !empty($_SESSION[ADMIN_SESSION_KEY]['via_otp']) && !$easyNeedsCurrent;   // fx5: not for an easy-door session
  ?>
  <?php if ($forced): ?>
    <p class="pwnote">
      <strong>You must change your password before continuing.</strong><br>
      This account is still using the temporary password it was created with.
      <?php if ($otpForcedView): ?>
        <br>You signed in with an OTP, so just set a new password below — you
        do not need the old one.
      <?php endif; ?>
    </p>
  <?php endif; ?>

  <?php if ($flash !== null): ?>
    <p class="pill" style="display:block;padding:10px 12px;background:<?= $flash[0] === 'ok' ? '#d9f5e3' : '#ffdede' ?>;color:<?= $flash[0] === 'ok' ? '#0a6b33' : '#8a1f1f' ?>">
      <?= Security::e($flash[1]) ?>
    </p>
  <?php endif; ?>

  <?php if (!$forced && ($flash[0] ?? '') === 'ok'): ?>
    <p><a class="btn" href="<?= $base ?>/admin/index.php">← Back to the dashboard</a></p>
  <?php endif; ?>

  <form method="post" autocomplete="off">
    <?= Security::csrfField() ?>

    <?php if (!$otpForcedView): ?>
      <label for="cur">Current password</label>
      <input id="cur" type="password" name="current_password" required autocomplete="current-password">
    <?php endif; ?>

    <label for="np">New password</label>
    <input id="np" type="password" name="new_password" required minlength="8"
           placeholder="at least 8 characters" autocomplete="new-password">

    <label for="cp">Repeat new password</label>
    <input id="cp" type="password" name="confirm_password" required minlength="8" autocomplete="new-password">

    <p style="margin-top:18px">
      <button class="btn" type="submit">Change password</button>
      <?php if (!$forced): ?>
        <a class="btn ghost" href="<?= $base ?>/admin/index.php">Cancel</a>
      <?php else: ?>
        <a class="btn ghost" href="<?= $base ?>/admin/logout.php">Sign out instead</a>
      <?php endif; ?>
    </p>
  </form>

  <?php /* Two-factor sign-in (Point 10) — opt-in. Not shown during a forced
           password change so nothing distracts from clearing that gate. */ ?>
  <?php if (!$forced): ?>
  <div style="margin-top:26px;padding-top:18px;border-top:1px solid var(--line)">
    <h2 style="margin:0 0 6px;font-size:16px">🔐 Two-factor sign-in <span class="pill" style="font-size:11px;padding:2px 8px;background:<?= $my2fa ? '#d9f5e3' : '#eef1f6' ?>;color:<?= $my2fa ? '#0a6b33' : '#6b7688' ?>"><?= $my2fa ? 'ON' : 'OFF' ?></span></h2>
    <p class="muted" style="font-size:13px;margin:0 0 12px;max-width:460px">
      When ON, each sign-in also asks for a one-time code sent to your mobile
      <?php if ($myPhone !== ''): ?>(ending <?= Security::e(substr($myPhone, -4)) ?>)<?php endif; ?>.
      Your password is still required — the code is an extra step, so it never
      locks you out if a message is delayed.
    </p>
    <?php if ($myPhone === '' && !$my2fa): ?>
      <p class="pwnote" style="max-width:460px">Add a mobile number to your account (ask an admin on the Staff page) before turning this on — that is where the code is sent.</p>
    <?php endif; ?>
    <form method="post" style="margin:0">
      <?= Security::csrfField() ?>
      <input type="hidden" name="action" value="twofa">
      <input type="hidden" name="twofa" value="<?= $my2fa ? 'off' : 'on' ?>">
      <?php if ($my2fa && Settings::getBool('twofa_off_needs_pw_on', true)): ?>
        <label for="cur2" style="display:block;margin:0 0 4px;font-weight:600">हालको पासवर्ड · Current password <span class="muted" style="font-weight:400">(बन्द गर्न चाहिन्छ · needed to turn it off)</span></label>
        <input id="cur2" type="password" name="current_password" required autocomplete="current-password"
               style="width:100%;max-width:460px;padding:10px;font-size:16px;margin-bottom:10px">
      <?php endif; ?>
      <button class="btn <?= $my2fa ? 'ghost' : '' ?>" type="submit" <?= ($myPhone === '' && !$my2fa) ? 'disabled' : '' ?>>
        <?= $my2fa ? 'Turn OFF two-factor' : 'Turn ON two-factor' ?>
      </button>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php
admin_footer();
