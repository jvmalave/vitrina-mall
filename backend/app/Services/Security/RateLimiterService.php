<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\DTOs\RateLimitConfig;
use App\DTOs\RateLimitResult;

class RateLimiterService
{
    public function __construct(
        private readonly RedisRateLimitDriver $redisDriver,
    ) {}

    /**
     * Evalúa el intento de solicitud contra la clave de cuota en Redis.
     *
     * @param string $key Clave compuesta rate_limit:{tenant_uuid}:{client_ip}
     * @param RateLimitConfig $config
     * @return RateLimitResult
     */
    public function attempt(string $key, RateLimitConfig $config): RateLimitResult
    {
        $counterResult = $this->redisDriver->incrementAndGet($key, $config->windowSeconds);

        $currentCount = $counterResult->count;
        $ttlRemaining = $counterResult->ttl;

        $isAllowed = $currentCount <= $config->maxRequests;
        $remaining = max(0, $config->maxRequests - $currentCount);
        $retryAfter = $isAllowed ? 0 : max(1, $ttlRemaining);

        return new RateLimitResult(
            isAllowed: $isAllowed,
            limit: $config->maxRequests,
            remaining: $remaining,
            retryAfterSeconds: $retryAfter,
        );
    }
}