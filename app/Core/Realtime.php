<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Short-lived HMAC tokens for the realtime SSE hub.
 *
 * The hub (bin/realtime_hub.php) runs as a long-lived CLI process outside the
 * web request, so it cannot see the PHP session. Browsers exchange their
 * session for a small signed token at GET /realtime/token and hand that token
 * to the hub on the EventSource URL. The token carries only what the hub needs
 * to scope the stream (scope, user id, optional conversation id) and an expiry,
 * so it is useless for anything else and expires on its own.
 *
 * Format: base64url(json payload) . '.' . hex hmac-sha256
 * Secret: REALTIME_SECRET, falling back to GALLERY_MEDIA_KEY (both boxes have a
 * media key; a missing secret fails closed).
 */
final class Realtime
{
    public const SCOPES = ['chat', 'admin_chat', 'live'];

    private const DEFAULT_TTL = 3600;

    private static function secret(): string
    {
        return (string) env_value('REALTIME_SECRET', env_value('GALLERY_MEDIA_KEY', ''));
    }

    /**
     * Mint a token for the given claims (scope, uid, optional cid). The expiry
     * is always set here from $ttl, never trusted from the caller's array.
     */
    public static function issueToken(array $claims, int $ttl = self::DEFAULT_TTL): string
    {
        $secret = self::secret();
        if ($secret === '') {
            throw new \RuntimeException('Realtime secret is not configured.');
        }

        $payload = [
            'scope' => (string) ($claims['scope'] ?? ''),
            'uid'   => (int) ($claims['uid'] ?? 0),
        ];
        if (array_key_exists('cid', $claims) && $claims['cid'] !== null) {
            $payload['cid'] = (int) $claims['cid'];
        }
        $payload['exp'] = time() + max(1, $ttl);

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode realtime token.');
        }

        $encoded = self::b64urlEncode($json);
        $signature = hash_hmac('sha256', $encoded, $secret);

        return $encoded . '.' . $signature;
    }

    /**
     * Verify a token and return its claims, or null when it is malformed,
     * badly signed, has an unknown scope, or has expired. Comparison of the
     * signature is constant-time.
     *
     * @return array{scope:string,uid:int,exp:int,cid?:int}|null
     */
    public static function verifyToken(string $token): ?array
    {
        $secret = self::secret();
        if ($secret === '' || $token === '') {
            return null;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $signature] = $parts;
        if ($encoded === '' || $signature === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $encoded, $secret);
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $json = self::b64urlDecode($encoded);
        if ($json === null) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }

        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp <= time()) {
            return null;
        }

        $scope = (string) ($payload['scope'] ?? '');
        $uid = (int) ($payload['uid'] ?? 0);
        if ($uid <= 0 || !in_array($scope, self::SCOPES, true)) {
            return null;
        }

        $out = [
            'scope' => $scope,
            'uid'   => $uid,
            'exp'   => $exp,
        ];

        if (array_key_exists('cid', $payload) && $payload['cid'] !== null) {
            $cid = (int) $payload['cid'];
            if ($cid <= 0) {
                return null;
            }
            $out['cid'] = $cid;
        }

        // Admin streams are always scoped to one conversation.
        if ($scope === 'admin_chat' && empty($out['cid'])) {
            return null;
        }

        return $out;
    }

    private static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        if ($remainder > 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
