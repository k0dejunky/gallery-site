<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\FavoriteCategory;
use App\Models\Plan;
use App\Models\ServerOptimizations;
use App\Models\SiteConfig;
use App\Models\Subscription;
use App\Models\Theme;
use App\Models\User;

class SettingsController extends Controller
{
    private function settingsPath(): string
    {
        return in_array($this->request->query('se', ''), ['1', 'user'], true) ? '/settings?se=user' : '/settings';
    }

    private function siteEditorPreview(): bool
    {
        return $this->request->query('se', '') === 'user';
    }

    /**
     * Settings require an authenticated user. The site-editor preview (GET only)
     * may be viewed unauthenticated; every state-changing (POST) action still
     * requires a logged-in user.
     */
    public function __construct(Request $request)
    {
        parent::__construct($request);
        $isPreviewGet = $this->siteEditorPreview() && $request->method() === 'GET';
        if (!$isPreviewGet) {
            Auth::requireLogin();
        }
    }

    /**
     * Show the settings page (favourites + password change). Admins get the
     * admin-styled variant, regular users the standard layout.
     */
    public function show(): void
    {
        $isPreview = $this->siteEditorPreview();
        $user = $isPreview ? ['id' => 0, 'email' => '', 'theme_preset' => '', 'billing_first_name' => ''] : Auth::user();
        $active = $isPreview ? null : Subscription::activeFor((int) $user['id']);
        $themeEligible = $isPreview ? false : Auth::canUseCustomTheme();
        $themePresets = [];

        if ($themeEligible) {
            foreach (Theme::presets() as $preset) {
                if (($preset['scope'] ?? Theme::SCOPE_SITE) !== Theme::SCOPE_SITE) {
                    continue;
                }
                $full = Theme::loadPreset($preset['slug']);
                if ($full !== null) {
                    $theme = Theme::userTheme($preset['slug']);
                    $theme['title_image_url'] = url($theme['title_image']);
                    $themePresets[] = [
                        'slug' => $preset['slug'],
                        'name' => $preset['name'],
                        'theme' => $theme,
                    ];
                }
            }
        }

        $data = [
            'categories'      => $isPreview ? [] : Category::all(),
            'favorites'       => $isPreview ? [] : FavoriteCategory::forUser((int) $user['id']),
            'favoritesLocked' => $isPreview ? true : !Auth::hasMembershipLevel(Plan::SILVER_LEVEL),
            'themeEligible'   => $themeEligible,
            'themePresets'    => $themePresets,
            'themeSelected'   => $user['theme_preset'] ?? '',
            'themeDefault'    => (static function (): array {
                $theme = Theme::userTheme();
                $theme['title_image_url'] = url($theme['title_image']);
                return $theme;
            })(),
            'emailUnverified' => !$isPreview && empty($user['email_verified_at']),
            'user'            => $user,
            'siteEditorPreview' => $isPreview,
            'siteTimezone'    => SiteConfig::timezone(),
            'siteTimezones'   => site_timezones(),
            // Super admins see the operator chat bridge connection details.
            'chatBridge'      => $this->chatBridgeForAdmin($isPreview),
            // Super admins can tune server optimizations (shown on /settings).
            'serverOpt'       => $isPreview ? [] : ServerOptimizations::all(),
            'serverOptStatus' => $isPreview ? null : $this->serverOptimizationStatus(),
            'serverOptCanApply' => !$isPreview && ($user['role'] ?? '') === 'super_admin',
        ];

        if (Auth::isAdmin() && !$isPreview) {
            $this->viewAdmin('settings', $data);
            return;
        }

        $this->view('settings', $data);
    }

