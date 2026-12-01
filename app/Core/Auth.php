<?php

namespace App\Core;

use App\Core\Database;
use App\Models\LoginAttempt;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserActivity;

/**
 * Authentication helpers: session lifecycle, credential verification, login
 * attempt throttling and access guards shared by all controllers.
 */
class Auth
{
    public const REMEMBER_COOKIE = 'gallery_remember';
    public const REMEMBER_DAYS = 30;

    public const ADMIN_ROLES = ['super_admin', 'admin', 'editor', 'moderator', 'viewer'];

    /**
     * Permissions only the super admin holds. They are in no other role's
     * list; the super admin's `*` covers them. They guard the surfaces that
     * reach outside the web app: the mail server (a root script) and the
     * role that can make an admin.
     */
    public const SUPER_ADMIN_ONLY = ['mail_admin', 'manage_roles', 'system_ops'];
    public const PERMISSIONS = [
        // '*' covers every permission below, including the ones that are
        // deliberately held by the super admin alone (mail_admin,
        // manage_roles).
        'super_admin' => ['*'],
        'admin'      => ['dashboard', 'trends', 'galleries', 'videos', 'categories', 'users', 'membership', 'payments', 'theme', 'site_editor', 'logs', 'documentation', 'autoposter', 'support', 'user_monitor', 'traffic', 'chat', 'analytics', 'manage_admins', 'monetisation'],
        'editor'     => ['dashboard', 'trends', 'galleries', 'videos', 'categories', 'documentation'],
        'moderator'  => ['dashboard', 'users', 'membership', 'logs', 'documentation', 'user_monitor'],
        'viewer'     => ['dashboard', 'trends', 'documentation'],
    ];

    /**
     * Roles that must have two-factor authentication enabled before they can
     * reach anything else. TOTP shipped as an OPTION, so every privileged
     * account - the super admin included - sat behind a single password.
     *
     * A role listed here that has not enrolled yet is redirected to the setup
     * page on every request; the login itself still succeeds, which keeps the
     * enrolment reachable (see enforceTwoFactor()).
     */
    public const REQUIRED_2FA_ROLES = ['super_admin', 'admin', 'moderator'];

    /**
     * The only paths a privileged account may reach while its 2FA enrolment is
     * outstanding. Everything else redirects to the setup page.
     */
    public const TWO_FACTOR_ALLOWED_PATHS = [
        '/settings/two-factor/setup',
        '/settings/two-factor/enable',
        '/settings/two-factor/disable',
        '/logout',
    ];
    /**
     * Begin the PHP session if it has not already been started. Called before
     * any session access so the session cookie is set consistently.
     */
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // No session yet but a valid remember-me cookie exists: silently
        // restore the login so a closed-then-reopened browser stays signed
        // in (the actual "remember me" behaviour).
        if (!isset($_SESSION['user_id'])) {
            self::restoreRememberedLogin();
        }

