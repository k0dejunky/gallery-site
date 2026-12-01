<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Request;
use App\Core\Router;
use App\Models\Traffic;

require __DIR__ . '/../app/bootstrap.php';

// Never print PHP warnings/notices inline (they corrupt HTML/JSON/SSE and
// leak internals). The error handler below still records them to the app log.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}

// Global error/exception handling: log structured details to the app log and
// render a safe, non-leaking 500 page. Without this, an uncaught Throwable in
// a controller would surface a raw PHP fatal (and potentially stack trace) to
// the visitor. The handlers are registered before any request is dispatched.
$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$appLog = $logDir . '/php-error.log';

$renderError = static function (int $status, string $message = 'Something went wrong.'): void {
    if (headers_sent()) {
        return;
    }
    http_response_code($status);
    $view = __DIR__ . '/../views/errors/' . ($status === 404 ? '404' : 'error') . '.php';
    if (is_file($view)) {
        require $view;
    } else {
        echo 'An error occurred.';
    }
};

set_exception_handler(function (Throwable $e) use ($appLog, $renderError): void {
    // A database that is restarting is not an application bug. Database::run()
    // already retried once; if it STILL cannot reach MySQL, the honest answer
    // is 503 + Retry-After (search engines and browsers retry those) rather
    // than a 500 and an "Uncaught ..." line that reads like six code faults.
    // Seen on 2026-11-12 when unattended-upgrades restarted mysqld for 13s.
    if (\App\Core\Database::isUnavailable($e)) {
        @file_put_contents($appLog, sprintf(
            "[%s] [db-unavailable] %s in %s:%d\n",
            date('Y-m-d H:i:s'),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ), FILE_APPEND | LOCK_EX);

        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 5');
        }

        try {
            $view = __DIR__ . '/../views/errors/503.php';
            if (is_file($view)) {
                require $view;
            } else {
                echo 'Temporarily unavailable. Please try again in a moment.';
            }
        } catch (Throwable $inner) {
            // The error page itself must never throw: no database, no theme.
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta name="robots" content="noindex"><title>Briefly unavailable</title>'
                . '<h1>Briefly unavailable</h1><p>Please try again in a moment.</p>';
        }

        return;
    }

    $line = sprintf(
        '[%s] Uncaught %s: %s in %s:%d%s',
        date('Y-m-d H:i:s'),
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        PHP_EOL . $e->getTraceAsString()
    );
    @file_put_contents($appLog, $line . "\n", FILE_APPEND | LOCK_EX);

    $renderError(500);
});

set_error_handler(function (int $severity, string $message, string $file, int $line) use ($appLog): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    @file_put_contents(
        $appLog,
        sprintf("[%s] PHP error [%d]: %s in %s:%d\n", date('Y-m-d H:i:s'), $severity, $message, $file, $line),
        FILE_APPEND | LOCK_EX
    );
    // Return true: we have logged the error and suppressed the normal PHP
    // pipeline so nothing is echoed into the response.
    return true;
});