    /**
     * Save the selected site preset for an eligible Platinum-or-higher
     * member (yearly/lifetime levels also qualify).
     */
    public function updateTheme(): void
    {
        $user = Auth::user();
        if (!Auth::canUseCustomTheme()) {
            $this->flash('error', 'Theme selection requires a Platinum or higher membership.');
            $this->redirect($this->settingsPath());
        }

        $slug = trim((string) $this->request->post('theme_preset', ''));
        if ($slug !== '') {
            $preset = Theme::loadPreset($slug);
            if (!is_array($preset) || ($preset['scope'] ?? Theme::SCOPE_SITE) !== Theme::SCOPE_SITE) {
                $this->flash('error', 'That user theme is not available.');
                $this->redirect($this->settingsPath());
            }
        }

        User::updateThemePreset((int) $user['id'], $slug !== '' ? $slug : null);
        $this->flash('success', 'User theme updated.');
        $this->redirect($this->settingsPath());
    }

    /**
     * Change the logged-in user's password after verifying the current one.
     */
    public function updatePassword(): void
    {
        $current = (string) $this->request->post('current_password', '');
        $new     = (string) $this->request->post('new_password', '');
        $confirm = (string) $this->request->post('confirm_password', '');

        if ($new !== $confirm) {
            $this->flash('error', 'New passwords do not match.');
            $this->redirect($this->settingsPath());
        }

        $error = Auth::changePassword(Auth::user()['id'], $current, $new);

        if ($error !== null) {
            $this->flash('error', $error);
            $this->redirect($this->settingsPath());
        }

        $this->flash('success', 'Password changed.');
        $this->redirect($this->settingsPath());
    }

    /**
     * Replace the current user's favourite categories from the settings form.
     */
    public function updateFavorites(): void
    {
        Auth::requireMembershipLevel(
            Plan::SILVER_LEVEL,
            'Selecting favorite categories requires at least a Silver level membership.'
        );

        $categoryIds = $this->request->post('categories', []);
        $categoryIds = is_array($categoryIds) ? $categoryIds : [];

        FavoriteCategory::replace((int) Auth::user()['id'], $categoryIds);

        $this->flash('success', 'Favorite categories updated.');
        $this->redirect($this->settingsPath());
    }

    public function updateProfile(): void
    {
        $user = Auth::user();
        $fields = ['billing_first_name', 'billing_last_name', 'billing_address_line1', 'billing_address_line2', 'billing_city', 'billing_state', 'billing_zip', 'billing_country'];
        $values = [];
        foreach ($fields as $field) {
            $value = trim((string) $this->request->post($field, ''));
            if (mb_strlen($value) > ($field === 'billing_address_line1' || $field === 'billing_address_line2' ? 255 : 100)) {
                $this->flash('error', 'Please keep profile fields within their allowed length.');
                $this->redirect($this->settingsPath());
            }
            $values[$field] = $value;
        }
        if ($values['billing_country'] !== '' && !preg_match('/\A[A-Za-z]{2}\z/', $values['billing_country'])) {
            $this->flash('error', 'Country must be a two-letter code.');
            $this->redirect($this->settingsPath());
        }
        User::updateBillingProfile((int) $user['id'], ...array_values($values));
        $this->flash('success', 'Profile details updated.');
        $this->redirect($this->settingsPath());
    }

    /**
     * Notification preferences (default ON, opt-out): a member can switch off
     * the "new gallery" and "live now" emails independently.
     */
    public function updateNotifications(): void
    {
        $user = Auth::user();

        \App\Core\Database::run(
            'UPDATE users SET notify_new_gallery = ?, notify_live = ?, notify_chat_reply = ? WHERE id = ?',
            [
                $this->request->post('notify_new_gallery') === '1' ? 1 : 0,
                $this->request->post('notify_live') === '1' ? 1 : 0,
                $this->request->post('notify_chat_reply') === '1' ? 1 : 0,
                (int) $user['id'],
            ]
        );

        $this->flash('success', 'Notification preferences updated.');
        $this->redirect($this->settingsPath());
    }

    public function logoutEverywhere(): void
    {
        $user = Auth::user();
        Auth::logoutEverywhere((int) $user['id']);
        Auth::logout();
        header('Location: ' . url('/login'));
        exit;
    }

    /**
     * Change the site-wide display timezone. Admins only: every date shown
     * across the site is translated to the configured offset.
     */
    public function updateTimezone(): void
    {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Only administrators can change the site timezone.');
            $this->redirect($this->settingsPath());
            return;
        }

