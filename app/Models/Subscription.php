<?php

namespace App\Models;

use App\Core\Database;

/**
 * Data access for subscriptions. A subscription ties a user to a plan and
 * tracks whether it is active, pending approval, cancelled or expired.
 * Payments are manual/placeholder for now, so an admin approves each one.
 */
class Subscription
{
    /**
     * SQL fragment for a usable subscription on the given alias: active or
     * cancelled and, when an expiry is stored, still in the future. Single
     * source of truth for every eligibility query (membership access, chat
     * eligibility, email recipients) so a drift here cannot grant or revoke
     * access inconsistently across features.
     */
    public static function activeWhere(string $alias = 's'): string
    {
        // A PAST DUE subscription keeps its access for a grace period. The
        // Braintree webhook has always said "flag but don't cancel - give a
        // grace period", but there was no grace period: the flag was set and
        // the member lost their access on the first failed card, with no way
        // to fix the card. The window is measured from past_due_at, so it
        // starts when the subscription went past due rather than whenever
        // the row was last touched.
        return "($alias.status IN ('active', 'cancelled')"
            . " OR ($alias.status = 'past_due' AND $alias.past_due_at IS NOT NULL"
            . " AND $alias.past_due_at > DATE_SUB(NOW(), INTERVAL " . self::pastDueGraceDays() . " DAY)))"
            // A pause is not a status: while paused_until is ahead the row
            // grants nothing, whatever its status says.
            . " AND ($alias.paused_until IS NULL OR $alias.paused_until <= CURRENT_TIMESTAMP)"
            . " AND ($alias.expires_at IS NULL OR $alias.expires_at > CURRENT_TIMESTAMP)";
    }

    /**
     * How many days a past-due subscription keeps its access.
     *
     * Zero means no grace, which restores the old behaviour.
     */
    public static function pastDueGraceDays(): int
    {
        return max(0, (int) env_value('PAST_DUE_GRACE_DAYS', '7'));
    }

    /**
     * A subscription that never took money: a free trial or a checkout the
     * processor never confirmed. It grants access, but it is NOT revenue and
     * must never be priced at the plan's list price.
     *
     * @param array<string, mixed> $sub
     */
    public static function isFree(array $sub): bool
    {
        $ref = (string) ($sub['transaction_ref'] ?? '');

        return strpos($ref, 'TRIAL-') === 0 || strpos($ref, 'PENDING-') === 0;
    }

    /**
     * A free trial specifically (not an unconfirmed checkout).
     *
     * @param array<string, mixed> $sub
     */
    public static function isTrial(array $sub): bool
    {
        return strpos((string) ($sub['transaction_ref'] ?? ''), 'TRIAL-') === 0;
    }

    /**
     * SQL for "this row is not an unconfirmed checkout".
     *
     * NOT LIKE on a NULL reference is NULL, not TRUE, so a manually granted
     * subscription (transaction_ref NULL - real money an admin took outside
     * the site) used to vanish from every revenue query.
     */
    public static function notPendingSql(string $sub = 's'): string
    {
        return "({$sub}.transaction_ref IS NULL OR {$sub}.transaction_ref NOT LIKE 'PENDING-%')";
    }

    /**
     * SQL for "this row is not a free trial". NULL-safe for the same reason
     * as notPendingSql(): a manually granted membership has no reference.
     */
    public static function notTrialSql(string $sub = 's'): string
    {
        return "({$sub}.transaction_ref IS NULL OR {$sub}.transaction_ref NOT LIKE 'TRIAL-%')";
    }

    /**
     * SQL for a membership that counts as revenue: active, still in term,
     * paid (not a trial, not an unconfirmed checkout) and held by a REAL
     * member account.
     *
     * Staff and comp accounts (any role other than "user") are excluded so the
     * owner's own grants - a $999.99 lifetime comp on an admin account, for
     * example - do not inflate the revenue figures.
     */
    public static function paidMemberWhereSql(string $sub = 's', string $user = 'u'): string
    {
        return "({$sub}.status = 'active'"
            . " AND " . self::notTrialSql($sub)
            . " AND " . self::notPendingSql($sub)
            . " AND ({$sub}.expires_at IS NULL OR {$sub}.expires_at > CURRENT_TIMESTAMP)"
            . " AND {$user}.role = 'user'"
            . " AND {$user}.deleted_at IS NULL)";
    }

    /**
     * SQL for the memberships that count as MONTHLY RECURRING revenue: the
     * paid-member set above, billed monthly.
     *
     * The owner's definition (Nov 17 2026): monthly plans only. A yearly plan
     * does recur, but it is not part of the "monthly recurring" figure, and a
     * lifetime plan never recurs at all.
     */
    public static function recurringWhereSql(string $sub = 's', string $plan = 'p', string $user = 'u'): string
    {
        return '(' . self::paidMemberWhereSql($sub, $user)
            . " AND {$plan}.billing_cycle = 'monthly')";
    }