$configurationValid = (require __DIR__ . '/../config/validate.php')();
if (!$configurationValid) {
    if (PHP_SAPI === 'cli') exit(1);
    http_response_code(503);
    header('Retry-After: 600');
    require __DIR__ . '/../views/errors/503.php';
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    $sessionPath = rtrim((string) config('app.base_path'), '/') ?: '/';
    $isSecure    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $sessionPath,
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

Auth::start();

// PageCache keeps request-scoped hero/claim state in statics; PHP-FPM reuses
// worker processes across requests so it must be reset here every time.
\App\Core\PageCache::reset();

// Maintenance mode: when storage/maintenance.flag exists, everyone except
// staff gets a downtime page. Admin area, login, cron and file serving stay
// reachable so staff can still work and the login page keeps its art.
$maintenanceFlag = dirname(__DIR__) . '/storage/maintenance.flag';

if (is_file($maintenanceFlag)) {
    $request = new Request();
    $path    = rtrim((string) $request->uri(), '/');

    $allowedPrefixes = ['/admin', '/health', '/login', '/files', '/cron', '/assets', '/webhooks', '/verify-email'];
    $allowed = false;

    foreach ($allowedPrefixes as $prefix) {
        if ($path === $prefix || strpos($path . '/', $prefix . '/') === 0) {
            $allowed = true;
            break;
        }
    }

    if (!$allowed && !Auth::isAdmin()) {
        http_response_code(503);
        header('Retry-After: 600');
        require __DIR__ . '/../views/errors/503.php';
        exit;
    }
}

$routes = require __DIR__ . '/../config/routes.php';
$request = new Request();

// Enforced CSP with a per-request script nonce. script-src is strict
// (strict-dynamic + nonce; no unsafe-inline) and script-src-attr is now
// omitted entirely - every behaviour is delegated through data-* attributes
// consumed by the nonce'd inline-handler module in views/layout.php, so no
// inline event handler (onclick/onsubmit/onerror) is allowed anywhere.
// Every server-rendered <script> carries the nonce; PayPal/Braintree/GTM
// domains remain listed for the strict-dynamic fallback.
// Violations still post to the collector so tuning stays data-driven.
// Style policy. Elements (<style>) require the request nonce, so an
// injected stylesheet is dead even though the ~800 style="" attributes are
// still allowed by style-src-attr while the migration finishes. The legacy
// `style-src 'self' 'unsafe-inline'` stays as the fallback for browsers that
// do not implement style-src-elem (Safari): there it keeps today's behaviour
// instead of breaking the page.
//
// The payment pages are EXEMPT. The PayPal SDK injects four of its own
// <style> elements with no nonce, and a third party cannot be nonced.
$paymentStylePage = in_array($request->uri(), ['/membership', '/membership/my'], true);
$styleSrc = $paymentStylePage
    ? "style-src 'self' 'unsafe-inline'; "
    : "style-src 'self' 'unsafe-inline'; "
        . "style-src-elem 'self' 'nonce-" . CSP_NONCE . "'; "
        . "style-src-attr 'unsafe-inline'; ";

if (!headers_sent() && defined('CSP_NONCE')) {
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . CSP_NONCE . "' 'strict-dynamic' "
        . 'https://www.googletagmanager.com https://js.braintreegateway.com https://assets.braintreegateway.com https://www.paypal.com; '
        . "object-src 'none'; base-uri 'self'; form-action 'self'; "
        . $styleSrc
        . "img-src 'self' data: blob: "
        . 'https://www.paypalobjects.com https://www.paypal.com; '
        . "font-src 'self' data: https://assets.braintreegateway.com; "
        . "media-src 'self' blob:; connect-src 'self' "
        . 'https://api.braintreegateway.com https://client-analytics.braintreegateway.com https://*.braintree-api.com '
        . 'https://api.paypal.com https://api-m.paypal.com '
        . 'https://www.paypal.com https://www.sandbox.paypal.com '
        . 'https://www.googletagmanager.com https://www.google-analytics.com https://analytics.google.com; '
        // assets.braintreegateway.com hosts the Hosted Fields iframe itself,
        // and c.paypal.com / cardinalcommerce are the PayPal and 3-D Secure
        // frames the checkout can open. Their absence is why the Braintree
        // pages used to replace this whole policy with a weaker one.
        . "frame-src 'self' https://assets.braintreegateway.com https://client-analytics.braintreegateway.com "
        . 'https://c.paypal.com https://*.paypal.com https://*.cardinalcommerce.com; '
        // The report-uri has to be ABSOLUTE: the CSP grammar wants a URI,
        // and a relative one is not a valid target, so the browser had
        // nowhere to post the violation reports to.
        . "frame-ancestors 'self'; report-uri " . absolute_url('/webhooks/csp-report')
    );
}

Traffic::capture($request);
(new Router($routes))->dispatch($request);
