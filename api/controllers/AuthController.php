<?php
declare(strict_types=1);

final class AuthController
{
    public static function register(): void
    {
        $in = Response::input();
        Validator::make($in)
            ->required('name', 'email', 'password', 'role')
            ->email('email')->min('password', 8)->max('name', 120)->max('email', 190)
            ->in('role', ['employer'])
            ->validate();
        if (!Validator::isStrong((string)$in['password'])) {
            Response::error('Password must contain at least 8 characters, an uppercase letter, a lowercase letter and a number', 422);
        }
        if (Settings::get('allow_employer_registration', '1') !== '1') {
            Response::error('Employer registration is currently closed', 403);
        }

        $email = strtolower(trim($in['email']));
        $stmt = db()->prepare('SELECT id, email_verified FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($existing = $stmt->fetch()) {
            if ((int)$existing['email_verified'] === 0) {
                Response::error('This email already has a pending verification. Open the confirmation link in your email or request a new link.', 409, ['code' => 'verification_pending']);
            }
            Response::error('Email already registered', 409);
        }

        $locale = in_array($in['locale'] ?? '', EmailTemplate::LOCALES, true) ? $in['locale'] : (string)Settings::get('default_language', 'en');
        // New accounts remain unauthenticated until the single-use email confirmation link is opened.
        $ins = db()->prepare('INSERT INTO users (name, email, password, role, locale, email_verified) VALUES (?,?,?,?,?,0)');
        $ins->execute([trim($in['name']), $email, password_hash($in['password'], PASSWORD_DEFAULT), $in['role'], $locale]);
        $id = (int)db()->lastInsertId();
        $token = self::issueEmailToken($id, $email, 'verify');
        EventBus::emit('auth.verify_email', ['user_id' => $id, 'email' => $email, 'token' => $token]);
        Response::json(['verification_required' => true, 'email' => $email, 'message' => 'A confirmation link has been sent to your email.'], 201);
    }

    /** POST /auth/resend-signup-verification {email}; sends a fresh single-use confirmation link. */
    public static function resendSignupVerification(): void
    {
        $in = Response::input();
        Validator::make($in)->required('email')->email('email')->validate();
        $email = strtolower(trim((string)$in['email']));
        $q = db()->prepare('SELECT id, email_verified FROM users WHERE email = ?');
        $q->execute([$email]);
        $u = $q->fetch();
        if ($u && (int)$u['email_verified'] === 0) {
            $r = db()->prepare("SELECT COUNT(*) FROM email_tokens WHERE user_id = ? AND type = 'verify' AND created_at > (NOW() - INTERVAL 60 SECOND)");
            $r->execute([$u['id']]);
            if ((int)$r->fetchColumn() > 0) Response::error('Please wait one minute before requesting another confirmation link', 429, ['retry_after' => 60]);
            $token = self::issueEmailToken((int)$u['id'], $email, 'verify');
            EventBus::emit('auth.verify_email', ['user_id' => (int)$u['id'], 'email' => $email, 'token' => $token]);
        }
        Response::json(['message' => 'If the account needs verification, a confirmation link has been sent.']);
    }

    /** Store only a hash of the short-lived one-time signup code. */
    private static function issueSignupOtp(int $userId, string $email): string
    {
        $otp = (string)random_int(100000, 999999);
        db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND type = 'signup_otp' AND used_at IS NULL")->execute([$userId]);
        db()->prepare("INSERT INTO email_tokens (user_id, type, email, token_hash, expires_at, attempts) VALUES (?, 'signup_otp', ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 0)")
            ->execute([$userId, $email, hash('sha256', $otp)]);
        return $otp;
    }

