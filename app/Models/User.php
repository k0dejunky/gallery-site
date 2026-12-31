<?php

namespace App\Models;

use App\Core\Database;

/**
 * Data access for user accounts. Passwords are always stored as bcrypt
 * hashes, never plaintext.
 */
class User
{
    /**
     * Look up a user by login email (used during authentication).
     */
    public static function findByEmail(string $email): ?array
    {
        $user = Database::run(
            'SELECT * FROM users WHERE email = ? LIMIT 1',
            [$email]
        )->fetch();

        return $user ?: null;
    }

    /**
     * Look up a user by id (used for the current session's user).
     */
    public static function find(int $id): ?array
    {
        $user = Database::run(
            'SELECT * FROM users WHERE id = ? LIMIT 1',
            [$id]
        )->fetch();

        return $user ?: null;
    }

    /**
     * Every account (without password hashes) for the admin user list, each
     * annotated with its latest membership status and plan.
     */
    public static function all(
        string $search = '',
        string $flag = '',
        string $status = '',
        string $role = '',
        string $sortBy = 'created_at',
        string $sortDir = 'ASC',
        int $limit = 50,
        int $offset = 0
    ): array {
        $whitelist = ['email', 'created_at', 'role', 'status'];
        if (!in_array($sortBy, $whitelist, true)) {
            $sortBy = 'created_at';
        }
        $sortDir = strtoupper($sortDir) === 'DESC' ? 'DESC' : 'ASC';

        $where  = [];
        $params = [];

        if ($search !== '') {
            $where[]  = 'u.email LIKE ?';
            $params[] = '%' . $search . '%';
        }
        if ($flag !== '') {
            $where[]  = 'u.flag = ?';
            $params[] = $flag;
        }
        if ($status !== '') {
            $where[]  = 'u.status = ?';
            $params[] = $status;
        }
        if ($role !== '') {
            $where[]  = 'u.role = ?';
            $params[] = $role;
        }

        $sql = 'SELECT u.id, u.email, u.role, u.created_at, u.last_login_at, u.status,
                       u.signup_trial_link_id, u.signup_trial_code,
                       u.signup_source_link_id, u.utm_source, u.utm_campaign,
                       tl.name AS traffic_link_name,
                       s.status AS sub_status, p.name AS sub_plan
                FROM users u
                LEFT JOIN traffic_links tl ON tl.id = u.signup_source_link_id
                LEFT JOIN subscriptions s ON s.id = (
                    SELECT MAX(s2.id) FROM subscriptions s2 WHERE s2.user_id = u.id
                )
                LEFT JOIN plans p ON p.id = s.plan_id';

        // A deleted (anonymised) account is not in the list any more.
        $where[] = 'u.deleted_at IS NULL';

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY u.' . $sortBy . ' ' . $sortDir;
        $sql .= ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;

        return Database::run($sql, $params)->fetchAll();
    }

    /** Active user accounts for the secret-gallery allow-list selector. */
    public static function allForGalleryAccess(): array
    {
        return Database::run(
            "SELECT id, email FROM users WHERE status = 'active' AND role = 'user' ORDER BY email"
        )->fetchAll();
    }

    /**
     * Register a new account with a bcrypt-hashed password.
     */
    public static function create(string $email, string $password, string $role, ?string $dateOfBirth = null): bool
    {
        Database::run(
            'INSERT INTO users (email, password_hash, role, date_of_birth) VALUES (?, ?, ?, ?)',
            [$email, password_hash($password, PASSWORD_DEFAULT), $role, $dateOfBirth ?: null]
        );

        return true;
    }

    /**
     * Record the trial link a signup came from. The subscription's
     * TRIAL-... reference is random, so without this the admin cannot tell
     * which admin-generated link (and therefore which level/days/campaign)
     * granted the trial.
     */
    public static function recordTrialSource(int $userId, int $linkId, string $code): void
    {
        if ($userId <= 0) {
            return;
        }

        Database::run(
            'UPDATE users SET signup_trial_link_id = ?, signup_trial_code = ? WHERE id = ?',
            [
                $linkId > 0 ? $linkId : null,
                $code !== '' ? mb_substr(trim($code), 0, 24) : null,
                $userId,
            ]
        );
    }