    /**
     * The recurring value of a subscription row, in SQL: what it pays per
     * month when it qualifies, 0 otherwise. Used where a LEFT JOIN means the
     * condition cannot live in the WHERE clause (the per-plan table).
     */
    public static function recurringValueSql(string $sub = 's', string $plan = 'p', string $user = 'u'): string
    {
        return 'CASE WHEN ' . self::recurringWhereSql($sub, $plan, $user)
            . ' THEN ' . self::paidAmountSql($sub, $plan) . ' ELSE 0 END';
    }

    /**
     * SQL for what a subscription actually charged, for the given aliases.
     *
     * price_paid is the truth; the plan price is only a fallback for rows
     * created before the column was recorded. A trial stores 0.00 and MUST
     * NOT fall back - that fallback is what made a free trial show (and
     * count) as the plan's price.
     */
    public static function paidAmountSql(string $sub = 's', string $plan = 'p'): string
    {
        return "CASE WHEN {$sub}.transaction_ref LIKE 'TRIAL-%'"
            . " OR {$sub}.transaction_ref LIKE 'PENDING-%' THEN 0"
            . " ELSE COALESCE(NULLIF({$sub}.price_paid, 0), {$plan}.price) END";
    }

    /**
     * What a subscription row charged, in PHP (mirrors paidAmountSql()).
     *
     * @param array<string, mixed> $sub
     */
    public static function paidAmount(array $sub, float $planPrice = 0.0): float
    {
        if (self::isFree($sub)) {
            return 0.0;
        }

        $paid = $sub['price_paid'] ?? null;
        if ($paid !== null && (float) $paid > 0) {
            return (float) $paid;
        }

        return $planPrice;
    }

    /**
     * When a past-due membership's grace window closes (null when the row is
     * not past due).
     *
     * The dunning emails and the membership page both quote this date, and
     * the housekeeping step that converts the row to the free tier uses the
     * same arithmetic, so the promise and the action cannot drift.
     *
     * @param array<string, mixed> $sub
     */
    public static function pastDueGraceEndsAt(array $sub): ?string
    {
        $at = $sub['past_due_at'] ?? null;
        if ($at === null || $at === '') {
            return null;
        }

        $ts = strtotime((string) $at);
        if ($ts === false) {
            return null;
        }

        return date('Y-m-d H:i:s', $ts + self::pastDueGraceDays() * 86400);
    }

    /**
     * End a paid term and leave the ACCOUNT on the free tier.
     *
     * The user's decision (2026-11-13): a failed payment must never hand the
     * member a cheaper PAID level for free. When the grace window closes the
     * membership simply stops being usable, which is exactly the free tier -
     * the account stays active, the login, favorites and free galleries stay,
     * and only the paid access ends.
     *
     * access_level is deliberately LEFT ALONE: the row is the one a later
     * successful payment revives (Subscription::renew), and a zeroed level
     * would revive them as an "active" member with no paid access.
     */
    public static function endPaidTerm(int $id): bool
    {
        $stmt = Database::run(
            "UPDATE subscriptions
             SET status = 'expired', expires_at = CURRENT_TIMESTAMP,
                 paused_at = NULL, paused_until = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ('active', 'past_due')",
            [$id]
        );

        return $stmt->rowCount() > 0;
    }

    /**
     * User ids holding a chat-eligible subscription (a plan flagged
     * can_chat). Shared by the chat feature, broadcasts and the operator
     * bridge so "who can chat" is decided in exactly one place.
     *
     * @return array<int, int>
     */
    public static function chatEligibleUserIds(): array
    {
        $rows = Database::run(
            'SELECT DISTINCT s.user_id
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE p.can_chat = 1 AND ' . self::activeWhere('s')
        )->fetchAll();

        return array_map('intval', array_column($rows, 'user_id'));
    }
    /**
     * Whether the given user currently has a usable subscription: an active
     * one whose expiry (if any) is still in the future.
     */
    public static function isActive(int $userId): bool
    {
        return self::activeFor($userId) !== null;
    }

    /**
     * The user's current subscription that grants access, or null when they
     * do not have usable access. A cancelled subscription still grants access
     * until its expiry date (the member already paid for that period); a
     * lifetime plan cancelled without a stored expiry loses access at cancel
     * time (its expires_at is set to "now").
     */
    public static function activeFor(int $userId): ?array
    {
        $row = Database::run(
            'SELECT s.*, p.name AS plan_name, p.billing_cycle AS billing_cycle,
                    COALESCE(s.access_level, p.level) AS plan_level
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.user_id = ?
               AND (s.status IN (?, ?)
                    OR (s.status = ? AND s.past_due_at IS NOT NULL
                        AND s.past_due_at > DATE_SUB(NOW(), INTERVAL ' . self::pastDueGraceDays() . ' DAY)))
               AND (s.paused_until IS NULL OR s.paused_until <= CURRENT_TIMESTAMP)
               AND (s.expires_at IS NULL OR s.expires_at > CURRENT_TIMESTAMP)
             ORDER BY s.id DESC
             LIMIT 1',
            [$userId, 'active', 'cancelled', 'past_due']
        )->fetch();

        return $row ?: null;
    }

