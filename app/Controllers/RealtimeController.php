<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Realtime;
use App\Models\ChatMessage;
use App\Models\Subscription;

/**
 * Issues the short-lived tokens the browser hands to the realtime SSE hub
 * (bin/realtime_hub.php). Every scope re-checks the same rule the matching
 * HTTP endpoint enforces, so a token can never grant more than the session
 * already has at issue time.
 *
 *   GET /realtime/token?scope=chat
 *   GET /realtime/token?scope=admin_chat&conversation=ID
 *   GET /realtime/token?scope=live
 */
final class RealtimeController extends Controller
{
    public function token(): void
    {
        $user = Auth::user();
        if ($user === null) {
            $this->json(['ok' => false, 'error' => 'Login required.'], 401);
            return;
        }

        $userId = (int) $user['id'];
        $scopeRaw = $this->request->query('scope', '');
        $scope = is_string($scopeRaw) ? trim($scopeRaw) : '';

        switch ($scope) {
            case 'chat':
                if (!ChatMessage::canChat($userId)) {
                    $this->json(['ok' => false, 'error' => 'Chat is not available for this account.'], 403);
                    return;
                }
                $claims = ['scope' => 'chat', 'uid' => $userId];
                break;

            case 'admin_chat':
                if (!Auth::isAdmin() || !Auth::can('chat')) {
                    $this->json(['ok' => false, 'error' => 'Chat permission is required.'], 403);
                    return;
                }
                $cidRaw = $this->request->query('conversation', 0);
                $cid = is_scalar($cidRaw) ? (int) $cidRaw : 0;
                if ($cid <= 0) {
                    $this->json(['ok' => false, 'error' => 'A conversation is required.'], 400);
                    return;
                }
                if (ChatMessage::find($cid) === null) {
                    $this->json(['ok' => false, 'error' => 'Conversation not found.'], 404);
                    return;
                }
                $claims = ['scope' => 'admin_chat', 'uid' => $userId, 'cid' => $cid];
                break;

            case 'live':
                // Same rule as LiveSession::validPlaybackToken(): admins always
                // qualify; members need an active subscription.
                if (!Auth::isAdmin() && !Subscription::isActive($userId)) {
                    $this->json(['ok' => false, 'error' => 'A membership is required to watch live.'], 403);
                    return;
                }
                $claims = ['scope' => 'live', 'uid' => $userId];
                break;

            default:
                $this->json(['ok' => false, 'error' => 'Unknown realtime scope.'], 400);
                return;
        }

        try {
            $token = Realtime::issueToken($claims);
        } catch (\Throwable $e) {
            error_log('[realtime] token issue failed: ' . $e->getMessage());
            $this->json(['ok' => false, 'error' => 'Realtime is not configured.'], 500);
            return;
        }

        $this->json([
            'ok'     => true,
            'token'  => $token,
            'stream' => url('/realtime/stream'),
        ]);
    }
}
