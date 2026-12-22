<?php
declare(strict_types=1);
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

/**
 * Verifier for the short-lived "staff order pass" the idea89 dashboard sends
 * to idea89/staff/order. Format is the same as the identity token minted by
 * CustomerController::meAction: `<payloadB64>.<macB64>`, both base64url with
 * no padding, MAC = HMAC-SHA256(payloadB64, signing secret).
 *
 * Pure logic: no Mage:: calls, so it is unit-testable on its own. Every
 * failure returns null; callers must not tell the caller which check failed.
 */
class Idea89_Assistant_Model_StaffOrderPass
{
    const AUDIENCE      = 'staff_order';
    const MAX_LIFETIME  = 300;
    const MAX_ORDER_REF = 32;

    const ORIGIN_PRODUCTION = 'https://app.idea89.com';
    const ORIGINS_DEVELOPER = ['https://app.idea89.test', 'http://localhost:3001'];

    /**
     * Exact-match allow-list. Developer origins only count in developer mode.
     * A missing Origin fails.
     */
    public static function isAllowedOrigin(string $origin, bool $developerMode): bool
    {
        if ($origin === '') {
            return false;
        }
        if ($origin === self::ORIGIN_PRODUCTION) {
            return true;
        }
        return $developerMode && in_array($origin, self::ORIGINS_DEVELOPER, true);
    }

    /**
     * Checks 3, 4 and 5 of the contract. Returns the payload, or null.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $pass, string $secret, string $apiKey, int $now): ?array
    {
        if ($secret === '' || $apiKey === '') {
            return null;
        }
        $parts = explode('.', $pass);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$payloadB64, $macB64] = $parts;

        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $payloadB64, $secret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $macB64)) {
            return null;
        }

        $json = base64_decode(strtr($payloadB64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || ($payload !== [] && array_keys($payload) === range(0, count($payload) - 1))) {
            return null;
        }

        if (($payload['v'] ?? null) !== 1) {
            return null;
        }
        if (($payload['aud'] ?? null) !== self::AUDIENCE) {
            return null;
        }
        $storeRef = $payload['store_ref'] ?? null;
        if (!is_string($storeRef) || !hash_equals($apiKey, $storeRef)) {
            return null;
        }
        $iat = $payload['iat'] ?? null;
        $exp = $payload['exp'] ?? null;
        if (!is_int($iat) || !is_int($exp) || $exp <= $now || ($exp - $iat) > self::MAX_LIFETIME) {
            return null;
        }
        $orderRef = $payload['order_ref'] ?? null;
        $len = is_string($orderRef) ? strlen($orderRef) : 0;
        if ($len < 1 || $len > self::MAX_ORDER_REF) {
            return null;
        }
        return $payload;
    }

    /** sha256 hex of lowercase(trim(email)). */
    public static function hashEmail(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    /** Uppercase, strip everything that is not A-Z / 0-9, then sha256 hex. */
    public static function hashPostcode(string $postcode): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($postcode)));
    }
}