    /**
     * The member's subscription that is paused right now, or null.
     *
     * This exists because activeFor() must say "no access" while a pause is
     * running, while the membership page still has to show the pause and its
     * resume button.
     */
    public static function pausedFor(int $userId): ?array
    {
        $row = Database::run(
            'SELECT s.*, p.name AS plan_name, p.billing_cycle AS billing_cycle,
                    COALESCE(s.access_level, p.level) AS plan_level
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.user_id = ?
               AND s.status = ?
               AND s.paused_until IS NOT NULL
               AND s.paused_until > CURRENT_TIMESTAMP
             ORDER BY s.id DESC
             LIMIT 1',
            [$userId, 'active']
        )->fetch();

        return $row ?: null;
    }

    /**
     * The longest a membership can be paused in one go.
     */
    public const PAUSE_MAX_DAYS = 30;

    /**
     * A membership this close to its expiry has nothing worth pausing.
     */
    public const PAUSE_MIN_REMAINING_DAYS = 1;

    /**
     * Why this subscription cannot be paused, or null when it can.
     *
     * Refusals are codes, not prose: the controller shows the label and the
     * tests assert the code.
     *
     * @param array<string, mixed> $row
     */
    public static function pauseBlockReason(array $row): ?string
    {
        if ((string) ($row['status'] ?? '') !== 'active') {
            return 'not_active';
        }

        $pausedUntil = $row['paused_until'] ?? null;
        if ($pausedUntil !== null && $pausedUntil !== ''
            && strtotime((string) $pausedUntil) > time()) {
            return 'already';
        }

        // The processor owns the billing schedule for a card/PayPal
        // membership. Pausing locally would revoke access while the card
        // keeps being charged - the member would pay for nothing.
        $ref = (string) ($row['transaction_ref'] ?? '');
        if (strpos($ref, 'BT-') === 0 || strpos($ref, 'PAYPAL-') === 0) {
            return 'gateway';
        }

        $expires = $row['expires_at'] ?? null;
        if ($expires === null || $expires === '') {
            return 'lifetime';
        }

        $ts = strtotime((string) $expires);
        if ($ts === false || $ts <= time() + self::PAUSE_MIN_REMAINING_DAYS * 86400) {
            return 'too_short';
        }

        return null;
    }

    public static function pauseReasonLabel(string $code): string
    {
        $labels = [
            'missing'    => 'That membership no longer exists.',
            'not_active' => 'Only an active membership can be paused.',
            'already'    => 'This membership is already paused.',
            'gateway'    => 'This membership is billed by your card or PayPal. The processor owns the billing schedule, so a pause here would stop your access while the charges continued. Cancel instead, or contact support.',
            'lifetime'   => 'A lifetime membership has no expiry date to pause.',
            'too_short'  => 'This membership has less than a day left, so there is nothing to pause.',
        ];

        return $labels[$code] ?? 'That membership cannot be paused.';
    }

    /**
     * Pause a membership the site bills.
     *
     * The whole pause is added to expires_at at once and the access
     * predicates exclude the row while paused_until is ahead, so the member
     * keeps every paid day and no worker is needed to end the pause. All the
     * time arithmetic happens in SQL: PHP's clock and the database session's
     * clock are not the same on every installation (dev runs hours apart).
     *
     * @return array{ok: bool, reason: string, days?: int}
     */
    public static function pause(int $id, int $days): array
    {
        $row = Database::run(
            'SELECT s.*, p.billing_cycle AS billing_cycle
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.id = ? LIMIT 1',
            [$id]
        )->fetch();

        if ($row === false) {
            return ['ok' => false, 'reason' => 'missing'];
        }

        $blocked = self::pauseBlockReason($row);
        if ($blocked !== null) {
            return ['ok' => false, 'reason' => $blocked];
        }

        $days = max(1, min(self::PAUSE_MAX_DAYS, $days));

        $stmt = Database::run(
            'UPDATE subscriptions
             SET paused_at = NOW(),
                 paused_until = DATE_ADD(NOW(), INTERVAL ? DAY),
                 expires_at = DATE_ADD(expires_at, INTERVAL ? DAY),
                 updated_at = NOW()
             WHERE id = ? AND status = ?
               AND (paused_until IS NULL OR paused_until <= NOW())',
            [$days, $days, $id, 'active']
        );

        if ($stmt->rowCount() === 0) {
            return ['ok' => false, 'reason' => 'already'];
        }

        return ['ok' => true, 'reason' => 'paused', 'days' => $days];
    }

