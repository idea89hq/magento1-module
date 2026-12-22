<?php
declare(strict_types=1);
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

/**
 * Store-wide throttle for idea89/staff/order: 30 lookups per hour, counted on
 * every request that passed the pass checks (found or not). Same cache-backed
 * style as GuestLookupRateLimit, with its own key and no per-IP split.
 */
class Idea89_Assistant_Model_StaffOrderRateLimit
{
    const LIMIT_PER_WINDOW = 30;
    const WINDOW_SECONDS   = 3600;

    private const CACHE_KEY = 'idea89_staff_order_lookup';
    private const CACHE_TAG = 'IDEA89_RATE_LIMIT';

    /**
     * @return array{allowed: bool, attempts: int, retry_after: int}
     */
    public function check(): array
    {
        $cache = Mage::app()->getCache();
        $raw   = $cache->load(self::CACHE_KEY);
        $now   = time();

        $attempts    = 0;
        $windowStart = $now;
        if (is_string($raw) && $raw !== '') {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)
                && isset($parsed['attempts'], $parsed['window_start'])
                && is_int($parsed['attempts'])
                && is_int($parsed['window_start'])
            ) {
                $attempts    = $parsed['attempts'];
                $windowStart = $parsed['window_start'];
            }
        }
        if ($now - $windowStart >= self::WINDOW_SECONDS) {
            $attempts    = 0;
            $windowStart = $now;
        }

        $attempts++;
        $allowed    = $attempts <= self::LIMIT_PER_WINDOW;
        $retryAfter = $allowed ? 0 : max(0, ($windowStart + self::WINDOW_SECONDS) - $now);

        $cache->save(
            (string) json_encode(['attempts' => $attempts, 'window_start' => $windowStart]),
            self::CACHE_KEY,
            [self::CACHE_TAG],
            max(1, ($windowStart + self::WINDOW_SECONDS) - $now)
        );

        return ['allowed' => $allowed, 'attempts' => $attempts, 'retry_after' => $retryAfter];
    }
}