    /**
     * The member's personal referral code (created on first use). Used by
     * /go/{code} to attribute signups to the referrer.
     */
    public static function referralCode(int $userId): string
    {
        $existing = (string) Database::run(
            'SELECT referral_code FROM users WHERE id = ? LIMIT 1',
            [$userId]
        )->fetchColumn();

        if ($existing !== '') {
            return $existing;
        }

        do {
            $code = strtolower(bin2hex(random_bytes(6))); // 12 hex chars
            $taken = (int) Database::run(
                'SELECT COUNT(*) FROM users WHERE referral_code = ?',
                [$code]
            )->fetchColumn();
        } while ($taken > 0);

        Database::run(
            'UPDATE users SET referral_code = ? WHERE id = ? AND referral_code IS NULL',
            [$code, $userId]
        );

        return $code;
    }

    /**
     * Resolve a referral code to a user id, or null.
     */
    public static function findReferralUserId(string $code): ?int
    {
        $code = strtolower(trim($code));
        if ($code === '' || !preg_match('/^[a-f0-9]{12}$/', $code)) {
            return null;
        }

        $id = Database::run('SELECT id FROM users WHERE referral_code = ? LIMIT 1', [$code])->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Generate and store a new email verification token. The raw token is
     * returned only to the caller so it can be placed in the email link.
     */
    public static function createVerificationToken(int $id): string
    {
        $token = bin2hex(random_bytes(32));
        Database::run(
            'UPDATE users SET email_verification_token = ?, email_verified_at = NULL WHERE id = ?',
            [self::hashToken($token), $id]
        );

        return $token;
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Find an unverified user by token. Used tokens are removed by
     * markEmailVerified(); legacy accounts have no token and are unaffected.
     */
    public static function findByVerificationToken(string $token): ?array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return null;
        }

        // Match the SHA-256 hash first; fall back to a raw match so an
        // in-flight verification email works during the transition to
        // hashed tokens.
        $user = Database::run(
            'SELECT * FROM users WHERE email_verification_token = ? AND email_verified_at IS NULL LIMIT 1',
            [self::hashToken($token)]
        )->fetch();

        if ($user === false) {
            $user = Database::run(
                'SELECT * FROM users WHERE email_verification_token = ? AND email_verified_at IS NULL LIMIT 1',
                [$token]
            )->fetch();
        }

        return $user ?: null;
    }

    /**
     * Consume a verification token and record the verification time.
     */
    public static function markEmailVerified(int $id): void
    {
        Database::run(
            'UPDATE users SET email_verified_at = CURRENT_TIMESTAMP, email_verification_token = NULL WHERE id = ?',
            [$id]
        );
    }

    /**
     * Delete an account.
     */
    /**
     * Delete an account WITHOUT destroying its history.
     *
     * subscriptions.user_id and purchases.user_id point at the account, so a
     * hard delete took the member's subscription history and every unlock
     * they had paid for with it. The account is anonymised and soft-deleted
     * instead: the personal data goes, the money stays, and the account
     * leaves every listing (the queries filter deleted_at).
     */
    public static function delete(int $id): void
    {
        $id = (int) $id;
        if ($id <= 0) {
            return;
        }

        Database::run(
            'UPDATE users
             SET email = ?, password_hash = ?, date_of_birth = NULL,
                 age_verified = 0, age_verified_at = NULL, email_verified_at = NULL,
                 email_verification_token = NULL, status = \'suspended\',
                 session_version = session_version + 1, deleted_at = CURRENT_TIMESTAMP
             WHERE id = ?',
            [
                'deleted-' . $id . '-' . bin2hex(random_bytes(6)) . '@deleted.invalid',
                password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                $id,
            ]
        );
    }

    /**
     * Update a user's core fields and optional billing/age-verification data.
     */
    public static function updateProfile(
        int $id,
        string $email,
        string $role,
        ?string $dateOfBirth,
        bool $ageVerified,
        ?string $billingFirstName,
        ?string $billingLastName,
        ?string $billingAddress1,
        ?string $billingAddress2,
        ?string $billingCity,
        ?string $billingState,
        ?string $billingZip,
        ?string $billingCountry
    ): void {
        Database::run(
            'UPDATE users
             SET email = ?, role = ?, date_of_birth = ?, age_verified = ?,
                 billing_first_name = ?, billing_last_name = ?,
                 billing_address_line1 = ?, billing_address_line2 = ?,
                 billing_city = ?, billing_state = ?, billing_zip = ?, billing_country = ?
             WHERE id = ?',
            [$email, $role, $dateOfBirth ?: null, $ageVerified ? 1 : 0,
             $billingFirstName ?: null, $billingLastName ?: null,
             $billingAddress1 ?: null, $billingAddress2 ?: null,
             $billingCity ?: null, $billingState ?: null, $billingZip ?: null, $billingCountry ?: null,
             $id]
        );
    }