    /**
     * Resume a paused membership early: the UNUSED part of the pause is taken
     * back off the expiry, so resuming never grants bonus time.
     */
    public static function resume(int $id): bool
    {
        $stmt = Database::run(
            'UPDATE subscriptions
             SET expires_at = DATE_SUB(expires_at,
                     INTERVAL (GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), paused_until))) SECOND),
                 paused_at = NULL,
                 paused_until = NULL,
                 updated_at = NOW()
             WHERE id = ? AND status = ?
               AND paused_until IS NOT NULL AND paused_until > NOW()',
            [$id, 'active']
        );

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether the given user's active subscription reaches at least the given
     * plan level. Users without a subscription never reach a level.
     */
    public static function hasMinLevel(int $userId, int $minLevel): bool
    {
        $active = self::activeFor($userId);

        return $active !== null && (int) $active['plan_level'] >= $minLevel;
    }

    /**
     * Every subscription a user has ever had (newest first), joined with its
     * plan name, for their membership history page.
     */
    public static function forUser(int $userId): array
    {
        return Database::run(
            'SELECT s.*, p.name AS plan_name, p.billing_cycle AS billing_cycle,
                    s.price_paid, sa.name AS sale_name, sc.code AS sale_code,
                    pp.name AS payment_name, pp.provider AS payment_provider
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             LEFT JOIN sales sa ON sa.id = s.sale_id
             LEFT JOIN sale_codes sc ON sc.id = s.sale_code_id
             LEFT JOIN payment_processors pp ON pp.id = s.payment_processor_id
             WHERE s.user_id = ?
             ORDER BY s.id DESC',
            [$userId]
        )->fetchAll();
    }

    /**
     * The user's most recent pending subscription joined with its plan, or
     * null when they have none awaiting approval.
     */
    public static function pendingFor(int $userId): ?array
    {
        $row = Database::run(
            'SELECT s.*, p.name AS plan_name, p.billing_cycle AS billing_cycle
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.user_id = ? AND s.status = ?
             ORDER BY s.id DESC
             LIMIT 1',
            [$userId, 'pending']
        )->fetch();

        return $row ?: null;
    }

    /**
     * Every subscription (newest first) joined with the owning user and plan,
     * for the admin subscriptions list.
     */
    public static function all(): array
    {
        return Database::run(
            'SELECT s.*, u.email AS user_email, p.name AS plan_name, p.billing_cycle AS billing_cycle,
                    s.price_paid, sa.name AS sale_name, sc.code AS sale_code,
                    pp.name AS payment_name, pp.provider AS payment_provider
             FROM subscriptions s
             JOIN users u ON u.id = s.user_id
             JOIN plans p ON p.id = s.plan_id
             LEFT JOIN sales sa ON sa.id = s.sale_id
             LEFT JOIN sale_codes sc ON sc.id = s.sale_code_id
             LEFT JOIN payment_processors pp ON pp.id = s.payment_processor_id
             ORDER BY s.id DESC'
        )->fetchAll();
    }

    /**
     * Fetch a single subscription row by id, or null when it does not exist.
     */
    public static function find(int $id): ?array
    {
        $row = Database::run(
            'SELECT * FROM subscriptions WHERE id = ? LIMIT 1',
            [$id]
        )->fetch();

        return $row ?: null;
    }

    /**
     * What a plan costs, with an optional sale code, without creating
     * anything.
     *
     * ONE place for the math: the plan price, the active sale and the code's
     * discount/upgrade. Both checkout paths use it, so a code cannot mean one
     * price on the manual path and another on the card path.
     *
     * @return array{price: float, level: int, sale: ?array, sale_code: ?array}
     */
    public static function quote(int $planId, ?string $code = null): array
    {
        $plan = Plan::find($planId);
        if ($plan === null) {
            throw new \RuntimeException('That plan is not available.');
        }

        $sale     = Sale::activeForPlan($planId);
        $saleCode = null;

        if ($code !== null && trim($code) !== '') {
            $saleCode = SaleCode::findValid($code, $planId);
            if ($saleCode === null) {
                throw new \RuntimeException('That sale code is invalid, expired, or used up.');
            }
            if (!empty($saleCode['sale_id'])) {
                $sale = Sale::find((int) $saleCode['sale_id']) ?: $sale;
            }
        }

        $price = $sale !== null ? (float) $sale['sale_price'] : (float) $plan['price'];
        $level = (int) ($plan['level'] ?? Plan::SILVER_LEVEL);

        if ($saleCode !== null) {
            $applied = SaleCode::apply($saleCode, $price, $level);
            $price   = $applied['price'];
            $level   = $applied['level'];
        }

        return ['price' => $price, 'level' => $level, 'sale' => $sale, 'sale_code' => $saleCode];
    }

    /**
     * Create a subscription request. Payments are manual/placeholder, so new
     * subscriptions start as "pending" until an admin approves them. When a
     * payment processor was selected at checkout, its id and a transaction
     * reference are recorded on the subscription for the admin's reference.
     */
    public static function create(int $userId, int $planId, ?string $code = null, bool $applySale = true, ?int $paymentProcessorId = null, ?string $transactionRef = null): int
    {
        $plan = Plan::find($planId);
        if ($plan === null) {
            throw new \RuntimeException('That plan is not available.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $sale = null;
            $saleCode = null;
            if ($applySale) {
                if ($code !== null && trim($code) !== '') {
                    $saleCode = SaleCode::findValid($code, $planId);
                    if ($saleCode === null) {
                        throw new \RuntimeException('That sale code is invalid, expired, or used up.');
                    }
                    $sale = Sale::activeForPlan($planId);
                    if ($sale === null && !empty($saleCode['sale_id'])) {
                        $sale = Sale::find((int) $saleCode['sale_id']);
                    }
                } else {
                    $sale = Sale::activeForPlan($planId);
                }
            }

            // The capacity is reserved here, inside the transaction, with the
            // sale row locked - so the last slot can only be sold once.
            if ($sale !== null && !Sale::reserveSlot((int) $sale['id'])) {
                throw new \RuntimeException('That offer has just sold out.');
            }

            $price = $sale !== null ? (float) $sale['sale_price'] : (float) $plan['price'];
            $accessLevel = (int) ($plan['level'] ?? Plan::SILVER_LEVEL);
            if ($saleCode !== null) {
                $quote = SaleCode::apply($saleCode, $price, $accessLevel);
                $price = $quote['price'];
                $accessLevel = $quote['level'];
            }
            Database::run(
                'INSERT INTO subscriptions (user_id, plan_id, status, sale_id, sale_code_id, price_paid, access_level, payment_processor_id, transaction_ref, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                [$userId, $planId, 'pending', $sale['id'] ?? null, $saleCode['id'] ?? null, $price, $accessLevel, $paymentProcessorId, $transactionRef !== null && $transactionRef !== '' ? $transactionRef : null]
            );
            $id = (int) $db->lastInsertId();
            Database::run(
                "UPDATE subscriptions SET membership_number = LPAD(CAST(id AS CHAR), 5, '0') WHERE id = ?",
                [$id]
            );

            if ($saleCode !== null) {
                if (!SaleCode::redeem((int) $saleCode['id'])) {
                    throw new \RuntimeException('That sale code has just reached its usage limit.');
                }
            }

            $db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Grant a one-time free trial at the given membership level for the given
     * number of days. Rejected when the user has already had a trial (TRIAL-
     * ref) or already holds an active membership. Level and days are clamped
     * (1-3 / 1-90). Returns the new subscription id or null.
     */
    public static function grantTrialFor(int $userId, int $level, int $days): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $level = max(1, min(3, $level));
        $days  = max(1, min(90, $days));

        $hadTrial = (int) Database::run(
            "SELECT COUNT(*) FROM subscriptions WHERE user_id = ? AND transaction_ref LIKE 'TRIAL-%'",
            [$userId]
        )->fetchColumn();
        if ($hadTrial > 0) {
            return null;
        }

        if (self::activeFor($userId) !== null) {
            return null;
        }

        $plan = Database::run(
            'SELECT id FROM plans WHERE level = ? AND active = 1 ORDER BY price ASC LIMIT 1',
            [$level]
        )->fetch();
        if ($plan === false) {
            return null;
        }

        $expiresAt = gmdate('Y-m-d H:i:s', time() + $days * 86400);

        Database::run(
            "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, expires_at, created_at, updated_at)
             VALUES (?, ?, 'active', 0, ?, 'TRIAL-" . bin2hex(random_bytes(6)) . "', ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            [$userId, (int) $plan['id'], $level, $expiresAt]
        );
        $id = (int) Database::connection()->lastInsertId();
        Database::run(
            'UPDATE subscriptions SET membership_number = LPAD(CAST(id AS CHAR), 5, \'0\') WHERE id = ?',
            [$id]
        );

        return $id;
    }

    /**
     * Grant a one-time free trial at the Silver level for the given number of
     * days (the original admin tool; see grantTrialFor for a configurable
     * level).
     */
    public static function grantTrial(int $userId, int $days): ?int
    {
        return self::grantTrialFor($userId, Plan::SILVER_LEVEL, $days);
    }

    /**
     * The subscription states a payment may still activate.
     *
     * A cancelled (or already ended) subscription is FINAL: payment
     * processors retry postbacks, and without this a replayed
     * "subscription activated" would resurrect a cancelled membership with a
     * free billing period.
     */
    public const APPROVABLE = ['pending', 'past_due'];

    /**
     * Approve a pending subscription: mark it active and compute its expiry
     * from the plan's billing cycle (lifetime plans never expire).
     *
     * A subscription that is not in an approvable state is left alone.
     */
    public static function approve(int $id, bool $recordCharge = true): void
    {
        $row = Database::run(
            'SELECT s.*, p.billing_cycle AS billing_cycle, p.price AS plan_price
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.id = ? LIMIT 1',
            [$id]
        )->fetch();

        if ($row === false) {
            return;
        }

        if (!in_array((string) $row['status'], self::APPROVABLE, true)) {
            return;
        }

        // The period runs from the PURCHASE date, not from the moment the
        // payment was approved: a subscription that sat in the queue for
        // three days used to still grant a full 30 days from the approval.
        //
        // A RETRY (a subscription that went past due and is paid again) is
        // different: its old expiry is behind it, and counting from the
        // purchase date would hand out a period that had already ended. It
        // starts from now instead.
        $from = !empty($row['created_at']) ? (string) $row['created_at'] : 'now';
        $oldExpiry = $row['expires_at'] ?? null;
        if ($oldExpiry !== null && $oldExpiry !== '' && strtotime((string) $oldExpiry) < time()) {
            $from = 'now';
        }

        $expires = null;
        if ($row['billing_cycle'] === 'monthly') {
            $expires = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from)));
        } elseif ($row['billing_cycle'] === 'yearly') {
            $expires = date('Y-m-d H:i:s', strtotime('+1 year', strtotime($from)));
        }

        // The status is in the WHERE clause as well, so a race between the
        // read and the write cannot resurrect a cancelled subscription.
        Database::run(
            'UPDATE subscriptions
             SET status = ?, past_due_at = NULL, starts_at = CURRENT_TIMESTAMP, expires_at = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN (?, ?)',
            ['active', $expires, $id, 'pending', 'past_due']
        );

        if ($recordCharge) {
            // The first payment. renew() passes false: it records its own
            // charge with the gateway's payment id, so a retry after a failed
            // renewal is a renewal here, not a second initial charge.
            //
            // A pending request carries a PENDING- placeholder instead of a
            // payment id, and a manual grant carries nothing: both are
            // settled outside the gateway, so the stable key is manual:<id>.
            $reference = (string) ($row['transaction_ref'] ?? '');
            if ($reference === '' || str_starts_with($reference, 'PENDING-')) {
                $reference = 'manual:' . $id;
            }

            self::recordCharge(
                $id,
                self::paidAmount($row, (float) ($row['plan_price'] ?? 0)),
                self::gatewayFrom($reference),
                $reference,
                'initial',
                (string) (($row['starts_at'] ?? null) ?: ($row['created_at'] ?? ''))
            );
        }
    }

    /**
     * How many days before the term ends a payment still counts as the
     * renewal of that term.
     *
     * A gateway charges a recurring subscription ON the day the term ends,
     * but some of them charge a little early. A payment that arrives well
     * BEFORE the term ends is for the term that was already granted, and it
     * must not hand out a second one.
     */
    public const RENEWAL_WINDOW_DAYS = 3;

    /**
     * Count a payment and extend the subscription by one billing period.
     *
     * A renewal arrives as a payment postback: PayPal sends
     * PAYMENT.SALE.COMPLETED (the sale carries the subscription's id in
     * billing_agreement_id), Braintree sends subscription_charged. The
     * subscription it belongs to is found by the caller; this method does
     * the accounting.
     *
     * The payment is identified by $paymentKey, so a replayed postback
     * grants nothing: a member is never given two months for one payment.
     *
     * $paidAt is when the payment happened (the postback's timestamp). A
     * payment made BEFORE the current term ends belongs to the term that
     * was already granted, so it grants nothing - that is what keeps the
     * first month's payment from handing out a second month when the
     * activation postback already granted the first one.
     *
     * $receiptNumber is what the member is shown as the receipt (the
     * gateway's invoice number when it gave one, the payment id otherwise).
     *
     * @return string 'renewed' | 'already' | 'duplicate' | 'cancelled' | 'ignored'
     */
    public static function renew(int $id, string $paymentKey, string $paidAt = '',
        string $receiptNumber = ''): string
    {
        if ($paymentKey === '') {
            // Without a payment id there is no way to tell a renewal from a
            // replay, and a replayed postback would grant a second period.
            error_log('[subscription] a payment for subscription #' . $id . ' was ignored: it carried no payment id');
            return 'ignored';
        }

        $row = Database::run(
            'SELECT s.*, p.billing_cycle AS billing_cycle, p.name AS plan_name, p.price AS plan_price
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.id = ? LIMIT 1',
            [$id]
        )->fetch();

        if ($row === false) {
            return 'ignored';
        }

        $status = (string) $row['status'];

        if ($status === 'cancelled') {
            // A cancelled subscription is final: access does not come back.
            // The member may still have been charged, so the caller alerts
            // the admin and somebody reconciles it by hand.
            return 'cancelled';
        }

        if ((string) ($row['last_payment_ref'] ?? '') === $paymentKey) {
            return 'duplicate';
        }

        $cycle = $row['billing_cycle'] ?? '';
        if ($cycle !== 'monthly' && $cycle !== 'yearly') {
            // A lifetime plan has no term to extend.
            return 'ignored';
        }

        $now      = time();
        $oldExpiry = $row['expires_at'] ?? null;
        $oldTs    = ($oldExpiry !== null && $oldExpiry !== '') ? strtotime((string) $oldExpiry) : 0;

        if (in_array($status, self::APPROVABLE, true)) {
            // The first payment, or a retry after a failed one. approve()
            // must not record the charge itself here: this payment's id is
            // the idempotency key, and a retry is a renewal, not a second
            // initial charge.
            $kind = ((int) ($row['periods_granted'] ?? 0)) > 0 ? 'renewal' : 'initial';

            self::approve($id, false);
            self::recordPayment($id, $paymentKey, $receiptNumber);
            self::recordCharge(
                $id,
                self::paidAmount($row, (float) ($row['plan_price'] ?? 0)),
                self::gatewayFrom($paymentKey),
                $paymentKey,
                $kind,
                $paidAt
            );

            return 'renewed';
        }

        // A live subscription: this payment has to be for the term that is
        // running out. A payment that arrives well before the term ends is
        // for the term that was already granted.
        if ($oldTs > 0 && $paidAt !== '') {
            $paidTs = strtotime($paidAt);
            if ($paidTs !== false && $paidTs < $oldTs - (self::RENEWAL_WINDOW_DAYS * 86400)) {
                // Remember the payment so its replay is a no-op, but grant
                // nothing: the term it paid for is the one that is running.
                // Bookkeeping only - do NOT bump periods_granted (no period
                // was granted) and leave updated_at alone (the admin
                // dashboard used to read it as the latest payment date).
                Database::run(
                    'UPDATE subscriptions SET last_payment_ref = ?, updated_at = updated_at WHERE id = ?',
                    [$paymentKey, $id]
                );
                return 'already';
            }
        }

        // The renewal: the term runs on from where it ended, or from now if
        // it had already lapsed.
        $base = ($oldTs > $now) ? $oldTs : $now;
        $expires = $cycle === 'monthly'
            ? date('Y-m-d H:i:s', strtotime('+1 month', $base))
            : date('Y-m-d H:i:s', strtotime('+1 year', $base));

        Database::run(
            'UPDATE subscriptions
             SET status = ?, past_due_at = NULL, expires_at = ?, updated_at = CURRENT_TIMESTAMP,
                 last_payment_ref = ?, periods_granted = periods_granted + 1,
                 paused_at = NULL, paused_until = NULL
             WHERE id = ? AND status <> ?',
            ['active', $expires, $paymentKey, $id, 'cancelled']
        );

        self::recordCharge(
            $id,
            self::paidAmount($row, (float) ($row['plan_price'] ?? 0)),
            self::gatewayFrom($paymentKey),
            $paymentKey,
            'renewal',
            $paidAt
        );

        return 'renewed';
    }

    /**
     * Remember which payment was counted, so its postback cannot be counted
     * twice, and keep the period counter in step.
     */
    private static function recordPayment(int $id, string $paymentKey, string $receiptNumber = ''): void
    {
        Database::run(
            'UPDATE subscriptions
             SET last_payment_ref = ?, periods_granted = periods_granted + 1, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?',
            [$paymentKey, $id]
        );
    }

    /**
     * Record one actual charge against a subscription.
     *
     * Revenue is summed from this table, not from the subscriptions row: a
     * subscription can only carry its first payment, so a renewal used to be
     * invisible to every report (November 2026 read $5.00 against the $25.00
     * that had actually been collected - a $20 renewal plus a $5 signup).
     *
     * Idempotent by (subscription_id, reference): a replayed gateway postback
     * carries the same payment id and is ignored. A $0 amount (a trial, a
     * 100% gift code) writes nothing - no money moved.
     */
    public static function recordCharge(int $subscriptionId, float $amount, ?string $gateway,
        string $reference, string $kind = 'initial', string $paidAt = ''): bool
    {
        if ($subscriptionId <= 0 || $amount <= 0) {
            return false;
        }

        $reference = trim($reference);
        if ($reference === '') {
            return false;
        }

        $row = Database::run('SELECT user_id FROM subscriptions WHERE id = ? LIMIT 1', [$subscriptionId])->fetch();
        if ($row === false) {
            return false;
        }

        $kind   = in_array($kind, ['initial', 'renewal', 'adjustment'], true) ? $kind : 'initial';
        $paidTs = $paidAt !== '' ? strtotime($paidAt) : false;
        $paidAt = $paidTs !== false ? date('Y-m-d H:i:s', $paidTs) : date('Y-m-d H:i:s');

        try {
            Database::run(
                'INSERT INTO subscription_charges
                    (subscription_id, user_id, amount, gateway, reference, kind, paid_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $subscriptionId,
                    (int) $row['user_id'],
                    round($amount, 2),
                    $gateway !== null && $gateway !== '' ? $gateway : null,
                    $reference,
                    $kind,
                    $paidAt,
                ]
            );
        } catch (\PDOException $e) {
            // 23000 = the unique key (subscription_id, reference): this exact
            // payment is already counted, so a replayed webhook is a no-op.
            if ((string) $e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * 'paypal' | 'braintree' | 'manual', read from a payment id or a
     * subscription reference.
     */
    public static function gatewayFrom(?string $reference): ?string
    {
        $ref = strtolower(trim((string) $reference));

        if ($ref === '') {
            return null;
        }

        if (str_starts_with($ref, 'paypal') || str_starts_with($ref, 'i-')) {
            return 'paypal';
        }

        if (str_starts_with($ref, 'braintree') || str_starts_with($ref, 'bt-')) {
            return 'braintree';
        }

        return 'manual';
    }

    /**
     * The charges recorded for a subscription, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function chargesFor(int $subscriptionId): array
    {
        return Database::run(
            'SELECT * FROM subscription_charges WHERE subscription_id = ? ORDER BY paid_at, id',
            [$subscriptionId]
        )->fetchAll();
    }

    /**
     * Activate a pending subscription after its biller's postback confirmed
     * payment: approve it (status/expiry per billing cycle) and replace the
     * placeholder PENDING-… reference with the biller's transaction id.
     */
    public static function activateWithTransaction(int $id, string $billerRef): void
    {
        self::approve($id);

        Database::run(
            'UPDATE subscriptions SET transaction_ref = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$billerRef, $id]
        );
    }

    /**
     * Cancel a subscription. Access stops at the current expiry (or
     * immediately for lifetime plans, which have no expiry date).
     */
    public static function cancel(int $id): void
    {
        $row = self::find($id);

        if ($row === null) {
            return;
        }

        $expires = $row['expires_at'] ?? date('Y-m-d H:i:s');

        $ref = (string) ($row['transaction_ref'] ?? '');

        // Cancel at the GATEWAY first, so the member stops being charged
        // even if the local update fails. A local cancel that does not
        // reach the processor is how a member ends up paying for a
        // membership they cancelled.
        $gatewayCancelled = self::cancelAtGateway($row, $ref);

        Database::run(
            'UPDATE subscriptions
             SET status = ?, expires_at = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?',
            ['cancelled', $expires, $id]
        );

        if ($gatewayCancelled === false) {
            // The local row is cancelled but the processor may still be
            // billing. Say so loudly: the reconciliation worker and the
            // gateway's own webhooks may fix it later, but the operator
            // has to know it happened.
            error_log('[subscription-cancel] the gateway did not confirm the cancellation for subscription ' . $id . ' (ref ' . $ref . ')');
        }
    }

    /**
     * Cancel a subscription at its payment processor.
     *
     * Returns true when the processor confirmed, false when it could not be
     * reached, and null when the subscription is not processor-billed at
     * all (a manual, trial or complimentary membership).
     *
     * @return bool|null
     */
    private static function cancelAtGateway(array $row, string $ref)
    {
        $processor = null;
        if (!empty($row['payment_processor_id'])) {
            $processor = \App\Models\PaymentProcessor::find((int) $row['payment_processor_id']);
        }

        if (strpos($ref, 'PAYPAL-') === 0) {
            $paypalId = substr($ref, strlen('PAYPAL-'));

            try {
                $gateway = $processor !== null
                    ? \App\Core\PayPalGateway::fromConfig($processor)
                    : null;

                if ($gateway === null) {
                    error_log('[subscription-cancel] no PayPal gateway for ' . $ref);
                    return false;
                }

                if (!$gateway->cancelSubscription($paypalId)) {
                    error_log('[paypal-cancel] PayPal did not confirm cancellation for ' . $ref);
                    return false;
                }

                return true;
            } catch (\Throwable $e) {
                error_log('[paypal-cancel] PayPal cancellation failed for ' . $ref . ': ' . $e->getMessage());
                return false;
            }
        }

        if (strpos($ref, 'BT-') === 0) {
            $btId = substr($ref, strlen('BT-'));

            try {
                $gateway = $processor !== null
                    ? \App\Core\BraintreeGateway::fromConfig($processor)
                    : null;

                if ($gateway === null) {
                    error_log('[subscription-cancel] no Braintree gateway for ' . $ref);
                    return false;
                }

                return $gateway->cancelSubscription($btId);
            } catch (\Throwable $e) {
                error_log('[braintree-cancel] cancellation failed for ' . $ref . ': ' . $e->getMessage());
                return false;
            }
        }

        // A trial, a manual grant or a complimentary membership: there is
        // no processor to cancel.
        return null;
    }

    /**
     * Delete a subscription record entirely.
     */
    public static function delete(int $id): void
    {
        // A refund request names a charge on this subscription. With the
        // subscription gone there is nothing left to refund, and the admin
        // queue would show a request whose plan can no longer be named.
        // (There is no FK on that column: installations differ on whether
        // subscriptions.id is INT or INT UNSIGNED, so it is cleaned here.)
        Database::run('DELETE FROM refund_requests WHERE subscription_id = ?', [$id]);

        // The charge ledger has no FK on subscription_id either (same
        // INT/INT UNSIGNED mismatch), so it is cleaned here.
        Database::run('DELETE FROM subscription_charges WHERE subscription_id = ?', [$id]);

        Database::run('DELETE FROM subscriptions WHERE id = ?', [$id]);
    }

    /**
     * Human-readable label for a subscription status.
     */
    public static function statusLabel(string $status): string
    {
        $labels = [
            'pending'   => 'Pending',
            'active'    => 'Active',
            'past_due'  => 'Past Due',
            'cancelled' => 'Cancelled',
            'expired'   => 'Expired',
        ];

        return $labels[$status] ?? $status;
    }

    /**
     * Human-readable tier name for a membership level (the "min_level" /
     * plan "level" column). 0 = Free, 1-3 = the paid silver-to-platinum tiers.
     *
     * Installations exist whose Yearly plan is stored at level 9 and whose
     * Lifetime plan is level 10 (hand-edited rows). No gallery is above
     * min_level 3, so anything over 3 opens exactly what Platinum opens; the
     * label says what the member GETS instead of echoing the internal number
     * ("This gallery needs a 9 membership" was the old wording).
     */
    public static function levelLabel(int $level): string
    {
        $labels = [0 => 'Free', 1 => 'Silver', 2 => 'Gold', 3 => 'Platinum'];

        if ($level < 0) {
            return 'Free';
        }

        return $labels[$level] ?? 'Platinum';
    }

    /**
     * Find the subscription whose transaction_ref matches a Braintree
     * subscription ID (stored as "BT-<braintree_id>").
     */
    public static function findByBraintreeId(string $btSubscriptionId): ?array
    {
        $row = Database::run(
            'SELECT s.*, p.name AS plan_name, p.billing_cycle AS billing_cycle
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.transaction_ref = ?
             ORDER BY s.id DESC
             LIMIT 1',
            ['BT-' . $btSubscriptionId]
        )->fetch();

        return $row ?: null;
    }
}
