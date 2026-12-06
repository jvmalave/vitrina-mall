<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\DTOs\RedisCounterResult;
use Illuminate\Support\Facades\Redis;

class RedisRateLimitDriver
{
    /**
     * Script Lua atómico:
     * 1. Incrementa el contador (INCR).
     * 2. Si es la primera solicitud (count == 1), fija el TTL de la ventana (EXPIRE).
     * 3. Obtiene el TTL restante (TTL).
     * 4. Retorna el arreglo [count, ttl].
     */
    private const LUA_RATE_LIMITER_SCRIPT = <<<'LUA'
        local current = redis.call('INCR', KEYS[1])
        if tonumber(current) == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        local ttl = redis.call('TTL', KEYS[1])
        return {current, ttl}
    LUA;

    /**
     * Incrementa atómicamente el contador para la clave compuesta y retorna el estado de la ventana.
     * Compatible con la firma nativa de PhpRedis: eval(script, argsArray, numKeys).
     *
     * @param string $key Clave compuesta rate_limit:{tenant_uuid}:{client_ip}
     * @param int $windowSeconds Duración de la ventana en segundos (ej. 60)
     * @return RedisCounterResult
     */
    public function incrementAndGet(string $key, int $windowSeconds): RedisCounterResult
    {
        // Se obtiene el cliente nativo de Redis (PhpRedis) para evitar discrepancias de empaquetado
        /** @var object $client */
        $client = Redis::connection()->client();

        /** @var array<int, int>|false $result */
        $result = $client->eval(
            self::LUA_RATE_LIMITER_SCRIPT,
            [$key, (string) $windowSeconds],
            1
        );

        $count = (int) ($result[0] ?? 1);
        $ttl = (int) ($result[1] ?? $windowSeconds);

        // Fallback defensivo ante desincronización de expiración
        if ($ttl < 0) {
            $ttl = $windowSeconds;
            $client->expire($key, $windowSeconds);
        }

        return new RedisCounterResult(
            count: $count,
            ttl: $ttl,
        );
    }

    /**
     * Obtiene el tiempo de vida restante para una clave en Redis.
     *
     * @param string $key
     * @return int
     */
    public function getTtl(string $key): int
    {
        $ttl = (int) Redis::ttl($key);

        return $ttl > 0 ? $ttl : 0;
    }
}