        $timezone = trim((string) $this->request->post('timezone', ''));
        SiteConfig::setTimezone($timezone);

        AuditLog::record(
            (int) Auth::user()['id'],
            'update',
            'site_config',
            0,
            'Site timezone set to ' . SiteConfig::timezone()
        );

        $this->flash('success', 'Site timezone updated. Dates now display in ' . SiteConfig::timezone() . '.');
        $this->redirect($this->settingsPath());
    }

    /**
     * Save server optimization settings (super admins only). Stores the
     * desired values; nothing touches the live server until "Apply".
     */
    public function updateServerOptimizations(): void
    {
        $user = Auth::user();
        if (($user['role'] ?? '') !== 'super_admin') {
            $this->flash('error', 'Only super administrators can change server optimizations.');
            $this->redirect('/settings');
            return;
        }

        $incoming = [];
        foreach (ServerOptimizations::defaults() as $key => $default) {
            if ($this->request->post($key) !== null) {
                $incoming[$key] = $this->request->post($key);
            }
        }

        if ($incoming === []) {
            $this->flash('error', 'No settings submitted.');
            $this->redirect('/settings');
            return;
        }

        ServerOptimizations::save($incoming);

        AuditLog::record(
            (int) $user['id'],
            'update',
            'server_optimizations',
            0,
            'Server optimization settings saved: ' . json_encode(ServerOptimizations::all())
        );

        $this->flash('success', 'Server optimization settings saved. Click "Apply to server" to activate them.');
        $this->redirect('/settings');
    }

    /**
     * Apply saved server optimization settings via the scoped root helper
     * (super admins only). Reloads services and records a status file.
     */
    public function applyServerOptimizations(): void
    {
        $user = Auth::user();
        if (($user['role'] ?? '') !== 'super_admin') {
            $this->flash('error', 'Only super administrators can apply server optimizations.');
            $this->redirect('/settings');
            return;
        }

        // PHP_BINARY under FPM is the php-fpm master, not a CLI interpreter,
        // and the sudoers rule only allows this explicit CLI path.
        $phpBin = '/usr/bin/php';
        $script = dirname(__DIR__, 2) . '/bin/apply_server_optimizations.php';
        $cmd = 'sudo -n ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' 2>&1';
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        $summary = trim(implode(' ', $out));

        AuditLog::record(
            (int) $user['id'],
            'update',
            'server_optimizations',
            0,
            'Applied server optimizations (rc=' . $rc . '): ' . $summary
        );

        if ($rc === 0) {
            $this->flash('success', 'Server optimizations applied: ' . $summary);
        } else {
            $this->flash('error', 'Server optimizations could NOT be applied (rc=' . $rc . ') — ' . $summary
                . ' (check the www-data sudoers rule for apply_server_optimizations.php).');
        }

        $this->redirect('/settings');
    }

    /**
     * The last apply result (storage/server_optimizations.status.json), or
     * null when the settings have never been applied.
     */
    private function serverOptimizationStatus(): ?array
    {
        $path = dirname(__DIR__, 2) . '/storage/server_optimizations.status.json';
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Generate a fresh TOTP secret and show its provisioning URI so the admin
     * can scan it into an authenticator app before enabling two-factor.
     */
    public function twoFactorSetup(): void
    {
        $user = Auth::user();
        if ($user === null) {
            $this->redirect('/login');
        }

        // An account that is already enrolled must NOT be shown the enrolment
        // screen: it would display a live secret, and "generate a new key"
        // would overwrite the stored one behind an enabled flag - the current
        // authenticator would stop working while the account still demanded a
        // code. Disabling first (which needs a current code) is the safe path.
        if ((int) ($user['totp_enabled'] ?? 0) === 1) {
            $this->flash('success', 'Two-factor is already enabled. Disable it first (you will be asked for a current code) to enrol a new device.');
            $this->redirect('/settings?se=admin#two-factor');
        }

        // Reuse the secret already on the account. Generating one on every GET
        // meant a reload (or a second tab) replaced the secret while the code
        // in the app still came from the previous one, and the enrolment then
        // failed with "invalid code" - the worst possible moment for it.
        $secret = (string) ($user['totp_secret'] ?? '');

        if ($secret === '' || $this->request->query('reset', '') === '1') {
            $secret = \App\Core\Totp::generateSecret();
            \App\Models\User::setTotpSecret((int) $user['id'], $secret);
        }

        $uri = \App\Core\Totp::provisioningUri(
            $secret,
            (string) config('app.site_name', 'Gallery'),
            (string) $user['email']
        );

        $this->flash('success', 'Scan the QR code (or type the secret key) into your authenticator app, then enter the 6-digit code to enable two-factor.');
        $this->viewAdmin('settings_2fa_setup', [
            'secret' => $secret,
            'uri'    => $uri,
            // A privileged account that has not enrolled is FORCED here: the
            // base controller blocks every other page until this is done, so
            // the page must not offer a "Cancel" that leads nowhere.
            'required' => Auth::needsTwoFactorSetup(),
        ]);
    }

    /**
     * Enable two-factor for the current admin after verifying their current
     * TOTP code matches the stored secret.
     */
    public function twoFactorEnable(): void
    {
        $user = Auth::user();
        if ($user === null) {
            $this->redirect('/login');
        }

        $code = (string) $this->request->post('code', '');
        $stored = (string) ($user['totp_secret'] ?? '');

        if ($stored === '' || !\App\Core\Totp::verify($stored, $code)) {
            $this->flash('error', 'The verification code is invalid. Two-factor was not enabled.');
            $this->redirect('/settings?se=admin#two-factor');
        }

        \App\Models\User::enableTotp((int) $user['id']);

        \App\Models\AuditLog::record((int) $user['id'], 'update', 'user_two_factor', (int) $user['id'], 'Enabled two-factor authentication');

        $this->flash('success', 'Two-factor authentication is now enabled.');
        $this->redirect('/settings?se=admin#two-factor');
    }

    /**
     * Disable two-factor for the current admin, confirming with their current
     * TOTP code.
     */
    public function twoFactorDisable(): void
    {
        $user = Auth::user();
        if ($user === null) {
            $this->redirect('/login');
        }

        // Two-factor is mandatory for privileged roles: a stolen session must
        // not be able to turn the protection off.
        if (Auth::requiresTwoFactor($user)) {
            $this->flash('error', 'Two-factor authentication is required for your role and cannot be disabled.');
            $this->redirect('/settings?se=admin#two-factor');
        }

        $code = (string) $this->request->post('code', '');

        if ((int) ($user['totp_enabled'] ?? 0) === 0) {
            $this->flash('success', 'Two-factor authentication is already disabled.');
            $this->redirect('/settings?se=admin#two-factor');
        }

        // Require a valid current code to disable, so a stolen session alone
        // can't turn off the protection.
        $stored = (string) ($user['totp_secret'] ?? '');
        if ($stored === '' || !\App\Core\Totp::verify($stored, $code)) {
            $this->flash('error', 'The verification code is invalid. Two-factor was not disabled.');
            $this->redirect('/settings?se=admin#two-factor');
        }

        \App\Models\User::disableTotp((int) $user['id']);

        \App\Models\AuditLog::record((int) $user['id'], 'update', 'user_two_factor', (int) $user['id'], 'Disabled two-factor authentication');

        $this->flash('success', 'Two-factor authentication is now disabled.');
        $this->redirect('/settings?se=admin#two-factor');
    }

    /**
     * Operator chat bridge connection details, shown only to super admins on
     * their settings page (the Android app needs these to connect).
     *
     * @return array{visible: bool, server_url: string, bridge_token: string}|null
     */
    private function chatBridgeForAdmin(bool $isPreview): ?array
    {
        if ($isPreview) {
            return null;
        }

        $user = Auth::user();
        $isSuperAdmin = $user !== null && ($user['role'] ?? '') === 'super_admin';
        if (!$isSuperAdmin) {
            return null;
        }

        return [
            'visible'      => true,
            'server_url'   => rtrim((string) env_value('APP_URL', url('/')), '/'),
            'bridge_token' => (string) env_value('GALLERY_CHAT_KEY', ''),
        ];
    }
}
