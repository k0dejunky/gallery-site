<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Lifecycle;
use App\Core\Mailer;
use App\Core\Request;
use App\Models\PaymentProcessor;
use App\Models\Purchase;
use App\Models\Subscription;
use App\Models\AuditLog;

/**
 * Server-to-server postback endpoints for the hosted-checkout billers
 * (CCBill, Epoch, SegPay). The biller's server calls these after a purchase
 * attempt; there is no session and no CSRF token — authenticity comes from
 * each biller's shared-secret digest where one is configured.
 *
 * Every handler reconciles the postback back to the pending subscription via
 * the reference we embedded in the checkout URL (X-ref / ref / x-ref), falling
 * back to the newest pending subscription for that provider.
 */
class WebhookController extends Controller
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
        // Intentionally no Auth::requireLogin(): biller servers have none.
    }

    /**
     * Dispatch a biller postback by provider slug.
     */
    public function handle(string $provider): void
    {
        $provider = strtolower((string) $provider);

        switch ($provider) {
            case 'ccbill':
                $this->ccbill();
                return;
            case 'epoch':
                $this->epoch();
                return;
            case 'segpay':
                $this->segpay();
                return;
            case 'braintree':
                $this->braintree();
                return;
            case 'paypal':
                $this->paypal();
                return;
        }

        http_response_code(404);
        echo 'unknown provider';
    }

    // ------------------------------------------------------------------
    // CCBill
    //
    // Post Back sends responseCode=1 on an approved signup along with the
    // subscription id. Our X-ref parameter is echoed back when the FlexForm
    // is configured to pass it through; otherwise the newest pending signup
    // for a CCBill processor is used.
    // ------------------------------------------------------------------
    private function ccbill(): void
    {
        $responseCode = (string) $this->payload('responseCode', '');
        $txnPost      = (string) ($this->payload('subscription_id', '') ?: $this->payload('transaction_id', ''));

        // Fail-closed signature verification. CCBill's responseDigest is
        // MD5(subscriptionId + responseCode + salt); without a configured
        // dynamic-pricing salt the postback cannot be trusted and is
        // rejected rather than accepted (a self-submitted postback would
        // otherwise activate a membership without payment).
        $processors = $this->processorRows('ccbill');
        $salt       = '';

        foreach ($processors as $row) {
            $cfg = PaymentProcessor::decodeConfig($row);
            if ((string) ($cfg['dynamic_salt'] ?? '') !== '') {
                $salt = (string) $cfg['dynamic_salt'];
                break;
            }
        }

        if ($salt === '') {
            error_log('[webhooks/ccbill] post rejected: no dynamic-pricing salt configured');
            $this->adminAlert('CCBill postback rejected', 'A CCBill postback was received but no dynamic-pricing salt is configured, so it cannot be verified.');
            http_response_code(400);
            echo 'unverified postback';
            return;
        }

        if ($txnPost !== '' && $this->looksLikeCancellation()) {
            // Cancellation digests use responseCode 0 for the declined branch
            // below; approved-style cancellations carry responseCode 1.
            $digest = strtolower((string) $this->payload('responseDigest', $this->payload('dynamicPricingValidationDigest', '')));
            if ($digest === '' || !hash_equals(md5($txnPost . '1' . $salt), $digest)) {
                error_log('[webhooks/ccbill] cancellation postback with invalid digest rejected');
                http_response_code(400);
                echo 'bad digest';
                return;
            }
        }

        $subscription = $this->pendingForProvider('ccbill', [
            (string) $this->payload('X-ref', ''),
            (string) $this->payload('x-ref', ''),
            (string) $this->payload('ref', ''),
        ]);

        // Cancellation / rebill-decline postbacks reference an EXISTING
        // subscription by its biller id; kill that membership immediately
        // instead of only touching the pending signup row.
        if ($this->looksLikeCancellation()) {
            $cancelled = $this->cancelByTransactionPrefix(
                'CCBILL-',
                [$txnPost, (string) $this->payload('transaction_id', '')]
            );

            if ($cancelled > 0) {
                echo 'cancelled';
                return;
            }

            if ($responseCode !== '1' && $subscription !== null) {
                Subscription::cancel((int) $subscription['id']);
            }

            echo 'declined';
            return;
        }

        if ($responseCode !== '1') {
            if ($subscription !== null) {
                Subscription::cancel((int) $subscription['id']);
            }

            echo 'declined';
            return;
        }

        // Approved postbacks must carry a valid responseDigest for the
        // subscription id + salt, or they are not accepted.
        $digest = strtolower((string) $this->payload('responseDigest', $this->payload('dynamicPricingValidationDigest', '')));
        $expected = $txnPost !== '' ? md5($txnPost . '1' . $salt) : '';

        if ($digest === '' || $expected === '' || !hash_equals($expected, $digest)) {
            error_log('[webhooks/ccbill] approved postback with missing/invalid digest rejected');
            http_response_code(400);
            echo 'bad digest';
            return;
        }

        if ($subscription === null) {
            echo 'no matching pending signup';
            return;
        }

        $ref = $txnPost !== '' ? 'CCBILL-' . $txnPost : (string) $subscription['transaction_ref'];

        Subscription::activateWithTransaction(
            (int) $subscription['id'],
            $ref
        );

        $this->notifyPayment('CCBill', (int) $subscription['id'], $ref);
        echo 'ok';
    }

    // ------------------------------------------------------------------
    // Epoch
    //
    // The Postback Service hits the approval URL configured in the Epoch
    // admin with trans_id/pi/co/amount plus epoch_digest. Documented digest
    // orderings differ between integrations, so both common forms are
    // accepted:
    //   md5(trans_id . pi . co . amount . secret)
    //   md5(co . pi . trans_id . amount . secret)
    // When no shared secret is stored yet the post is accepted but flagged
    // in the error log so setup is visible.
    // ------------------------------------------------------------------
    private function epoch(): void
    {
        $transId = (string) $this->payload('trans_id', '');
        $digest  = (string) $this->payload('epoch_digest', '');

        $processors = $this->processorRows('epoch');
        $secret     = '';

        foreach ($processors as $row) {
            $cfg = PaymentProcessor::decodeConfig($row);

            if ((string) ($cfg['secret'] ?? '') !== '') {
                $secret = (string) $cfg['secret'];
                break;
            }
        }

        if ($secret !== '') {
            if ($digest === '') {
                error_log('[webhooks/epoch] unsigned post rejected although a shared secret is configured');
                http_response_code(400);
                echo 'bad digest';
                return;
            }

            $pi     = (string) $this->payload('pi', '');
            $co     = (string) $this->payload('co', '');
            $amount = (string) $this->payload('amount', '');

            $candidates = [
                md5($transId . $pi . $co . $amount . $secret),
                md5($co . $pi . $transId . $amount . $secret),
            ];

            if (!in_array($digest, $candidates, true)) {
                http_response_code(400);
                echo 'bad digest';
                return;
            }
        } else {
            error_log('[webhooks/epoch] post rejected: no shared secret configured');
            Mailer::adminAlert('webhook-epoch-unconfigured', 'Epoch postback rejected (no shared secret)',
                'An Epoch postback was received but no shared secret is configured, so it could not be verified and was rejected.', 3600);
            http_response_code(400);
            echo 'unverified postback';
            return;
        }

        $subscription = $this->pendingForProvider('epoch', [
            (string) $this->payload('ref', ''),
            (string) $this->payload('x-ref', ''),
        ]);

        if ($subscription === null) {
            echo 'no matching pending signup';
            return;
        }

        if ($this->looksLikeCancellation()) {
            $this->cancelByTransactionPrefix('EPOCH-', [$transId]);
            echo 'cancelled';
            return;
        }

        Subscription::activateWithTransaction(
            (int) $subscription['id'],
            $transId !== '' ? 'EPOCH-' . $transId : (string) $subscription['transaction_ref']
        );

        $this->notifyPayment('Epoch', (int) $subscription['id'], (string) $subscription['transaction_ref']);
        echo 'ok';
    }

    // ------------------------------------------------------------------
    // SegPay
    //
    // SegPay posts transaction status notifications including approved,
    // stage, transactionid and (when signed posts are enabled) a hash built
    // from the merchant API credentials. Both SHA-1 and SHA-2 variants of
    // the documented concatenations are accepted.
    // ------------------------------------------------------------------
    private function segpay(): void
    {
        $approved  = strtolower((string) $this->payload('approved', ''));
        $txn       = (string) $this->payload('transactionid', $this->payload('transaction_id', ''));
        $stage     = (string) $this->payload('stage', '');
        $price     = (string) $this->payload('price', '');
        $purchase  = (string) $this->payload('purchaseid', '');
        $userId    = (string) $this->payload('userid', '');
        $hash      = (string) $this->payload('hash', '');

        $apiUser = '';
        $apiPass = '';

        foreach ($this->processorRows('segpay') as $row) {
            $cfg = PaymentProcessor::decodeConfig($row);

            if ((string) ($cfg['auth_key'] ?? '') !== '') {
                $apiUser = (string) ($cfg['api_user'] ?? '');
                $apiPass = (string) ($cfg['api_pass'] ?? '');
                break;
            }
        }

        if ($apiUser !== '' && $apiPass !== '') {
            if ($hash === '') {
                error_log('[webhooks/segpay] unsigned post rejected although a hash secret is configured');
                http_response_code(400);
                echo 'bad hash';
                return;
            }

            $bases = [
                $apiUser . $apiPass . $txn . $price . $stage,
                $txn . $purchase . $userId . $price . $stage,
            ];

            $candidates = [];

            foreach ($bases as $base) {
                $candidates[] = sha1($base);
                $candidates[] = hash('sha256', $base);
            }

            if (!in_array($hash, $candidates, true)) {
                http_response_code(400);
                echo 'bad hash';
                return;
            }
        } elseif ($apiUser === '' || $apiPass === '') {
            error_log('[webhooks/segpay] post rejected: no hash secret configured');
            Mailer::adminAlert('webhook-segpay-unconfigured', 'SegPay postback rejected (no hash secret)',
                'A SegPay postback was received but no hash secret is configured, so it could not be verified and was rejected.', 3600);
            http_response_code(400);
            echo 'unverified postback';
            return;
        }

        $isApproved = in_array($approved, ['1', 'true', 'yes'], true);
        $subscription = $this->pendingForProvider('segpay', [
            (string) $this->payload('x-ref', ''),
            (string) $this->payload('ref', ''),
        ]);

        if (!$isApproved) {
            if ($subscription !== null) {
                Subscription::cancel((int) $subscription['id']);
            }

            echo 'declined';
            return;
        }

        if ($subscription === null) {
            echo 'no matching pending signup';
            return;
        }

        if ($this->looksLikeCancellation()) {
            $this->cancelByTransactionPrefix('SEG-', [$txn]);
            echo 'cancelled';
            return;
        }

        $ref = $txn !== '' ? 'SEG-' . $txn : (string) $subscription['transaction_ref'];

        Subscription::activateWithTransaction(
            (int) $subscription['id'],
            $ref
        );

        $this->notifyPayment('SegPay', (int) $subscription['id'], $ref);
        echo 'ok';
    }

    // ------------------------------------------------------------------
    // Braintree
    //
    // Braintree posts XML notification payloads with a
    // Braintree-Signature header containing timestamp|publicKey|signature.
    // Verification uses HMAC-SHA1 with the merchant's private key.
    // ------------------------------------------------------------------
    private function braintree(): void
    {
        $signatureHeader = (string) ($_SERVER['HTTP_BRAINTREE_SIGNATURE'] ?? '');

        if ($signatureHeader === '') {
            $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
            $signatureHeader = (string) ($allHeaders['Braintree-Signature'] ?? $allHeaders['braintree-signature'] ?? '');
        }

        $rawBody = file_get_contents('php://input') ?: '';

        if ($rawBody === '') {
            http_response_code(400);
            echo 'empty body';
            return;
        }

        // Locate a Braintree processor's credentials for verification
        $gateway = null;

        foreach ($this->processorRows('braintree') as $row) {
            $gateway = \App\Core\BraintreeGateway::fromConfig($row);

            if ($gateway !== null) {
                break;
            }
        }

        if ($gateway === null) {
            error_log('[webhooks/braintree] no configured Braintree processor found');
            http_response_code(500);
            echo 'no braintree config';
            return;
        }

        // Verify signature and parse the notification
        try {
            $notification = $gateway->verifyWebhook($signatureHeader, $rawBody);
        } catch (\Throwable $e) {
            error_log('[webhooks/braintree] signature verification failed: ' . $e->getMessage());
            http_response_code(400);
            echo 'bad signature';
            return;
        }

        $kind     = (string) $notification['kind'];
        $btId     = (string) $notification['subscription_id'];
        $btStatus = (string) $notification['status'];
        $txId     = (string) ($notification['transaction_id'] ?? '');

        error_log('[webhooks/braintree] kind=' . $kind . ' subscription=' . $btId . ' status=' . $btStatus);

        // One-off transaction events (PPV unlocks / tips): reconcile by the
        // transaction id stored on the pending purchase.
        if (str_starts_with($kind, 'transaction_')) {
            if ($txId !== ''
                && ($kind === 'transaction_settled' || $kind === 'transaction_settlement_declined'
                    || $kind === 'transaction_failed' || $kind === 'transaction_refunded')) {
                if ($kind === 'transaction_settled') {
                    Purchase::settleByReference('braintree', $txId);
                } else {
                    Purchase::refundByReference('braintree', $txId);
                }
            }
            echo 'ok';
            return;
        }

        if ($btId === '') {
            echo 'no subscription id in notification';
            return;
        }

        $subscription = Subscription::findByBraintreeId($btId);

        if ($subscription === null) {
            // Try without the BT- prefix (some notifications arrive without it)
            $subscription = Database::run(
                "SELECT s.*, p.billing_cycle AS billing_cycle
                 FROM subscriptions s
                 JOIN plans p ON p.id = s.plan_id
                 WHERE s.transaction_ref = ? OR s.transaction_ref = ?
                 ORDER BY s.id DESC LIMIT 1",
                ['BT-' . $btId, $btId]
            )->fetch();

            if ($subscription === false) {
                echo 'no matching subscription for BT-' . $btId;
                return;
            }
        }

        $subId = (int) $subscription['id'];

        // Map Braintree notification kinds to actions
        switch ($kind) {
            case 'subscription_charged_successfully':
            case 'subscription_charged':
                // A payment: the first one, or a renewal of the term that is
                // running out. The transaction id identifies the payment, so
                // a replayed postback grants nothing.
                $this->countBraintreePayment($subId, $subscription, $btId, $txId, $notification);
                echo 'ok';
                return;

            case 'subscription_canceled':
            case 'subscription_cancelled':
                Subscription::cancel($subId);
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'Braintree webhook: subscription canceled',
                    null,
                    ['bt_subscription_id' => $btId, 'kind' => $kind]
                );
                echo 'cancelled';
                return;

            case 'subscription_went_past_due':
                // Flag but don't cancel - the member keeps their access for
                // the grace period (Subscription::activeWhere), so a failed
                // card is a bump, not a lockout.
                Database::run(
                    "UPDATE subscriptions
                     SET status = 'past_due', past_due_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status = 'active'",
                    [$subId]
                );
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'Braintree webhook: subscription past due',
                    null,
                    ['bt_subscription_id' => $btId, 'kind' => $kind]
                );
                Lifecycle::onPastDue($subId);
                echo 'flagged';
                return;

            case 'subscription_expired':
                Database::run(
                    "UPDATE subscriptions SET status = 'expired', expires_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('active', 'past_due')",
                    [$subId]
                );
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'Braintree webhook: subscription expired',
                    null,
                    ['bt_subscription_id' => $btId, 'kind' => $kind]
                );
                Lifecycle::onExpired($subId);
                echo 'expired';
                return;

            case 'subscription_charged_failed':
            case 'subscription_failed':
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'Braintree webhook: payment failed',
                    null,
                    ['bt_subscription_id' => $btId, 'kind' => $kind]
                );
                Lifecycle::onPaymentFailed($subId);
                error_log('[webhooks/braintree] payment failed for subscription ' . $subId . ' (BT-' . $btId . ')');
                echo 'noted';
                return;

            case 'subscription_trial_ending':
                // informational only — notify admin
                $this->notifyPayment('Braintree (trial ending)', $subId, 'BT-' . $btId);
                echo 'noted';
                return;

            default:
                error_log('[webhooks/braintree] unhandled kind: ' . $kind);
                echo 'unhandled: ' . $kind;
                return;
        }
    }

    // ------------------------------------------------------------------
    // PayPal
    //
    // PayPal subscription webhooks arrive as JSON with PayPal-* transmission
    // headers. When REST client credentials + a webhook id are configured the
    // event is verified against /v1/notifications/verify-webhook-signature;
    // otherwise it is accepted but logged so setup is visible (mirrors the
    // other billers' fallback). Events reconcile a subscription by its
    // "PAYPAL-<id>" reference and drive activation/cancellation.
    // ------------------------------------------------------------------
    private function paypal(): void
    {
        $rawBody = file_get_contents('php://input') ?: '';
        if ($rawBody === '') {
            http_response_code(400);
            echo 'empty body';
            return;
        }

        $event     = json_decode($rawBody, true);
        $eventType = is_array($event) ? (string) ($event['event_type'] ?? '') : '';

        if ($eventType === '' || !is_array($event['resource'] ?? null)) {
            http_response_code(400);
            echo 'bad payload';
            return;
        }

        $gateway  = null;
        $webhookId = '';

        foreach ($this->processorRows('paypal') as $row) {
            $g = \App\Core\PayPalGateway::fromConfig($row);
            if ($g !== null) {
                $gateway   = $g;
                $webhookId = \App\Core\PayPalGateway::webhookId($row);
                break;
            }
        }

        // Fail closed: a PayPal webhook is only trusted after its signature is
        // verified against the configured webhook id and the PayPal
        // transmission headers. Any missing piece (credentials not configured,
        // no webhook id, missing/partial headers, bad or unverifiable
        // signature) rejects the event instead of processing it, so a crafted
        // request can never activate/cancel a subscription.
        if ($gateway === null || $webhookId === '') {
            error_log('[webhooks/paypal] rejected: no PayPal credentials/webhook id configured');
            http_response_code(503);
            echo 'webhook not configured';
            return;
        }

        $authAlgo = (string) $this->request->header('Paypal-Auth-Algo');
        $certUrl  = (string) $this->request->header('Paypal-Cert-Url');
        $transId  = (string) $this->request->header('Paypal-Transmission-Id');
        $transTime = (string) $this->request->header('Paypal-Transmission-Time');
        $sig      = (string) $this->request->header('Paypal-Transmission-Sig');

        if ($authAlgo === '' || $certUrl === '' || $transId === ''
            || $transTime === '' || $sig === '') {
            error_log('[webhooks/paypal] rejected: missing PayPal transmission headers');
            http_response_code(400);
            echo 'missing transmission headers';
            return;
        }

        try {
            $ok = $gateway->verifyWebhookSignature(
                $webhookId,
                $authAlgo,
                $certUrl,
                $transId,
                $transTime,
                $sig,
                $rawBody
            );

            if (!$ok) {
                http_response_code(400);
                echo 'bad signature';
                return;
            }
        } catch (\Throwable $e) {
            error_log('[webhooks/paypal] signature verification failed: ' . $e->getMessage());
            http_response_code(500);
            echo 'verification error';
            return;
        }

        $resourceId = (string) ($event['resource']['id'] ?? '');
        $ref        = 'PAYPAL-' . $resourceId;

        // One-off order captures (PPV unlocks / tips): no subscription row is
        // involved. The order id was stored on the pending purchase as
        // gateway_ref, so settlement/refund events reconcile it idempotently.
        if (in_array($eventType, [
            'PAYMENT.CAPTURE.COMPLETED',
            'PAYMENT.CAPTURE.REFUNDED',
            'PAYMENT.CAPTURE.REVERSED',
            'PAYMENT.CAPTURE.DENIED',
            'PAYMENT.CAPTURE.PENDING',
        ], true)) {
            $orderId = (string) ($event['resource']['supplementary_data']['related_ids']['order_id'] ?? '');
            if ($orderId !== '') {
                if ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
                    Purchase::settleByReference('paypal', $orderId);
                } else {
                    Purchase::refundByReference('paypal', $orderId);
                }
            }
            echo 'ok';
            return;
        }

        // A renewal arrives as a PAYMENT, and a payment's id is the sale's,
        // not the subscription's. The sale carries the subscription it belongs
        // to in billing_agreement_id, so the row is looked up by both.
        $subscription = $this->findByPayPalRef($ref);
        if ($subscription === null) {
            $agreementId = (string) ($event['resource']['billing_agreement_id'] ?? '');
            if ($agreementId !== '') {
                $subscription = $this->findByPayPalRef('PAYPAL-' . $agreementId);
            }
        }
        if ($subscription === null) {
            error_log(sprintf(
                '[webhooks/paypal] no matching subscription for %s (%s) resource=%s agreement=%s',
                $ref,
                $eventType,
                $resourceId,
                (string) ($event['resource']['billing_agreement_id'] ?? '-')
            ));
            echo 'no matching subscription';
            return;
        }

        $subId = (int) $subscription['id'];

        switch ($eventType) {
            case 'BILLING.SUBSCRIPTION.ACTIVATED':
            case 'BILLING.SUBSCRIPTION.APPROVED':
                // The subscription exists now. The payment that goes with it
                // grants the first period.
                if (in_array((string) $subscription['status'], Subscription::APPROVABLE, true)) {
                    Subscription::activateWithTransaction($subId, $ref);
                    $this->notifyPayment('PayPal', $subId, $ref);
                }
                echo 'ok';
                return;

            case 'PAYMENT.SALE.COMPLETED':
                // A payment: the first one, or a renewal of the term that is
                // running out. The sale's id identifies the payment, so a
                // replayed postback grants nothing.
                $this->countPayPalPayment($subId, $event, $resourceId);
                echo 'ok';
                return;

            case 'BILLING.SUBSCRIPTION.CANCELLED':
                Subscription::cancel($subId);
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'PayPal webhook: subscription cancelled',
                    null,
                    ['paypal_subscription_id' => $resourceId, 'event' => $eventType]
                );
                echo 'cancelled';
                return;

            case 'BILLING.SUBSCRIPTION.SUSPENDED':
                Database::run(
                    "UPDATE subscriptions
                     SET status = 'past_due', past_due_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status = 'active'",
                    [$subId]
                );
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'PayPal webhook: subscription suspended',
                    null,
                    ['paypal_subscription_id' => $resourceId, 'event' => $eventType]
                );
                Lifecycle::onPastDue($subId);
                echo 'flagged';
                return;

            case 'BILLING.SUBSCRIPTION.EXPIRED':
                Database::run(
                    "UPDATE subscriptions SET status = 'expired', expires_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('active', 'past_due')",
                    [$subId]
                );
                AuditLog::record(
                    (int) $subscription['user_id'],
                    'update',
                    'subscription',
                    $subId,
                    'PayPal webhook: subscription expired',
                    null,
                    ['paypal_subscription_id' => $resourceId, 'event' => $eventType]
                );
                Lifecycle::onExpired($subId);
                echo 'expired';
                return;

            case 'PAYMENT.SALE.DENIED':
                Lifecycle::onPaymentFailed($subId);
                error_log('[webhooks/paypal] ' . $eventType . ' for subscription ' . $subId);
                echo 'noted';
                return;

            case 'PAYMENT.SALE.REFUNDED':
            case 'PAYMENT.SALE.REVERSED':
                error_log('[webhooks/paypal] ' . $eventType . ' for subscription ' . $subId);
                echo 'noted';
                return;

            default:
                error_log('[webhooks/paypal] unhandled event: ' . $eventType . ' for ' . $ref);
                echo 'unhandled: ' . $eventType;
                return;
        }
    }

    /**
     * Locate a subscription by its PayPal reference. Prefers a pending
     * signup (whose placeholder ref was inserted on subscribe), but also
     * matches existing rows so renewals/cancellations can be reconciled.
     */
    private function findByPayPalRef(string $ref): ?array
    {
        $row = Database::run(
            'SELECT * FROM subscriptions WHERE transaction_ref = ? ORDER BY id DESC LIMIT 1',
            [$ref]
        )->fetch();

        return $row ?: null;
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /**
     * Heuristic for "this postback tells us a member cancelled": explicit
     * flags some billers send, or a decline-style responseCode arriving
     * together with an existing-subscription reference (rebill declines are
     * de-facto cancellations).
     */
    private function looksLikeCancellation(): bool
    {
        foreach (['action', 'event', 'type', 'status', 'notification'] as $key) {
            $v = strtolower($this->payload($key, ''));

            if (in_array($v, ['cancel', 'cancelled', 'canceled', 'cancellation'], true)) {
                return true;
            }
        }

        if ($this->payload('cancellation', '') !== '' || $this->payload('cancel', '') !== ''
            || strtolower($this->payload('responseCode', '')) === '2') {
            return true;
        }

        return false;
    }

    /**
     * Cancel every ACTIVE subscription whose transaction_ref equals
     * <prefix><billerId> for one of the given biller ids. Returns how many
     * memberships were terminated.
     */
    private function cancelByTransactionPrefix(string $prefix, array $billerIds): int
    {
        $n = 0;

        foreach (array_unique(array_filter(array_map('trim', $billerIds))) as $id) {
            $stmt = Database::run(
                "UPDATE subscriptions
                 SET status = 'cancelled',
                     expires_at = LEAST(COALESCE(expires_at, CURRENT_TIMESTAMP), CURRENT_TIMESTAMP),
                     updated_at = CURRENT_TIMESTAMP
                 WHERE status = 'active' AND transaction_ref = ?",
                [$prefix . $id]
            );

            if ($stmt) {
                $n += $stmt->rowCount();
            }
        }

        return $n;
    }

    /**
     * Count a Braintree payment and extend the subscription it belongs to.
     *
     * The transaction id identifies the payment, so a replayed postback
     * grants nothing. Braintree's notification carries the time of the
     * transaction, which is what says whether the payment is for the term
     * that is running out.
     */
    private function countBraintreePayment(int $subId, array $subscription, string $btId,
        string $txId, array $notification): void
    {
        $paymentKey = 'braintree:' . ($txId !== '' ? $txId : $btId);
        $receipt = trim((string) ($notification['order_id'] ?? ''));
        if ($receipt === '') {
            $receipt = $txId !== '' ? $txId : $btId;
        }
        $paidAt = (string) ($notification['timestamp'] ?? '');

        $result = Subscription::renew($subId, $paymentKey, $paidAt, $receipt);

        if ($result === 'cancelled') {
            // The member may have been charged after cancelling. Access does
            // not come back, but the admin has to reconcile the payment.
            $this->notifyPayment('Braintree', $subId, 'BT-' . $txId, 'a payment arrived for a cancelled membership');
            error_log('[webhooks/braintree] a payment for a CANCELLED subscription #' . $subId . ' (transaction ' . $txId . ')');
            return;
        }

        if ($result !== 'renewed') {
            return;
        }

        $this->notifyPayment('Braintree', $subId, 'BT-' . $txId);
        Lifecycle::onPaymentReceived($subId, $paymentKey, $receipt);
    }

    /**
     * Count a PayPal payment and extend the subscription it belongs to.
     *
     * The payment is the sale: its id is what makes the postback idempotent
     * and what the member is shown as the receipt. The gateway's invoice
     * number is used for the receipt when it gave one.
     */
    private function countPayPalPayment(int $subId, array $event, string $saleId): void
    {
        $receipt = trim((string) ($event['resource']['invoice_number'] ?? ''));
        if ($receipt === '') {
            $receipt = $saleId;
        }
        // PayPal webhook payloads carry create_time, not event_time (the
        // sale's resource.create_time is when the payment completed). Reading
        // the missing event_time left $paidAt empty, which switched off
        // renew()'s early-payment guard: the first PAYMENT.SALE.COMPLETED
        // after activation then granted a second month and recorded a
        // duplicate renewal charge for the same payment. Accept all three
        // spellings so an API change cannot silently break this again.
        $paidAt = (string) ($event['resource']['create_time']
            ?? $event['create_time']
            ?? $event['event_time']
            ?? '');

        $result = Subscription::renew($subId, 'paypal:' . $saleId, $paidAt, $receipt);

        if ($result === 'cancelled') {
            // The member may have been charged after cancelling. Access does
            // not come back, but the admin has to reconcile the payment.
            $this->notifyPayment('PayPal', $subId, 'PAYPAL-' . $saleId, 'a payment arrived for a cancelled membership');
            error_log('[webhooks/paypal] a payment for a CANCELLED subscription #' . $subId . ' (sale ' . $saleId . ')');
            return;
        }

        if ($result !== 'renewed') {
            return;
        }

        $this->notifyPayment('PayPal', $subId, 'PAYPAL-' . $saleId);
        Lifecycle::onPaymentReceived($subId, 'paypal:' . $saleId, $receipt);
    }

    /**
     * Best-effort admin email after an automated (webhook) payment: who,
     * which plan, how much, which reference. Never blocks the postback.
     *
     * $note says something extra about the payment - used when a payment
     * arrived for a cancelled membership, which the admin has to reconcile.
     */
    private function notifyPayment(string $provider, int $subscriptionId, string $ref, string $note = ''): void
    {
        try {
            $row = Database::run(
                'SELECT s.price_paid, p.name AS plan, p.billing_cycle, u.email
                 FROM subscriptions s
                 LEFT JOIN plans p ON p.id = s.plan_id
                 LEFT JOIN users u ON u.id = s.user_id
                 WHERE s.id = ?',
                [$subscriptionId]
            )->fetch();

            Mailer::adminAlert(
                'payment-' . $ref,
                sprintf('New %s payment: %s (%s)',
                    $provider,
                    number_format((float) ($row['price_paid'] ?? 0), 2),
                    $row['email'] ?? 'unknown user'),
                sprintf(
                    "%s just paid %s via %s for the \"%s\" plan (%s).\nReference: %s%s",
                    $row['email'] ?? 'unknown user',
                    number_format((float) ($row['price_paid'] ?? 0), 2),
                    $provider,
                    $row['plan'] ?? '?',
                    $row['billing_cycle'] ?? '?',
                    $ref,
                    $note !== '' ? "\n" . $note : ''
                ),
                604800
            );
        } catch (\Throwable $e) {
            error_log('[webhooks] payment notification failed: ' . $e->getMessage());
        }
    }

    /**
     * POST value with GET fallback (some billers send status pings via GET).
     */
    private function payload(string $key, string $default = ''): string
    {
        if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
            return trim((string) $_POST[$key]);
        }

        if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
            return trim((string) $_GET[$key]);
        }

        return $default;
    }

    /**
     * Every processor row configured for a provider (used to locate shared
     * secrets without knowing which row a checkout came from).
     */
    private function processorRows(string $provider): array
    {
        return Database::run(
            'SELECT * FROM payment_processors WHERE LOWER(provider) = ? ORDER BY enabled DESC, id ASC',
            [$provider]
        )->fetchAll();
    }

    /**
     * Find the pending subscription a postback belongs to: first try every
     * reference the biller may have echoed back, then fall back to the most
     * recent pending signup for that provider.
     */
    private function pendingForProvider(string $provider, array $refs): ?array
    {
        $rows = $this->processorRows($provider);

        if ($rows === []) {
            return null;
        }

        $ids         = array_column($rows, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params       = $ids;

        $sql    = "SELECT * FROM subscriptions WHERE status = 'pending' AND payment_processor_id IN ($placeholders)";
        $cleanRefs = [];

        foreach ($refs as $ref) {
            if ($ref !== '' && strpos($ref, 'PENDING-') === 0) {
                $cleanRefs[] = $ref;
            }
        }

        if ($cleanRefs !== []) {
            $ph = implode(',', array_fill(0, count($cleanRefs), '?'));
            $sql .= " AND transaction_ref IN ($ph)";
            $params = array_merge($params, $cleanRefs);
        }

        $sql .= ' ORDER BY id DESC LIMIT 1';

        $row = Database::run($sql, $params)->fetch();

        return $row ?: null;
    }
}