    /** POST /auth/verify-signup-otp {email, otp}. */
    public static function verifySignupOtp(): void
    {
        $in = Response::input();
        Validator::make($in)->required('email', 'otp')->email('email')->validate();
        $email = strtolower(trim((string)$in['email']));
        $otp = trim((string)$in['otp']);
        if (!preg_match('/^\\d{6}$/', $otp)) Response::error('Enter the six-digit verification code', 422);

        $u = db()->prepare('SELECT * FROM users WHERE email = ?');
        $u->execute([$email]);
        $user = $u->fetch();
        if (!$user) Response::error('Invalid or expired verification code', 400);
        if ((int)$user['email_verified'] === 1) Response::error('This email is already verified. Please log in.', 409);

        $q = db()->prepare("SELECT * FROM email_tokens WHERE user_id = ? AND type = 'signup_otp' AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
        $q->execute([$user['id']]);
        $token = $q->fetch();
        if (!$token || (int)$token['attempts'] >= 5) Response::error('Invalid or expired verification code. Request a new code.', 400);

        if (!hash_equals((string)$token['token_hash'], hash('sha256', $otp))) {
            db()->prepare('UPDATE email_tokens SET attempts = attempts + 1 WHERE id = ?')->execute([$token['id']]);
            Response::error('Incorrect verification code', 400);
        }

        db()->beginTransaction();
        try {
            db()->prepare('UPDATE email_tokens SET used_at = NOW() WHERE id = ?')->execute([$token['id']]);
            db()->prepare('UPDATE users SET email_verified = 1, last_login = NOW() WHERE id = ?')->execute([$user['id']]);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            throw $e;
        }
        $user = self::succeed(array_merge($user, ['email_verified' => 1]));
        Response::json(['token' => AuthMiddleware::issueToken($user), 'user' => $user, 'message' => 'Email verified successfully']);
    }

    /** POST /auth/resend-signup-otp {email}; response does not disclose account existence. */
    public static function resendSignupOtp(): void
    {
        $in = Response::input();
        Validator::make($in)->required('email')->email('email')->validate();
        $email = strtolower(trim((string)$in['email']));
        $s = db()->prepare('SELECT id, email_verified FROM users WHERE email = ?');
        $s->execute([$email]);
        $u = $s->fetch();
        if ($u && (int)$u['email_verified'] === 0) {
            $r = db()->prepare("SELECT COUNT(*) FROM email_tokens WHERE user_id = ? AND type = 'signup_otp' AND created_at > (NOW() - INTERVAL 60 SECOND)");
            $r->execute([$u['id']]);
            if ((int)$r->fetchColumn() > 0) Response::error('Please wait one minute before requesting another code', 429, ['retry_after' => 60]);
            $otp = self::issueSignupOtp((int)$u['id'], $email);
            EventBus::emit('auth.signup_otp', ['user_id' => (int)$u['id'], 'otp' => $otp]);
        }
        Response::json(['message' => 'If the account needs verification, a new code has been sent.']);
    }

    /** Creates a single-use 24h token (only its SHA-256 is stored). Older unused tokens of that type are revoked. */
    public static function issueEmailToken(int $userId, string $email, string $type): string
    {
        $token = bin2hex(random_bytes(32));
        db()->prepare('DELETE FROM email_tokens WHERE user_id = ? AND type = ? AND used_at IS NULL')->execute([$userId, $type]);
        db()->prepare('INSERT INTO email_tokens (user_id, type, email, token_hash, expires_at) VALUES (?,?,?,?,DATE_ADD(NOW(), INTERVAL 24 HOUR))')
            ->execute([$userId, $type, $email, hash('sha256', $token)]);
        return $token;
    }

    /** Remember this browser/IP. When $alert is set and the user already has other devices, email a "new sign-in" notice. */
    private static function rememberDevice(int $userId, bool $alert): void
    {
        $ip = Response::clientIp();
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $hash = hash('sha256', $ua . '|' . $ip);
        $s = db()->prepare('SELECT 1 FROM known_devices WHERE user_id = ? AND device_hash = ?');
        $s->execute([$userId, $hash]);
        if ($s->fetchColumn()) {
            db()->prepare('UPDATE known_devices SET last_seen = NOW() WHERE user_id = ? AND device_hash = ?')->execute([$userId, $hash]);
            return;
        }
        $c = db()->prepare('SELECT COUNT(*) FROM known_devices WHERE user_id = ?');
        $c->execute([$userId]);
        $had = (int)$c->fetchColumn() > 0;
        db()->prepare('INSERT INTO known_devices (user_id, device_hash, ip, user_agent) VALUES (?,?,?,?)')->execute([$userId, $hash, $ip, $ua]);
        if ($alert && $had) EventBus::emit('auth.new_device', ['user_id' => $userId, 'ip' => $ip, 'user_agent' => $ua]);
    }

    /** Verifies credentials; shared by the public and the admin login. Aborts on any failure. */
    private static function authenticate(array $in, bool $adminMode): array
    {
        Validator::make($in)->required('email', 'password')->email('email')->validate();
        $pdo = db();
        $ip = Response::clientIp();

        // IP throttle: 5 failures / 15 min
        $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 15 MINUTE)')->execute();
        $c = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
        $c->execute([$ip]);
        if ((int)$c->fetchColumn() >= 5) {
            Response::error('Too many login attempts. Try again in 15 minutes.', 429);
        }

        $stmt = $pdo->prepare('SELECT *, (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($in['email']))]);
        $user = $stmt->fetch();

        // Account lock: 15 min after 5 consecutive failures
        if ($user && (int)$user['is_locked'] === 1) {
            Response::error('Account locked for 15 minutes after too many failed attempts.', 429);
        }

        if (!$user || !password_verify($in['password'], $user['password'])) {
            $pdo->prepare('INSERT INTO login_attempts (ip) VALUES (?)')->execute([$ip]);
            if ($user) self::registerFailure($user);
            Response::error('Invalid email or password', 401);
        }
        if ((int)$user['suspended'] === 1) Response::error('Your account has been suspended', 403);
        if ((int)($user['email_verified'] ?? 1) !== 1) Response::error('Please verify your email with the six-digit code before logging in', 403, ['code' => 'email_not_verified']);

        $isAdmin = in_array($user['role'], AuthMiddleware::ADMIN_ROLES, true);
        if ($adminMode && !$isAdmin) Response::error('This account is not an administrator', 403);
        if (!$adminMode && $isAdmin) Response::error('Administrators must sign in at /admin/login.html', 403);
        return $user;
    }

    private static function registerFailure(array $u): void
    {
        $n = (int)$u['failed_logins'] + 1;
        if ($n >= 5) {
            db()->prepare('UPDATE users SET failed_logins = 0, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?')->execute([$u['id']]);
        } else {
            db()->prepare('UPDATE users SET failed_logins = ? WHERE id = ?')->execute([$n, $u['id']]);
        }
    }

    /** Reset counters, stamp last_login and strip secrets. */
    private static function succeed(array $user): array
    {
        db()->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login = NOW() WHERE id = ?')->execute([$user['id']]);
        db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([Response::clientIp()]);
        self::rememberDevice((int)$user['id'], true);
        foreach (['password', 'totp_secret', 'is_locked', 'failed_logins', 'locked_until', 'pending_email', 'notify_prefs'] as $k) unset($user[$k]);
        return $user;
    }

    public static function login(): void
    {
        $user = self::authenticate(Response::input(), false);
        if (!in_array($user['role'] ?? '', ['employer'], true)) {
            Response::error('Job seeker accounts are no longer supported. Browse jobs and contact employers directly on WhatsApp.', 403);
        }
        $user = self::succeed($user);
        Response::json(['token' => AuthMiddleware::issueToken($user), 'user' => $user]);
    }

    /** POST /admin/login — separate endpoint; rejects non-admins; supports TOTP 2FA. */
    public static function adminLogin(): void
    {
        $in = Response::input();
        $user = self::authenticate($in, true);

        if ((int)$user['totp_enabled'] === 1) {
            $code = trim((string)($in['code'] ?? ''));
            if ($code === '') Response::json(['requires_2fa' => true]);
            if (!Totp::verify((string)$user['totp_secret'], $code)) {
                self::registerFailure($user);
                Response::error('Invalid authentication code', 401);
            }
        }
        $user = self::succeed($user);
        AuditLog::write((int)$user['id'], 'admin.login', 'user', (int)$user['id']);
        Response::json(['token' => AuthMiddleware::issueToken($user), 'user' => $user]);
    }

    public static function me(): void
    {
        Response::json(['user' => AuthMiddleware::require()]);
    }

    public static function forgotPassword(): void
    {
        $in = Response::input();
        Validator::make($in)->required('email')->email('email')->validate();
        $email = strtolower(trim($in['email']));

        $stmt = db()->prepare('SELECT id FROM users WHERE email = ? AND suspended = 0');
        $stmt->execute([$email]);
        $resp = ['message' => 'If that email exists, a reset link has been sent.'];

        if ($row = $stmt->fetch()) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$email]);
            db()->prepare('INSERT INTO password_resets (email, token, expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 1 HOUR))')
                ->execute([$email, hash('sha256', $token)]);
            EventBus::emit('auth.reset_password', ['user_id' => (int)$row['id'], 'token' => $token]);

        }
        Response::json($resp);
    }

    public static function resetPassword(): void
    {
        $in = Response::input();
        Validator::make($in)->required('token', 'password')->min('password', 8)->validate();

        $stmt = db()->prepare('SELECT id, email FROM password_resets WHERE token = ? AND expires_at > NOW()');
        $stmt->execute([hash('sha256', (string)$in['token'])]);
        $row = $stmt->fetch();
        if (!$row) Response::error('Invalid or expired token', 400);

        $r = db()->prepare('SELECT role FROM users WHERE email = ?');
        $r->execute([$row['email']]);
        if (in_array($r->fetchColumn(), AuthMiddleware::ADMIN_ROLES, true) && !Validator::isStrong((string)$in['password'])) {
            Response::error('Admin passwords need 8+ characters with upper-case, lower-case and a number', 422);
        }

        db()->prepare('UPDATE users SET password = ?, failed_logins = 0, locked_until = NULL WHERE email = ?')
            ->execute([password_hash($in['password'], PASSWORD_BCRYPT), $row['email']]);
        db()->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$row['email']]);
        $uid = db()->prepare('SELECT id FROM users WHERE email = ?');
        $uid->execute([$row['email']]);
        if ($id = $uid->fetchColumn()) EventBus::emit('auth.password_changed', ['user_id' => (int)$id]);
        Response::json(['message' => 'Password updated']);
    }

    /** POST /auth/send-verification — (re)send the verify link for the signed-in user. */
    public static function sendVerification(): void
    {
        $u = AuthMiddleware::require();
        $pending = !empty($u['pending_email']);
        if ((int)$u['email_verified'] === 1 && !$pending) Response::json(['message' => 'Your email is already verified']);
        $type = $pending ? 'change_email' : 'verify';
        $email = $pending ? (string)$u['pending_email'] : (string)$u['email'];

        $r = db()->prepare("SELECT COUNT(*) FROM email_tokens WHERE user_id = ? AND type = ? AND created_at > (NOW() - INTERVAL 60 SECOND)");
        $r->execute([$u['id'], $type]);
        if ((int)$r->fetchColumn() > 0) Response::error('Please wait a minute before requesting another email', 429, ['retry_after' => 60]);

        EventBus::emit('auth.verify_email', ['user_id' => (int)$u['id'], 'email' => $email, 'token' => self::issueEmailToken((int)$u['id'], $email, $type)]);
        Response::json(['message' => 'Verification email sent']);
    }

    /** GET /auth/verify-email?token=… — also completes a change-email request. */
    public static function verifyEmail(): void
    {
        $token = (string)($_GET['token'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) Response::error('Invalid or expired link', 400, ['code' => 'invalid_token']);
        $s = db()->prepare('SELECT * FROM email_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()');
        $s->execute([hash('sha256', $token)]);
        $row = $s->fetch();
        if (!$row) Response::error('Invalid or expired link', 400, ['code' => 'invalid_token']);

        $pdo = db();
        if ($row['type'] === 'change_email') {
            $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
            $dup->execute([$row['email'], $row['user_id']]);
            if ($dup->fetch()) Response::error('That email address is already in use', 409);
            $pdo->prepare('UPDATE users SET email = ?, pending_email = NULL, email_verified = 1, email_bounced = 0 WHERE id = ?')->execute([$row['email'], $row['user_id']]);
        } else {
            $pdo->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$row['user_id']]);
        }
        $pdo->prepare('UPDATE email_tokens SET used_at = NOW() WHERE id = ?')->execute([$row['id']]);
        EventBus::emit('auth.verified', ['user_id' => (int)$row['user_id']]);
        $response = ['message' => 'Email verified', 'type' => $row['type'], 'email' => $row['email']];
        // Signup / account-verification links also sign the user in so the browser can continue
        // directly to the correct app dashboard after the confirmation page completes.
        if ($row['type'] === 'verify') {
            $userQuery = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $userQuery->execute([$row['user_id']]);
            if ($verifiedUser = $userQuery->fetch()) {
                $verifiedUser = self::succeed($verifiedUser);
                $response['token'] = AuthMiddleware::issueToken($verifiedUser);
                $response['user'] = $verifiedUser;
            }
        }
        Response::json($response);
    }

    /** POST /auth/change-email {email, password} — new address becomes active only after the link is clicked. */
    public static function changeEmail(): void
    {
        $u = AuthMiddleware::require();
        $in = Response::input();
        Validator::make($in)->required('email', 'password')->email('email')->max('email', 190)->validate();
        $new = strtolower(trim($in['email']));

        $p = db()->prepare('SELECT password FROM users WHERE id = ?');
        $p->execute([$u['id']]);
        if (!password_verify((string)$in['password'], (string)$p->fetchColumn())) Response::error('Incorrect password', 403);
        if ($new === strtolower((string)$u['email'])) Response::error('That is already your email address', 422);
        $dup = db()->prepare('SELECT id FROM users WHERE email = ?');
        $dup->execute([$new]);
        if ($dup->fetch()) Response::error('Email already registered', 409);

        db()->prepare('UPDATE users SET pending_email = ? WHERE id = ?')->execute([$new, $u['id']]);
        EventBus::emit('auth.verify_email', ['user_id' => (int)$u['id'], 'email' => $new, 'token' => self::issueEmailToken((int)$u['id'], $new, 'change_email')]);
        Response::json(['message' => 'Check your new inbox to confirm the change', 'pending_email' => $new]);
    }

    /** GET /unsubscribe?token=… (preview)  |  POST /unsubscribe?token=… (performs it; also RFC 8058 one-click). */
    public static function unsubscribe(bool $apply): void
    {
        $t = NotificationService::decodeUnsub((string)($_GET['token'] ?? Response::input()['token'] ?? ''));
        if (!$t) Response::error('Invalid or expired link', 400, ['code' => 'invalid_token']);
        $s = db()->prepare('SELECT id, email, notify_prefs FROM users WHERE id = ?');
        $s->execute([$t['uid']]);
        $u = $s->fetch();
        if (!$u) Response::error('Account not found', 404);
        $masked = preg_replace('/(^.).*(@.*$)/u', '$1***$2', (string)$u['email']);
        $cats = $t['cat'] === 'all' ? NotificationService::CATEGORIES : (in_array($t['cat'], NotificationService::CATEGORIES, true) ? [$t['cat']] : []);
        if (!$apply) Response::json(['email' => $masked, 'categories' => $cats]);

        $prefs = json_decode((string)$u['notify_prefs'], true) ?: [];
        foreach ($cats as $c) $prefs[$c] = false;
        db()->prepare('UPDATE users SET notify_prefs = ?' . ($t['cat'] === 'all' ? ", digest_frequency = 'off'" : '') . ' WHERE id = ?')
            ->execute([json_encode($prefs), $u['id']]);
        Response::json(['message' => 'Unsubscribed', 'email' => $masked, 'categories' => $cats]);
    }
}
