<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\DTOs\RateLimitConfig;
use App\DTOs\RedisCounterResult;
use App\Services\Security\RateLimiterService;
use App\Services\Security\RedisRateLimitDriver;
use App\Services\Security\RouteThresholdResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TenantRateLimitingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Limpiar claves de rate limit en Redis antes de cada prueba
        Redis::flushdb();
    }

    public function test_route_threshold_resolver_assigns_strict_limits_to_auth_routes(): void
    {
        $resolver = new RouteThresholdResolver();

        // 1. Petición POST a ruta de login
        $loginRequest = Request::create('/api/v1/auth/login', 'POST');
        $authConfig = $resolver->resolveFor($loginRequest);

        expect($authConfig->maxRequests)->toBe(5)
            ->and($authConfig->windowSeconds)->toBe(60);

        // 2. Petición GET a catálogo general
        $catalogRequest = Request::create('/api/v1/products', 'GET');
        $generalConfig = $resolver->resolveFor($catalogRequest);

        expect($generalConfig->maxRequests)->toBe(60)
            ->and($generalConfig->windowSeconds)->toBe(60);
    }

    public function test_rate_limiter_service_evaluates_consumption_and_calculates_remaining(): void
    {
        $driverMock = $this->createMock(RedisRateLimitDriver::class);
        $driverMock->expects($this->once())
            ->method('incrementAndGet')
            ->with('rate_limit:tenant-test-uuid:192.168.1.10', 60)
            ->willReturn(new RedisCounterResult(count: 15, ttl: 45));

        $service = new RateLimiterService($driverMock);
        $config = new RateLimitConfig(maxRequests: 60, windowSeconds: 60);

        $result = $service->attempt('rate_limit:tenant-test-uuid:192.168.1.10', $config);

        expect($result->isAllowed)->toBeTrue()
            ->and($result->limit)->toBe(60)
            ->and($result->remaining)->toBe(45)
            ->and($result->retryAfterSeconds)->toBe(0);
    }

    public function test_rate_limiter_service_blocks_when_quota_is_exceeded(): void
    {
        $driverMock = $this->createMock(RedisRateLimitDriver::class);
        $driverMock->expects($this->once())
            ->method('incrementAndGet')
            ->with('rate_limit:tenant-test-uuid:192.168.1.10', 60)
            ->willReturn(new RedisCounterResult(count: 6, ttl: 35));

        $service = new RateLimiterService($driverMock);
        // Umbral estricto de login: 5 req
        $config = new RateLimitConfig(maxRequests: 5, windowSeconds: 60);

        $result = $service->attempt('rate_limit:tenant-test-uuid:192.168.1.10', $config);

        expect($result->isAllowed)->toBeFalse()
            ->and($result->limit)->toBe(5)
            ->and($result->remaining)->toBe(0)
            ->and($result->retryAfterSeconds)->toBe(35);
    }

    public function test_redis_atomic_driver_increments_and_sets_ttl_in_real_redis(): void
    {
        $driver = new RedisRateLimitDriver();
        $key = 'rate_limit:real-tenant-uuid:127.0.0.1';

        // Primer incremento
        $res1 = $driver->incrementAndGet($key, 60);
        expect($res1->count)->toBe(1)
            ->and($res1->ttl)->toBeGreaterThan(0)
            ->and($res1->ttl)->toBeLessThanOrEqual(60);

        // Segundo incremento atómico
        $res2 = $driver->incrementAndGet($key, 60);
        expect($res2->count)->toBe(2)
            ->and($res2->ttl)->toBeGreaterThan(0);
    }

    public function test_isolation_between_tenants_for_the_same_client_ip_rn_e03_03_1(): void
    {
        $driver = new RedisRateLimitDriver();
        $service = new RateLimiterService($driver);
        $config = new RateLimitConfig(maxRequests: 5, windowSeconds: 60);

        $attackerIp = '10.0.0.99';
        $tenantAKey = "rate_limit:tenant-a-uuid:{$attackerIp}";
        $tenantBKey = "rate_limit:tenant-b-uuid:{$attackerIp}";

        // 1. Saturar cuota en Tenant A (5 intentos permitidos, el 6to bloquea)
        for ($i = 1; $i <= 5; $i++) {
            $res = $service->attempt($tenantAKey, $config);
            expect($res->isAllowed)->toBeTrue();
        }

        // Petición #6 en Tenant A -> Debe ser bloqueada (429)
        $blockedTenantA = $service->attempt($tenantAKey, $config);
        expect($blockedTenantA->isAllowed)->toBeFalse()
            ->and($blockedTenantA->remaining)->toBe(0)
            ->and($blockedTenantA->retryAfterSeconds)->toBeGreaterThan(0);

        // 2. Misma IP atacante consume en Tenant B -> Debe operar con normalidad (RN-E03-03.1)
        $allowedTenantB = $service->attempt($tenantBKey, $config);
        expect($allowedTenantB->isAllowed)->toBeTrue()
            ->and($allowedTenantB->remaining)->toBe(4);
    }
}