        if (isset($_SESSION['user_id'])) {
            // Admins get a shorter idle timeout unless they opted to stay
            // signed in via "remember me" at login. Non-admin sessions keep
            // the general idle window. Read the role directly from the DB
            // (via a static helper) instead of isAdmin(), which would recurse
            // back into start().
            $userId = (int) $_SESSION['user_id'];
            $remember = !empty($_SESSION['remember_me']);

            if ($remember) {
                $timeout = max(300, (int) config('app.auth.admin_remember_seconds', 604800));
            } elseif (in_array(self::userRole($userId), self::ADMIN_ROLES, true)) {
                $timeout = max(300, (int) config('app.auth.admin_idle_seconds', 1800));
            } else {
                $timeout = max(300, (int) config('app.auth.session_idle_seconds', 43200));
            }

            $lastActivity = (int) ($_SESSION['last_activity_at'] ?? 0);
            if ($lastActivity > 0 && $lastActivity + $timeout < time()) {
                self::revokeSession();
                return;
            }
            $_SESSION['last_activity_at'] = time();
        }
    }

    /**
     * The role of a user by id, or null when the row does not exist. Used in
     * start() to pick an admin timeout without recursing through isAdmin().
     */
    private static function userRole(int $userId): ?string
    {
        if (self::$userCache !== null && (int) self::$userCache['id'] === $userId) {
            return (string) (self::$userCache['role'] ?? 'user');
        }

        $row = User::find($userId);

        return $row !== null ? (string) ($row['role'] ?? 'user') : null;
    }

    /**
     * Verify an email/password pair. Returns true on success, false on a
     * bad credential, or a message string when the user is locked out by too
     * many recent failures. Successful logins clear the attempt history.
     *
     * When the account has two-factor authentication enabled the user is NOT
     * fully logged in; instead a "pending two-factor" state is stored and the
     * caller must complete Auth::completeTwoFactor() with a valid TOTP code.
     * Returns the string '2fa' in that case.
     */
    public static function attempt(string $email, string $password, string $ip, bool $remember = false)
    {
        if (self::tooManyAttempts($email, $ip)) {
            return 'Too many failed attempts. Please try again later.';
        }

        $user = User::findByEmail($email);

        if ($user !== null && password_verify($password, $user['password_hash'])) {
            if ((isset($user['status']) && $user['status'] !== 'active')) {
                LoginAttempt::record($email, $ip);

                return 'This account has been suspended.';
            }

            LoginAttempt::clear($email, $ip);

            // Two-factor accounts require a second step before the session is
            // established. Credentials are validated and the throttling reset,
            // but login completes only after a valid TOTP code is supplied.
            if (!empty($user['totp_enabled'])) {
                $_SESSION['2fa_pending_user_id'] = (int) $user['id'];
                $_SESSION['2fa_remember'] = $remember ? 1 : 0;
                $_SESSION['2fa_pending_at'] = time();
                self::start();

                return '2fa';
            }

            self::loginUser((int) $user['id'], $remember);

            return true;
        }

        LoginAttempt::record($email, $ip);

        return false;
    }

    /**
     * Whether the current request is mid-way through a two-factor login.
     */
    public static function twoFactorPending(): bool
    {
        self::start();

        // The two-factor step must be completed within a short window.
        if (isset($_SESSION['2fa_pending_user_id'])) {
            $pendingAt = (int) ($_SESSION['2fa_pending_at'] ?? 0);
            if ($pendingAt > 0 && time() - $pendingAt > 300) {
                unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at'], $_SESSION['2fa_remember']);
                return false;
            }
        }

        return isset($_SESSION['2fa_pending_user_id']);
    }

    /**
     * Drop a pending two-factor login (used on lockout/abandon).
     */
    public static function clearTwoFactorPending(): void
    {
        self::start();

        unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at'], $_SESSION['2fa_remember'], $_SESSION['2fa_attempts']);
    }

    /**
     * The user id awaiting a two-factor code, or null.
     */
    public static function twoFactorPendingUserId(): ?int
    {
        self::start();

        return isset($_SESSION['2fa_pending_user_id'])
            ? (int) $_SESSION['2fa_pending_user_id']
            : null;
    }

    /**
     * Verify a TOTP code for the pending two-factor login and, on success,
     * establish the session. Returns true on success, false on a bad code.
     */
    public static function completeTwoFactor(string $code, bool $remember = false): bool
    {
        $userId = self::twoFactorPendingUserId();

        if ($userId === null) {
            return false;
        }

        $user = User::find($userId);

        if ($user === null || empty($user['totp_enabled']) || empty($user['totp_secret'])) {
            unset($_SESSION['2fa_pending_user_id']);

            return false;
        }

        $step = \App\Core\Totp::verifyStep((string) $user['totp_secret'], $code);

        if ($step === null || !self::totpStepAccepted($user['totp_last_step'] ?? null, $step)) {
            return false;
        }

        // Spend the step: the same code (or an earlier one, still inside its
        // 90s window) must never log in twice.
        \App\Core\Database::run('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $userId]);

        unset($_SESSION['2fa_pending_user_id']);
        $remember = $remember || !empty($_SESSION['2fa_remember']);
        unset($_SESSION['2fa_remember']);
        self::loginUser($userId, $remember);

        return true;
    }

    /**
     * A TOTP time-step may be spent once. The code is valid for one step
     * either side of now, so without this a code observed once - shoulder-
     * surfed, phished, or read out of a log - could log in again for up to
     * 90 seconds. A missing/zero last step means "never used".
     */
    public static function totpStepAccepted(?string $lastStep, int $step): bool
    {
        $last = $lastStep === null ? null : (int) $lastStep;

        return $last === null || $last <= 0 || $step > $last;
    }

    /**
     * Mark a user as logged in: regenerate the session id to prevent session
     * fixation, then store the user id in the session. When $remember is true
     * the session is exempt from the shorter admin idle timeout.
     */
    public static function loginUser(int $userId, bool $remember = false): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['last_activity_at'] = time();
        $_SESSION['remember_me'] = $remember ? 1 : 0;

        // A new session id is not enough: the CSRF token survives the
        // session regeneration, so a token captured before the login would
        // still work after it. The token is rotated with the privileges.
        Csrf::rotate();

        $row = User::find($userId);
        $_SESSION['session_version'] = (int) ($row['session_version'] ?? 0);

        \App\Core\Database::run(
            'UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$userId]
        );

        if ($remember) {
            self::issueRememberCookie($userId);
        }

        UserActivity::record($userId, UserActivity::ACTION_LOGIN, null, null, self::clientIp());
    }

    /**
     * Store a fresh selector:validator pair for persistent login and set the
     * long-lived secure cookie. Only the SHA-256 validator hash is stored.
     */
    private static function issueRememberCookie(int $userId): void
    {
        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $expires   = time() + self::REMEMBER_DAYS * 86400;

        Database::run(
            'INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at, created_at)
             VALUES (?, ?, ?, FROM_UNIXTIME(?), CURRENT_TIMESTAMP)',
            [$userId, $selector, hash('sha256', $validator), $expires]
        );

        $path = rtrim((string) config('app.base_path'), '/') ?: '/';
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        setcookie(self::REMEMBER_COOKIE, $selector . ':' . $validator, [
            'expires' => $expires,
            'path' => $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * When a remember-me cookie is present and valid, restore the login
     * without credentials. Rotates the token on each successful use and
     * silently drops invalid/expired cookies.
     */
    private static function restoreRememberedLogin(): void
    {
        if (empty($_COOKIE[self::REMEMBER_COOKIE])) {
            return;
        }

        $pair = explode(':', (string) $_COOKIE[self::REMEMBER_COOKIE], 2);
        if (count($pair) !== 2 || !preg_match('/\A[a-f0-9]{32}\z/', $pair[0]) || !preg_match('/\A[a-f0-9]{64}\z/', $pair[1])) {
            self::clearRememberCookie();
            return;
        }

        [$selector, $validator] = $pair;
        $row = Database::run(
            'SELECT * FROM remember_tokens WHERE selector = ? LIMIT 1',
            [$selector]
        )->fetch();

        if ($row === false
            || strtotime((string) $row['expires_at']) < time()
            || !hash_equals((string) $row['validator_hash'], hash('sha256', $validator))) {
            Database::run('DELETE FROM remember_tokens WHERE selector = ?', [$selector]);
            self::clearRememberCookie();
            return;
        }

        $user = User::find((int) $row['user_id']);
        if ($user === null || (isset($user['status']) && $user['status'] !== 'active')) {
            Database::run('DELETE FROM remember_tokens WHERE selector = ?', [$selector]);
            self::clearRememberCookie();
            return;
        }

        // Rotate: the used token is consumed here; loginUser(..., true)
        // below issues a fresh one for the new session.
        Database::run('DELETE FROM remember_tokens WHERE id = ?', [(int) $row['id']]);

        self::loginUser((int) $row['user_id'], true);
    }

    private static function clearRememberCookie(): void
    {
        $path = rtrim((string) config('app.base_path'), '/') ?: '/';
        setcookie(self::REMEMBER_COOKIE, '', ['expires' => 1, 'path' => $path, 'httponly' => true, 'samesite' => 'Lax']);
    }

    /**
     * Kill the current session completely: used when an account is
     * suspended, its session version bumped ("log out everywhere"), or the
     * user signs out.
     */
    public static function revokeSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        unset($_SESSION['user_id'], $_SESSION['impersonator_id'], $_SESSION['session_version'], $_SESSION['last_activity_at']);
        self::$userCache = null;
        session_regenerate_id(true);
        // The token of the session that just ended must not work in the
        // next one.
        Csrf::rotate();
    }

    /**
     * Whether the current request is authenticated.
     */
    public static function check(): bool
    {
        self::start();

        return isset($_SESSION['user_id']);
    }

    private static ?array $userCache = null;
    /** Request-scope cache of active subscription rows by user id. */
    private static array $activeSubCache = [];

    private static function activeSubscriptionFor(int $userId): ?array
    {
        if (!array_key_exists($userId, self::$activeSubCache)) {
            self::$activeSubCache[$userId] = Subscription::activeFor($userId);
        }

        return self::$activeSubCache[$userId];
    }

    /**
     * The logged-in user row (fresh from the database) or null if anonymous.
     * Cached for the request to avoid repeated DB hits.
     */
    public static function user(): ?array
    {
        self::start();

        if (!isset($_SESSION['user_id'])) {
            return null;
        }

        if (self::$userCache === null) {
            $row = User::find((int) $_SESSION['user_id']);

            // Suspended accounts, and sessions issued before a "log out
            // everywhere" bump, are logged out on their very next request.
            if ($row === null
                || (isset($row['status']) && $row['status'] !== 'active')
                || !isset($_SESSION['session_version'])
                || (int) $_SESSION['session_version'] !== (int) ($row['session_version'] ?? 0)) {
                self::revokeSession();

                return null;
            }

            self::$userCache = $row;

            // Presence tracking: refresh last_seen_at at most every 5
            // minutes so the "Logged In Members" stat reflects currently
            // active sessions instead of anyone who has ever logged in.
            $seen = strtotime((string) ($row['last_seen_at'] ?? ''));
            if ($seen === false || $seen < time() - 300) {
                Database::run(
                    'UPDATE users SET last_seen_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [(int) $row['id']]
                );
                self::$userCache['last_seen_at'] = date('Y-m-d H:i:s');
            }
        }

        return self::$userCache;
    }

    /**
     * Whether the current user has the admin role.
     */
    public static function isAdmin(): bool
    {
        $user = self::user();

        return $user !== null && in_array($user['role'], self::ADMIN_ROLES, true);
    }

    /** Whether an arbitrary user ROW (not the session user) has an admin role. */
    public static function isAdminRole(array $user): bool
    {
        return in_array((string) ($user['role'] ?? ''), self::ADMIN_ROLES, true);
    }

    public static function isSuperAdmin(): bool
    {
        $user = self::user();

        return $user !== null && ($user['role'] ?? '') === 'super_admin';
    }

    /**
     * Whether this account's role is one that must use two-factor.
     *
     * REQUIRE_2FA=false in .env is the break-glass switch: an operator who is
     * locked out (lost phone, never enrolled) turns the requirement off
     * without a code change, signs in, enrols, and removes the line again.
     * The enrolment page keeps working either way.
     */
    public static function requiresTwoFactor(array $user): bool
    {
        if (in_array(strtolower(trim((string) env_value('REQUIRE_2FA', '1'))), ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return in_array((string) ($user['role'] ?? ''), self::REQUIRED_2FA_ROLES, true);
    }

    /**
     * Whether the SIGNED-IN account still has to enrol in two-factor. False
     * for members, and false for a privileged account that already enrolled.
     */
    public static function needsTwoFactorSetup(): bool
    {
        $user = self::user();

        if ($user === null || !self::requiresTwoFactor($user)) {
            return false;
        }

        return empty($user['totp_enabled']);
    }

    /**
     * Block a privileged account that has not enrolled in two-factor yet.
     *
     * Called from the base controller for every request. The account stays
     * signed in (so the enrolment page is reachable); every other path,
     * including the whole admin panel, redirects to the setup page. Only the
     * enrolment endpoints and logout are allowed through.
     *
     * Static assets never reach PHP, and API controllers authenticate with
     * tokens instead of a session, so neither is affected.
     */
    public static function enforceTwoFactor(string $path): void
    {
        if (!self::needsTwoFactorSetup()) {
            return;
        }

        $clean = '/' . ltrim((string) parse_url($path, PHP_URL_PATH), '/');

        foreach (self::TWO_FACTOR_ALLOWED_PATHS as $allowed) {
            if ($clean === $allowed || str_starts_with($clean, $allowed . '/')) {
                return;
            }
        }

        if (!headers_sent()) {
            header('Location: ' . url('/settings/two-factor/setup?required=1'), true, 303);
        }

        exit;
    }

    /**
     * Whether the signed-in account holds a permission.
     *
     * The answer comes from PermissionMap, which layers the super admin's
     * stored role/account assignments over the PERMISSIONS defaults above and
     * re-checks the locked permissions on the way out. The defaults are never
     * written to by the assignment screen, so an untouched install behaves
     * exactly as it did before that screen existed.
     */
    public static function can(string $permission): bool
    {
        $user = self::user();
        if ($user === null || !self::isAdmin()) return false;

        return \App\Models\PermissionMap::allows($user, $permission);
    }

    public static function requirePermission(string $permission): void
    {
        if (!self::check()) {
            header('Location: ' . url('/admin'));
            exit;
        }
        if (!self::can($permission)) {
            Flash::set('error', 'You do not have permission to do that.');
            header('Location: ' . url('/admin'));
            exit;
        }
    }

    /** Require the super-admin role for highly sensitive content controls. */
    public static function requireSuperAdmin(): void
    {
        if (!self::check()) {
            header('Location: ' . url('/admin'));
            exit;
        }

        $user = self::user();
        if (($user['role'] ?? '') !== 'super_admin') {
            Flash::set('error', 'Only super administrators can manage secret galleries.');
            header('Location: ' . url('/admin'));
            exit;
        }
    }

    /**
     * Where a logged-in user lands after login.
     *
     * The Wall, for EVERY account - admins included. It is the member's home,
     * and the owner should see what a member sees when they arrive. The admin
     * console is one link away in the rail, /admin still works when typed,
     * and the admin login form (POST /admin) still returns to /admin.
     */
    public static function homePath(): string
    {
        return '/wall';
    }

    /**
     * Whether the current user has a usable paid subscription. Admins always
     * count as members so the admin role itself grants access.
     */
    public static function hasActiveSubscription(): bool
    {
        $user = self::user();

        if ($user === null) {
            return false;
        }

        if (self::isAdmin()) {
            return true;
        }

        // The memoised row, not a fresh join: this is called four times on
        // every member page (the nav, the controller and the layout).
        return self::activeSubscriptionFor((int) $user['id']) !== null;
    }

    public static function canUseCustomTheme(): bool
    {
        if (self::isAdmin()) {
            return true;
        }

        $user = self::user();
        if ($user === null) return false;
        $active = self::activeSubscriptionFor((int) $user['id']);
        return $active !== null && (int) ($active['plan_level'] ?? 0) >= 3;
    }

    /**
     * Guard for member-only pages: redirects users without a usable
     * subscription to the membership page so they can see the available
     * plans. Anonymous visitors are sent to the login page.
     */
    public static function requireSubscription(): void
    {
        self::start();

        if (!isset($_SESSION['user_id'])) {
            header('Location: ' . url('/login'));
            exit;
        }

        if (!self::hasActiveSubscription()) {
            Flash::set('error', 'A membership is required to view that content.');
            header('Location: ' . url('/membership'));
            exit;
        }
    }

    /**
     * Whether the current user's active membership reaches at least the given
     * plan level. Admins always count as the highest level.
     */
    public static function hasMembershipLevel(int $level): bool
    {
        $user = self::user();

        if ($user === null) {
            return false;
        }

        if (self::isAdmin()) {
            return true;
        }

        return Subscription::hasMinLevel((int) $user['id'], $level);
    }

    /**
     * The highest gallery membership level this user may view. Free accounts
     * (and guests) only see level-0 content; members reach their plan level;
     * admins see everything. Used to filter gallery listings.
     */
    public static function effectiveLevel(): int
    {
        $user = self::user();

        if ($user === null) {
            return 0;
        }

        if (self::isAdmin()) {
            return PHP_INT_MAX;
        }

        $active = self::activeSubscriptionFor((int) $user['id']);

        return $active !== null ? (int) $active['plan_level'] : 0;
    }

    /**
     * Guard for content gated by a gallery's minimum membership level. Level 0
     * content is free for any logged-in user; higher levels require a
     * subscription that reaches that level. Anonymous visitors go to login.
     */
    public static function requireGalleryLevel(int $minLevel, string $message): void
    {
        self::start();

        if (!isset($_SESSION['user_id'])) {
            header('Location: ' . url('/login'));
            exit;
        }

        if ($minLevel <= 0) {
            return;
        }

        if (!self::hasMembershipLevel($minLevel)) {
            Flash::set('error', $message);
            header('Location: ' . url('/membership'));
            exit;
        }
    }

    /**
     * Guard for actions that need a membership of at least the given plan
     * level: users who do not qualify are redirected to the membership page
     * with the given message. Anonymous visitors go to the login page.
     */
    public static function requireMembershipLevel(int $level, string $message): void
    {
        self::start();

        if (!isset($_SESSION['user_id'])) {
            header('Location: ' . url('/login'));
            exit;
        }

        if (!self::hasMembershipLevel($level)) {
            Flash::set('error', $message);
            header('Location: ' . url('/membership'));
            exit;
        }
    }

    /**
     * Guard for user pages: redirect anonymous visitors to the login page. An
     * optional return target is remembered in the session so a successful
     * login returns the guest to where they were heading (by default the
     * current request URI, captured only for GET requests — POST payloads are
     * never replayed).
     */
    public static function requireLogin(?string $returnTo = null): void
    {
        if (self::check()) {
            return;
        }

        if ($returnTo !== null && $returnTo !== '') {
            $_SESSION['redirect_to'] = $returnTo;
        } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $path  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
            $query = $_SERVER['QUERY_STRING'] ?? '';
            $_SESSION['redirect_to'] = $path . ($query !== '' ? '?' . $query : '');
        }

        header('Location: ' . url('/login'));
        exit;
    }

    /** Require a logged-in member and return their user row (redirects to login). */
    public static function requireUser(): array
    {
        self::requireLogin();

        return self::user() ?? [];
    }

    /**
     * Guard for admin pages: requires an authenticated admin, otherwise
     * redirect to the admin login page (with a flash message when a plain
     * user tries to access admin functionality).
     */
    public static function requireAdmin(): void
    {
        if (!self::check()) {
            header('Location: ' . url('/admin'));
            exit;
        }

        if (!self::isAdmin()) {
            Flash::set('error', 'You do not have permission to do that.');
            header('Location: ' . url('/login'));
            exit;
        }
    }

    /**
     * Change a user's password after confirming the current password is
     * correct. Returns null on success or an error message to display.
     */
    public static function changePassword(int $userId, string $current, string $new): ?string
    {
        $user = User::find($userId);

        if ($user === null || !password_verify($current, $user['password_hash'])) {
            return 'Current password is incorrect.';
        }

        $policyError = self::passwordError($new, (string) ($user['email'] ?? ''));
        if ($policyError !== null) {
            return $policyError;
        }

        User::updatePassword($userId, password_hash($new, PASSWORD_DEFAULT));
        self::logoutEverywhere($userId);
        $_SESSION['session_version'] = (int) (User::find($userId)['session_version'] ?? 0);

        try {
            \App\Models\AuditLog::record($userId, 'update', 'user_password', $userId, 'Changed account password');
        } catch (\Throwable $exception) {
            error_log('[auth] password audit failed: ' . $exception->getMessage());
        }

        return null;
    }

    /**
     * Central password policy: at least 8 chars, no longer than bcrypt's
     * 72-byte truncation limit, must not equal/contain the account email, and
     * must not be a trivially common password.
     */
    public static function passwordError(string $password, string $email = ''): ?string
    {
        if (strlen($password) < 8) {
            return 'Password must be at least 8 characters.';
        }

        if (strlen($password) > 72) {
            return 'Password must be 72 characters or fewer.';
        }

        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail !== '' && $normalizedEmail !== '@' && stripos($password, $normalizedEmail) !== false) {
            return 'Password must not contain your email address.';
        }

        $common = [
            'password', 'password1', 'password123', '12345678', '123456789',
            '1234567890', 'qwerty123', 'qwertyuiop', 'letmein', 'welcome1',
            'admin123', 'changeme', 'iloveyou', '11111111', 'abc12345',
        ];
        if (in_array(strtolower($password), $common, true)) {
            return 'That password is too common. Please choose a stronger one.';
        }

        return null;
    }

    /**
     * End the session completely so a logged-out user has no lingering state.
     */
    public static function logout(): void
    {
        self::start();

        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;

        if ($userId > 0) {
            Database::run('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);
        }

        self::clearRememberCookie();

        UserActivity::record($userId, UserActivity::ACTION_LOGOUT, null, null, self::clientIp());

        $_SESSION = [];
        session_destroy();
    }

    /**
     * Best-effort client IP for activity recording. Mirrors Request::ip()
     * but keeps Auth decoupled from the Request object.
     */
    private static function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /**
     * Step-up gates: sensitive actions (checkout, impersonation, payment
     * entries) require a FRESH password confirmation recorded on the session.
     * Returns true while the last confirmation is under the TTL.
     */
    public static function recentlyAuthenticated(int $ttl = 1800): bool
    {
        if (!self::check()) {
            return false;
        }

        $at = (int) ($_SESSION['step_up_at'] ?? 0);

        return $at > 0 && (time() - $at) <= $ttl;
    }

    /**
     * Record that the current session just passed a password confirmation.
     */
    public static function markReauthenticated(): void
    {
        $_SESSION['step_up_at'] = time();
        // The step-up raised the session's privileges (it can now change
        // the password, the email, the subscription), so the token that
        // was floating around before the confirmation is retired.
        Csrf::rotate();
    }

    /**
     * Re-check a user's password directly (used by the step-up gate, so it
     * works even when the account also uses TOTP - the password must always
     * be re-entered on its own).
     */
    public static function verifyPassword(int $userId, string $password): bool
    {
        $user = User::find($userId);

        return $user !== null && password_verify($password, (string) ($user['password_hash'] ?? ''));
    }

    /** Invalidate every session for one account, including the current one. */
    public static function logoutEverywhere(int $userId): void
    {
        Database::run('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
        Database::run('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);
    }

    /**
     * Rate-limit brute-force login attempts: true when the number of recent
     * failures for this email or IP has reached the configured maximum.
     */
    /**
     * Lockout rules within the configured window:
     *  - the same email+ip pair after login_max_attempts failures,
     *  - one IP hammering many accounts: 3x that threshold for the IP alone,
     *  - a distributed attack on one account: 3x threshold per email alone.
     */
    private static function tooManyAttempts(string $email, string $ip): bool
    {
        $config   = require __DIR__ . '/../../config/app.php';
        $cutoff   = date('Y-m-d H:i:s', time() - $config['auth']['login_window_seconds']);
        $max      = (int) $config['auth']['login_max_attempts'];

        if (LoginAttempt::recentCount($email, $ip, $cutoff) >= $max) {
            return true;
        }

        return (int) Database::run(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?',
            [$ip, $cutoff]
        )->fetchColumn() >= $max * 3
            || (int) Database::run(
                'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at >= ?',
                [$email, $cutoff]
            )->fetchColumn() >= $max * 3;
    }
}