    /**
     * Count admin accounts, so the app can prevent deleting the last admin.
     */
    public static function countAdmins(): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM users WHERE deleted_at IS NULL
               AND role IN (\'super_admin\', \'admin\', \'editor\', \'moderator\', \'viewer\')',
            []
        )->fetchColumn();
    }

    /**
     * Persist a new password hash (the caller hashes the plaintext).
     */
    public static function updatePassword(int $id, string $hash): void
    {
        Database::run(
            'UPDATE users SET password_hash = ? WHERE id = ?',
            [$hash, $id]
        );
    }

    /**
     * Store the selected site theme preset for a user, or clear it to use the default.
     */
    public static function updateThemePreset(int $id, ?string $slug): void
    {
        Database::run(
            'UPDATE users SET theme_preset = ? WHERE id = ?',
            [$slug ?: null, $id]
        );
    }

    /** Update only member-editable billing/name details. */
    public static function updateBillingProfile(int $id, ?string $firstName, ?string $lastName, ?string $address1, ?string $address2, ?string $city, ?string $state, ?string $zip, ?string $country): void
    {
        Database::run(
            'UPDATE users SET billing_first_name = ?, billing_last_name = ?, billing_address_line1 = ?, billing_address_line2 = ?, billing_city = ?, billing_state = ?, billing_zip = ?, billing_country = ? WHERE id = ?',
            [$firstName ?: null, $lastName ?: null, $address1 ?: null, $address2 ?: null, $city ?: null, $state ?: null, $zip ?: null, $country ?: null, $id]
        );
    }

    /**
     * Persist a TOTP secret for a user. The secret is generated and shown
     * exactly once before two-factor is enabled; enabling records it.
     */
    public static function setTotpSecret(int $id, string $secret): void
    {
        Database::run(
            'UPDATE users SET totp_secret = ?, totp_enabled = 0, totp_verified_at = NULL WHERE id = ?',
            [$secret, $id]
        );
    }

    /**
     * Enable two-factor for a user once their code has been verified.
     */
    public static function enableTotp(int $id): void
    {
        Database::run(
            'UPDATE users SET totp_enabled = 1, totp_verified_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$id]
        );
    }

    /**
     * Disable two-factor for a user, clearing the stored secret.
     */
    public static function disableTotp(int $id): void
    {
        Database::run(
            'UPDATE users SET totp_enabled = 0, totp_secret = NULL, totp_verified_at = NULL WHERE id = ?',
            [$id]
        );
    }

    /**
     * Number of users with a given status value.
     */
    public static function countByStatus(string $status): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM users WHERE status = ? AND deleted_at IS NULL',
            [$status]
        )->fetchColumn();
    }

    /**
     * Everything this account has actually paid the site.
     *
     * Subscription money comes from the subscription_charges ledger (the
     * initial payment and every renewal), NOT from the subscription row:
     * a row only carries its first price_paid, so a member who renewed twice
     * on a $20 plan showed $20 spent instead of $60. The ledger also keeps
     * counting after a membership expires or is cancelled.
     *
     * A subscription row with no ledger charges (a manually granted
     * membership, or legacy data created before migration 104) still falls
     * back to its recorded paid amount. Trials and pending checkouts count
     * zero (paidAmountSql()).
     *
     * One-off purchases (PPV unlocks, tips, gifts) count only where money
     * actually moved (Purchase::REVENUE_GATEWAYS) and the purchase settled:
     * an offline tip or a disputed/refunded charge is not revenue.
     */
    public static function lifetimeRevenue(int $userId): float
    {
        $subscriptionCharges = (float) Database::run(
            'SELECT COALESCE(SUM(amount), 0)
             FROM subscription_charges
             WHERE user_id = ?',
            [$userId]
        )->fetchColumn();

        $legacySubscriptions = (float) Database::run(
            'SELECT COALESCE(SUM(' . Subscription::paidAmountSql() . '), 0)
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.user_id = ?
               AND s.status IN (\'active\', \'cancelled\', \'expired\', \'past_due\')
               AND NOT EXISTS (
                   SELECT 1 FROM subscription_charges c WHERE c.subscription_id = s.id
               )',
            [$userId]
        )->fetchColumn();

        $gateways = Purchase::REVENUE_GATEWAYS;
        $marks    = implode(',', array_fill(0, count($gateways), '?'));
        $purchases = (float) Database::run(
            "SELECT COALESCE(SUM(amount), 0)
             FROM purchases
             WHERE user_id = ?
               AND status IN ('paid', 'granted')
               AND gateway IN ($marks)",
            array_merge([$userId], $gateways)
        )->fetchColumn();

        return round($subscriptionCharges + $legacySubscriptions + $purchases, 2);
    }
}
