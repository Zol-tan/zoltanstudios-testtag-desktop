<?php
// ============================================================
// Auth endpoints  ->  /api/auth.php?action=...
//
//   signup            POST  firstName,lastName,email,password,company
//   login             POST  email,password
//   logout            POST
//   me                GET
//   update_profile    POST  firstName,lastName,company,phone
//   change_password   POST  currentPassword,newPassword
//   request_reset     POST  email
//   reset_password    POST  token,newPassword
//   bootstrap_admin   POST  email        (works only while no admin exists)
//   set_admin         POST  email,isAdmin (admin only)
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_mail.php';

const MIN_PASSWORD_LEN = 10;
const MAX_FAILED_LOGINS = 8;
const LOCKOUT_MINUTES = 15;

function validate_password(string $pw): void
{
    if (strlen($pw) < MIN_PASSWORD_LEN) {
        json_error(400, 'Password must be at least ' . MIN_PASSWORD_LEN . ' characters.');
    }
    if (strlen($pw) > 200) {
        json_error(400, 'Password is too long.');
    }
}

switch (action()) {

    // --------------------------------------------------------
    case 'signup':
        require_csrf();
        throttle('signup', 5, 3600);

        if (INVITE_ONLY) {
            json_error(403, 'Registration is by invitation only. Please contact ' . ADMIN_EMAIL . '.');
        }

        $f = require_fields(['firstName', 'lastName', 'email', 'password']);
        $email = strtolower(trim((string)$f['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error(400, 'Please enter a valid email address.');
        }
        validate_password((string)$f['password']);

        $exists = db()->prepare('SELECT 1 FROM users WHERE email = ?');
        $exists->execute([$email]);
        if ($exists->fetch()) {
            json_error(409, 'An account with that email already exists.');
        }

        $id = new_id();
        db()->prepare(
            'INSERT INTO users (id,email,password_hash,first_name,last_name,company,role,created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $id,
            $email,
            password_hash((string)$f['password'], PASSWORD_DEFAULT),
            trim((string)$f['firstName']),
            trim((string)$f['lastName']),
            trim((string)field('company', '')),
            'client',
            now(),
        ]);

        session_regenerate_id(true);
        $_SESSION['uid'] = $id;
        $_SESSION['created'] = time();

        $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        json_ok(public_user($stmt->fetch()), ['csrf' => csrf_token()]);
        break;

    // --------------------------------------------------------
    case 'login':
        require_csrf();
        throttle('login', 12, 900);

        $f = require_fields(['email', 'password']);
        $email = strtolower(trim((string)$f['email']));

        $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $u = $stmt->fetch();

        if ($u && $u['locked_until'] && strtotime($u['locked_until']) > time()) {
            json_error(429, 'Too many failed attempts. Try again in a few minutes.');
        }

        // Constant-ish time: always run a hash comparison
        $hash = $u['password_hash'] ?? '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidin';
        $valid = password_verify((string)$f['password'], $hash) && $u && (int)$u['is_active'] === 1;

        if (!$valid) {
            if ($u) {
                $fails = (int)$u['failed_logins'] + 1;
                $lock = $fails >= MAX_FAILED_LOGINS
                    ? gmdate('Y-m-d H:i:s', time() + LOCKOUT_MINUTES * 60)
                    : null;
                db()->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$fails, $lock, $u['id']]);
            }
            json_error(401, 'Incorrect email or password.');
        }

        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash((string)$f['password'], PASSWORD_DEFAULT), $u['id']]);
        }

        db()->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login = ? WHERE id = ?')
            ->execute([now(), $u['id']]);

        session_regenerate_id(true);
        $_SESSION['uid'] = $u['id'];
        $_SESSION['created'] = time();

        json_ok(public_user($u), ['csrf' => csrf_token()]);
        break;

    // --------------------------------------------------------
    case 'logout':
        require_csrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        json_ok(null);
        break;

    // --------------------------------------------------------
    // Called on page load to restore the session. Always returns
    // a csrf token so the front end can make writes.
    case 'me':
        $u = current_user();
        json_ok($u ? public_user($u) : null, ['csrf' => csrf_token()]);
        break;

    // --------------------------------------------------------
    case 'update_profile':
        require_csrf();
        $u = require_login();
        db()->prepare('UPDATE users SET first_name=?, last_name=?, company=?, phone=? WHERE id=?')
            ->execute([
                trim((string)field('firstName', $u['first_name'])),
                trim((string)field('lastName', $u['last_name'])),
                trim((string)field('company', $u['company'])),
                trim((string)field('phone', $u['phone'])),
                $u['id'],
            ]);
        $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$u['id']]);
        json_ok(public_user($stmt->fetch()));
        break;

    // --------------------------------------------------------
    case 'change_password':
        require_csrf();
        $u = require_login();
        throttle('changepw', 6, 900);

        $f = require_fields(['currentPassword', 'newPassword']);
        if (!password_verify((string)$f['currentPassword'], $u['password_hash'])) {
            json_error(401, 'Current password is incorrect.');
        }
        validate_password((string)$f['newPassword']);

        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash((string)$f['newPassword'], PASSWORD_DEFAULT), $u['id']]);

        // Force a fresh session after a credential change
        session_regenerate_id(true);
        json_ok(null);
        break;

    // --------------------------------------------------------
    case 'request_reset':
        require_csrf();
        throttle('reset', 5, 3600);

        $email = strtolower(trim((string)field('email', '')));
        $stmt = db()->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1');
        $stmt->execute([$email]);
        $u = $stmt->fetch();

        if ($u) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('UPDATE users SET reset_token = ?, reset_expires = ? WHERE id = ?')
                ->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600), $u['id']]);

            $link = SITE_URL . '/client-portal.html?reset=' . $token;
            send_mail(
                $u['email'],
                'Reset your ZoltanStudios portal password',
                email_template(
                    'Password reset requested',
                    '<p>Hi ' . htmlspecialchars($u['first_name'], ENT_QUOTES) . ',</p>'
                    . '<p>Use the button below to set a new password. This link expires in one hour '
                    . 'and can only be used once.</p>'
                    . '<p>If you did not request this, you can safely ignore this email &mdash; '
                    . 'your password will not change.</p>',
                    'Set a new password',
                    $link
                )
            );
        }

        // Same response either way - never reveal whether an account exists
        json_ok(null, ['message' => 'If an account exists for that address, a reset link has been sent.']);
        break;

    // --------------------------------------------------------
    case 'reset_password':
        require_csrf();
        throttle('resetconfirm', 10, 900);

        $f = require_fields(['token', 'newPassword']);
        validate_password((string)$f['newPassword']);

        $stmt = db()->prepare('SELECT * FROM users WHERE reset_token = ? AND reset_expires > UTC_TIMESTAMP()');
        $stmt->execute([hash('sha256', (string)$f['token'])]);
        $u = $stmt->fetch();
        if (!$u) {
            json_error(400, 'That reset link is invalid or has expired. Please request a new one.');
        }

        db()->prepare(
            'UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL,
             failed_logins = 0, locked_until = NULL WHERE id = ?'
        )->execute([password_hash((string)$f['newPassword'], PASSWORD_DEFAULT), $u['id']]);

        json_ok(null, ['message' => 'Password updated. You can now sign in.']);
        break;

    // --------------------------------------------------------
    // Replaces makeFirstAdmin. Only works while zero admins exist,
    // so it cannot be abused after you have set yourself up.
    case 'bootstrap_admin':
        require_csrf();
        $count = (int)db()->query('SELECT COUNT(*) FROM users WHERE is_admin = 1')->fetchColumn();
        if ($count > 0) {
            json_error(403, 'An administrator already exists. Use set_admin instead.');
        }
        $email = strtolower(trim((string)field('email', '')));
        $stmt = db()->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error(404, 'No user found with that email. Sign up first, then run this.');
        }
        db()->prepare("UPDATE users SET is_admin = 1, role = 'admin' WHERE id = ?")->execute([$row['id']]);
        json_ok(null, ['message' => 'Administrator privileges granted.']);
        break;

    // --------------------------------------------------------
    // Replaces setAdminClaim.
    case 'set_admin':
        require_csrf();
        $me = require_admin();
        $email = strtolower(trim((string)field('email', '')));
        $makeAdmin = (bool)field('isAdmin', true);

        $stmt = db()->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error(404, 'No user found with that email.');
        }
        if ($row['id'] === $me['id'] && !$makeAdmin) {
            json_error(400, 'You cannot remove your own administrator access.');
        }
        db()->prepare('UPDATE users SET is_admin = ?, role = ? WHERE id = ?')
            ->execute([$makeAdmin ? 1 : 0, $makeAdmin ? 'admin' : 'client', $row['id']]);
        json_ok(null, ['message' => $makeAdmin ? 'Administrator access granted.' : 'Administrator access removed.']);
        break;

    // --------------------------------------------------------
    default:
        json_error(400, 'Unknown action.');
}
