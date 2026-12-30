<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Jobs\Auth\SendPasswordChangePinEmailJob;
use App\Services\Audit\ForensicAuditService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Gestiona el ciclo de vida completo de contraseñas por inquilino (US-E01-05):
 * 1. Cambio obligatorio en el primer ingreso (must_change_password === true).
 * 2. Ventana de enfriamiento estricta de 24 horas en UTC absoluto.
 * 3. Emisión y verificación de PIN numérico de 6 dígitos con expiración de 15 minutos en UTC.
 * 4. Registro inmutable WORM en audit.trail_logs.
 */
final class PasswordLifecycleService
{
    private const COOLDOWN_HOURS = 24;
    private const PIN_TTL_MINUTES = 15;
    private const MAX_PIN_ATTEMPTS = 5;

    public function __construct(
        private readonly PasswordPolicyService $policyService,
        private readonly ForensicAuditService $auditService,
    ) {}

    /**
     * Completa el cambio obligatorio de contraseña genérica en el primer ingreso.
     */
    public function forceChangePassword(string $userId, string $newPassword, string $tenantUuid): array
    {
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();

        if (! $user) {
            throw new RuntimeException('Usuario no encontrado en el esquema del inquilino activo.');
        }

        if (! (bool) ($user->must_change_password ?? false)) {
            throw new InvalidArgumentException(
                'Tu cuenta no requiere un cambio obligatorio de contraseña. Utiliza el flujo regular con PIN de verificación.'
            );
        }

        $this->policyService->validateOrFail($newPassword, (string) $user->password);

        $nowUtc = CarbonImmutable::now('UTC');
        $nowFormatted = $nowUtc->format('Y-m-d H:i:sP');

        DB::transaction(function () use ($userId, $newPassword, $nowFormatted, $tenantUuid, $user): void {
            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'password'             => Hash::make($newPassword),
                    'must_change_password' => false,
                    'password_changed_at'  => $nowFormatted,
                    'updated_at'           => $nowFormatted,
                ]);

            $this->auditService->recordEvent(
                action: 'USER_PASSWORD_FORCE_CHANGED',
                entityType: 'Tenant\User',
                entityId: $userId,
                beforeState: [
                    'must_change_password' => true,
                    'password_changed_at'  => $user->password_changed_at,
                ],
                afterState: [
                    'must_change_password' => false,
                    'password_changed_at'  => $nowFormatted,
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        return [
            'must_change_password' => false,
            'password_changed_at'  => $nowUtc->toIso8601String(),
        ];
    }

    /**
     * Valida la ventana de enfriamiento de 24h en UTC, genera un PIN de 6 dígitos
     * con expiración de 15 minutos y encola su envío en Redis.
     */
    public function requestChangePin(string $userId, string $tenantUuid, string $storeName = 'Vitrina Mall'): array
    {
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();

        if (! $user) {
            throw new RuntimeException('Usuario no encontrado en el esquema del inquilino activo.');
        }

        if ((bool) ($user->must_change_password ?? false)) {
            throw new InvalidArgumentException(
                'Debes completar primero el cambio obligatorio de tu contraseña inicial.'
            );
        }

        $nowUtc = CarbonImmutable::now('UTC');

        if (! empty($user->password_changed_at)) {
            $lastChangedUtc = CarbonImmutable::parse((string) $user->password_changed_at, 'UTC');
            $nextAllowedUtc = $lastChangedUtc->addHours(self::COOLDOWN_HOURS);

            if ($nowUtc->lt($nextAllowedUtc)) {
                $remainingMinutes = (int) ceil($nowUtc->diffInSeconds($nextAllowedUtc) / 60);
                throw new InvalidArgumentException(sprintf(
                    'Por seguridad, deben transcurrir al menos 24 horas entre cambios de contraseña. Podrás solicitar un nuevo cambio a partir de %s UTC (%d minutos restantes).',
                    $nextAllowedUtc->format('Y-m-d H:i'),
                    $remainingMinutes
                ));
            }
        }

        $plainPin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAtUtc = $nowUtc->addMinutes(self::PIN_TTL_MINUTES);
        $pinId = (string) Str::uuid7();

        DB::transaction(function () use ($pinId, $userId, $plainPin, $nowUtc, $expiresAtUtc, $tenantUuid): void {
            // Invalidar PINs anteriores activos del mismo usuario
            DB::table('password_reset_pins')
                ->where('user_id', $userId)
                ->whereNull('used_at')
                ->update([
                    'used_at' => $nowUtc->format('Y-m-d H:i:sP'),
                ]);

            DB::table('password_reset_pins')->insert([
                'id'         => $pinId,
                'user_id'    => $userId,
                'pin_hash'   => Hash::make($plainPin),
                'attempts'   => 0,
                'expires_at' => $expiresAtUtc->format('Y-m-d H:i:sP'),
                'used_at'    => null,
                'created_at' => $nowUtc->format('Y-m-d H:i:sP'),
            ]);

            $this->auditService->recordEvent(
                action: 'USER_PASSWORD_PIN_REQUESTED',
                entityType: 'Tenant\PasswordResetPin',
                entityId: $pinId,
                beforeState: [],
                afterState: [
                    'user_id'    => $userId,
                    'expires_at' => $expiresAtUtc->toIso8601String(),
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        SendPasswordChangePinEmailJob::dispatch(
            recipientEmail: (string) $user->email,
            userName: (string) $user->name,
            pin: $plainPin,
            storeName: $storeName,
            expiresAtUtc: $expiresAtUtc->format('Y-m-d H:i:s'),
        );

        return [
            'pin_sent_to'     => $this->maskEmail((string) $user->email),
            'expires_at_utc'  => $expiresAtUtc->toIso8601String(),
            'ttl_minutes'     => self::PIN_TTL_MINUTES,
        ];
    }

    /**
     * Verifica el PIN de 6 dígitos vigente, aplica la política de complejidad,
     * actualiza la contraseña en UTC y registra auditoría forense WORM.
     */
    public function confirmVoluntaryPasswordChange(
        string $userId,
        string $pin,
        string $newPassword,
        string $tenantUuid
    ): array {
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();

        if (! $user) {
            throw new RuntimeException('Usuario no encontrado en el esquema del inquilino activo.');
        }

        $nowUtc = CarbonImmutable::now('UTC');

        // Revalidar ventana de enfriamiento de 24 horas en UTC
        if (! empty($user->password_changed_at)) {
            $lastChangedUtc = CarbonImmutable::parse((string) $user->password_changed_at, 'UTC');
            $nextAllowedUtc = $lastChangedUtc->addHours(self::COOLDOWN_HOURS);

            if ($nowUtc->lt($nextAllowedUtc)) {
                throw new InvalidArgumentException(sprintf(
                    'Deben transcurrir al menos 24 horas desde tu último cambio de contraseña (%s UTC).',
                    $lastChangedUtc->format('Y-m-d H:i')
                ));
            }
        }

        $activePin = DB::table('password_reset_pins')
            ->where('user_id', $userId)
            ->whereNull('used_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $activePin) {
            throw new InvalidArgumentException(
                'No existe un PIN de verificación activo. Solicita un nuevo código a tu correo.'
            );
        }

        $expiresAtUtc = CarbonImmutable::parse((string) $activePin->expires_at, 'UTC');
        if ($nowUtc->gt($expiresAtUtc)) {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'El PIN de verificación ha expirado (validez máxima de 15 minutos). Solicita uno nuevo.'
            );
        }

        if ((int) $activePin->attempts >= self::MAX_PIN_ATTEMPTS) {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'Se superó el máximo de intentos permitidos para este PIN. Solicita un nuevo código.'
            );
        }

        if (! Hash::check($pin, (string) $activePin->pin_hash)) {
            $newAttempts = ((int) $activePin->attempts) + 1;
            $updateData = ['attempts' => $newAttempts];
            if ($newAttempts >= self::MAX_PIN_ATTEMPTS) {
                $updateData['used_at'] = $nowUtc->format('Y-m-d H:i:sP');
            }

            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update($updateData);

            throw new InvalidArgumentException(
                'El PIN de verificación ingresado es incorrecto.'
            );
        }

        // Validar complejidad y diferencia respecto a la contraseña actual
        $this->policyService->validateOrFail($newPassword, (string) $user->password);

        $nowFormatted = $nowUtc->format('Y-m-d H:i:sP');

        DB::transaction(function () use ($activePin, $userId, $newPassword, $nowFormatted, $tenantUuid, $user): void {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update([
                    'used_at' => $nowFormatted,
                ]);

            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'password'             => Hash::make($newPassword),
                    'must_change_password' => false,
                    'password_changed_at'  => $nowFormatted,
                    'updated_at'           => $nowFormatted,
                ]);

            $this->auditService->recordEvent(
                action: 'USER_PASSWORD_VOLUNTARILY_CHANGED',
                entityType: 'Tenant\User',
                entityId: $userId,
                beforeState: [
                    'password_changed_at' => $user->password_changed_at,
                ],
                afterState: [
                    'password_changed_at' => $nowFormatted,
                    'verified_via_pin_id' => $activePin->id,
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        return [
            'password_changed_at'   => $nowUtc->toIso8601String(),
            'next_eligible_at_utc'  => $nowUtc->addHours(self::COOLDOWN_HOURS)->toIso8601String(),
        ];
    }


    /**
     * Solicitud pública de PIN de 6 dígitos para recuperación de contraseña olvidada.
     * Previene enumeración de cuentas retornando una respuesta uniforme si el correo no existe.
     */
    public function requestForgotPasswordPin(string $email, string $tenantUuid, string $storeName = 'Vitrina Mall'): array
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $user = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->whereNull('deleted_at')
            ->first();

        $masked = $this->maskEmail($normalizedEmail);
        $nowUtc = CarbonImmutable::now('UTC');
        $expiresAtUtc = $nowUtc->addMinutes(self::PIN_TTL_MINUTES);

        // Si existe en el comercio pero está inactivo, mantener respuesta uniforme sin caer a public.users
        if ($user && isset($user->is_active) && ! (bool) $user->is_active) {
            return [
                'pin_sent_to'    => $masked,
                'expires_at_utc' => $expiresAtUtc->toIso8601String(),
                'ttl_minutes'    => self::PIN_TTL_MINUTES,
            ];
        }

        // Fallback: comprador global en public.users (identidad única del ecosistema)
        if (! $user) {
            $globalUser = DB::table('public.users')
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->whereNull('deleted_at')
                ->first();

            if (! $globalUser) {
                return [
                    'pin_sent_to'    => $masked,
                    'expires_at_utc' => $expiresAtUtc->toIso8601String(),
                    'ttl_minutes'    => self::PIN_TTL_MINUTES,
                ];
            }

            $plainPin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $pinId = (string) Str::uuid7();

            DB::transaction(function () use ($pinId, $globalUser, $plainPin, $nowUtc, $expiresAtUtc, $tenantUuid): void {
                DB::table('public.password_reset_pins')
                    ->where('user_id', $globalUser->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

                DB::table('public.password_reset_pins')->insert([
                    'id'         => $pinId,
                    'user_id'    => $globalUser->id,
                    'pin_hash'   => Hash::make($plainPin),
                    'attempts'   => 0,
                    'expires_at' => $expiresAtUtc->format('Y-m-d H:i:sP'),
                    'used_at'    => null,
                    'created_at' => $nowUtc->format('Y-m-d H:i:sP'),
                ]);

                $this->auditService->recordEvent(
                    action: 'CUSTOMER_FORGOT_PASSWORD_PIN_REQUESTED',
                    entityType: 'Global\PasswordResetPin',
                    entityId: $pinId,
                    beforeState: [],
                    afterState: [
                        'user_id'    => (string) $globalUser->id,
                        'expires_at' => $expiresAtUtc->toIso8601String(),
                    ],
                    tenantId: $tenantUuid,
                    userId: (string) $globalUser->id,
                );
            });

            SendPasswordChangePinEmailJob::dispatch(
                recipientEmail: (string) $globalUser->email,
                userName: (string) $globalUser->name,
                pin: $plainPin,
                storeName: $storeName,
                expiresAtUtc: $expiresAtUtc->format('Y-m-d H:i:s'),
            );

            return [
                'pin_sent_to'    => $masked,
                'expires_at_utc' => $expiresAtUtc->toIso8601String(),
                'ttl_minutes'    => self::PIN_TTL_MINUTES,
            ];
        }

        $plainPin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $pinId = (string) Str::uuid7();

        DB::transaction(function () use ($pinId, $user, $plainPin, $nowUtc, $expiresAtUtc, $tenantUuid): void {
            DB::table('password_reset_pins')
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update([
                    'used_at' => $nowUtc->format('Y-m-d H:i:sP'),
                ]);

            DB::table('password_reset_pins')->insert([
                'id'         => $pinId,
                'user_id'    => $user->id,
                'pin_hash'   => Hash::make($plainPin),
                'attempts'   => 0,
                'expires_at' => $expiresAtUtc->format('Y-m-d H:i:sP'),
                'used_at'    => null,
                'created_at' => $nowUtc->format('Y-m-d H:i:sP'),
            ]);

            $this->auditService->recordEvent(
                action: 'USER_FORGOT_PASSWORD_PIN_REQUESTED',
                entityType: 'Tenant\PasswordResetPin',
                entityId: $pinId,
                beforeState: [],
                afterState: [
                    'user_id'    => (string) $user->id,
                    'expires_at' => $expiresAtUtc->toIso8601String(),
                ],
                tenantId: $tenantUuid,
                userId: (string) $user->id,
            );
        });

        SendPasswordChangePinEmailJob::dispatch(
            recipientEmail: (string) $user->email,
            userName: (string) $user->name,
            pin: $plainPin,
            storeName: $storeName,
            expiresAtUtc: $expiresAtUtc->format('Y-m-d H:i:s'),
        );

        return [
            'pin_sent_to'    => $masked,
            'expires_at_utc' => $expiresAtUtc->toIso8601String(),
            'ttl_minutes'    => self::PIN_TTL_MINUTES,
        ];
    }

    /**
     * Completa el restablecimiento de contraseña olvidada verificando correo, PIN vigente
     * y las mismas reglas estrictas de complejidad (6-10 chars, mayúscula, minúscula, número y *._-).
     */
    public function resetForgottenPasswordWithPin(
        string $email,
        string $pin,
        string $newPassword,
        string $tenantUuid
    ): array {
        $normalizedEmail = mb_strtolower(trim($email));
        $user = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->whereNull('deleted_at')
            ->first();

        if ($user && isset($user->is_active) && ! (bool) $user->is_active) {
            throw new InvalidArgumentException(
                'El código PIN de verificación es inválido o ha expirado.'
            );
        }

        if (! $user) {
            return $this->resetGlobalCustomerPasswordWithPin($normalizedEmail, $pin, $newPassword, $tenantUuid);
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $activePin = DB::table('password_reset_pins')
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $activePin) {
            throw new InvalidArgumentException(
                'No existe un PIN de recuperación activo. Solicita un nuevo código a tu correo.'
            );
        }

        $expiresAtUtc = CarbonImmutable::parse((string) $activePin->expires_at, 'UTC');
        if ($nowUtc->gt($expiresAtUtc)) {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'El PIN de recuperación ha expirado (validez máxima de 15 minutos). Solicita uno nuevo.'
            );
        }

        if ((int) $activePin->attempts >= self::MAX_PIN_ATTEMPTS) {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'Se superó el máximo de intentos permitidos para este PIN. Solicita un nuevo código.'
            );
        }

        if (! Hash::check($pin, (string) $activePin->pin_hash)) {
            $newAttempts = ((int) $activePin->attempts) + 1;
            $updateData = ['attempts' => $newAttempts];
            if ($newAttempts >= self::MAX_PIN_ATTEMPTS) {
                $updateData['used_at'] = $nowUtc->format('Y-m-d H:i:sP');
            }

            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update($updateData);

            throw new InvalidArgumentException(
                'El PIN de verificación ingresado es incorrecto.'
            );
        }

        $this->policyService->validateOrFail($newPassword, (string) $user->password);

        $nowFormatted = $nowUtc->format('Y-m-d H:i:sP');
        $userId = (string) $user->id;

        DB::transaction(function () use ($activePin, $userId, $newPassword, $nowFormatted, $tenantUuid, $user): void {
            DB::table('password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowFormatted]);

            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'password'             => Hash::make($newPassword),
                    'must_change_password' => false,
                    'password_changed_at'  => $nowFormatted,
                    'updated_at'           => $nowFormatted,
                ]);

            $this->auditService->recordEvent(
                action: 'USER_PASSWORD_RECOVERED_WITH_PIN',
                entityType: 'Tenant\User',
                entityId: $userId,
                beforeState: [
                    'password_changed_at' => $user->password_changed_at,
                ],
                afterState: [
                    'password_changed_at' => $nowFormatted,
                    'verified_via_pin_id' => $activePin->id,
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        return [
            'password_changed_at'  => $nowUtc->toIso8601String(),
            'next_eligible_at_utc' => $nowUtc->addHours(self::COOLDOWN_HOURS)->toIso8601String(),
        ];
    }
    /**
     * Restablecimiento de contraseña para comprador global (public.users) con PIN de 6 dígitos
     * y validación sencilla (mínimo 8 caracteres, distinta a la contraseña actual).
     */
    private function resetGlobalCustomerPasswordWithPin(
        string $normalizedEmail,
        string $pin,
        string $newPassword,
        string $tenantUuid
    ): array {
        $globalUser = DB::table('public.users')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->whereNull('deleted_at')
            ->first();

        if (! $globalUser) {
            throw new InvalidArgumentException(
                'El código PIN de verificación es inválido o ha expirado.'
            );
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $activePin = DB::table('public.password_reset_pins')
            ->where('user_id', $globalUser->id)
            ->whereNull('used_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $activePin) {
            throw new InvalidArgumentException(
                'No existe un PIN de recuperación activo. Solicita un nuevo código a tu correo.'
            );
        }

        $expiresAtUtc = CarbonImmutable::parse((string) $activePin->expires_at, 'UTC');
        if ($nowUtc->gt($expiresAtUtc)) {
            DB::table('public.password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'El PIN de recuperación ha expirado (validez máxima de 15 minutos). Solicita uno nuevo.'
            );
        }

        if ((int) $activePin->attempts >= self::MAX_PIN_ATTEMPTS) {
            DB::table('public.password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowUtc->format('Y-m-d H:i:sP')]);

            throw new InvalidArgumentException(
                'Se superó el máximo de intentos permitidos para este PIN. Solicita un nuevo código.'
            );
        }

        if (! Hash::check($pin, (string) $activePin->pin_hash)) {
            $newAttempts = ((int) $activePin->attempts) + 1;
            $updateData = ['attempts' => $newAttempts];
            if ($newAttempts >= self::MAX_PIN_ATTEMPTS) {
                $updateData['used_at'] = $nowUtc->format('Y-m-d H:i:sP');
            }

            DB::table('public.password_reset_pins')
                ->where('id', $activePin->id)
                ->update($updateData);

            throw new InvalidArgumentException(
                'El PIN de verificación ingresado es incorrecto.'
            );
        }

        if (mb_strlen($newPassword) < 8) {
            throw new InvalidArgumentException(
                'La nueva contraseña debe tener al menos 8 caracteres.'
            );
        }

        if (Hash::check($newPassword, (string) $globalUser->password)) {
            throw new InvalidArgumentException(
                'La nueva contraseña debe ser diferente a tu contraseña actual.'
            );
        }

        $nowFormatted = $nowUtc->format('Y-m-d H:i:sP');
        $userId = (string) $globalUser->id;

        DB::transaction(function () use ($activePin, $userId, $newPassword, $nowFormatted, $tenantUuid): void {
            DB::table('public.password_reset_pins')
                ->where('id', $activePin->id)
                ->update(['used_at' => $nowFormatted]);

            DB::table('public.users')
                ->where('id', $userId)
                ->update([
                    'password'   => Hash::make($newPassword),
                    'updated_at' => $nowFormatted,
                ]);

            $this->auditService->recordEvent(
                action: 'CUSTOMER_PASSWORD_RECOVERED_WITH_PIN',
                entityType: 'Global\User',
                entityId: $userId,
                beforeState: [],
                afterState: [
                    'password_changed_at' => $nowFormatted,
                    'verified_via_pin_id' => $activePin->id,
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        return [
            'password_changed_at' => $nowUtc->toIso8601String(),
        ];
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return $email;
        }

        $local = $parts[0];
        $domain = $parts[1];
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible . str_repeat('*', max(2, mb_strlen($local) - 2)) . '@' . $domain;
    }
}
