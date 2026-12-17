<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Models\WebauthnCredential;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use RuntimeException;

class WebAuthnService
{
    private const CHALLENGE_TTL_SECONDS = 300;

    public function getRegistrationOptions(User $user, string $rpId, string$rpName): array
    {
        $webAuthn = new WebAuthn($rpName,$rpId, ['none', 'packed', 'fido-u2f', 'apple', 'android-key', 'android-safetynet']);

        $excludeIds = WebauthnCredential::where('user_id',$user->id)
            ->pluck('credential_id')
            ->map(fn (string $id) => $this->base64UrlDecode($id))
            ->all();

        $args =$webAuthn->getCreateArgs(
            userId: (string) $user->id,
            userName: (string) $user->email,
            userDisplayName: (string) ($user->name ?: $user->email),
            timeout: 60,
            requireResidentKey: 'preferred',
            requireUserVerification: 'preferred',
            crossPlatformAttachment: null,
            excludeCredentialIds: $excludeIds,
        );

        $challenge =$webAuthn->getChallenge()->getBinaryString();
        Cache::put($this->regCacheKey((string) $user->id), base64_encode($challenge), self::CHALLENGE_TTL_SECONDS);

        return $this->normalizePublicKeyOptions($args);
    }

    public function verifyRegistration(User $user, array$payload, string $rpId, string$rpName): WebauthnCredential
    {
        $cached = Cache::pull($this->regCacheKey((string)$user->id));
        if (! is_string($cached)) {
            throw new RuntimeException('El reto de registro biométrico expiró o no existe. Intenta nuevamente.');
        }

        $challenge = new ByteBuffer(base64_decode($cached, true));$webAuthn = new WebAuthn($rpName,$rpId, ['none', 'packed', 'fido-u2f', 'apple', 'android-key', 'android-safetynet']);

        $clientDataJSON =$this->base64UrlDecode((string) $payload['clientDataJSON']);$attestationObject = $this->base64UrlDecode((string)$payload['attestationObject']);

        $data =$webAuthn->processCreate(
            clientDataJSON: $clientDataJSON,
            attestationObject: $attestationObject,
            challenge: $challenge,
            requireUserVerification: false,
            requireUserPresent: true,
            failIfRootMismatch: false,
        );

        $credentialId = $this->base64UrlEncode($data->credentialId);

        return WebauthnCredential::updateOrCreate(
            ['credential_id' => $credentialId],
            [
                'user_id' => (string) $user->id,
                'public_key' => $data->credentialPublicKey,
                'sign_count' => (int) ($data->signatureCounter ?? 0),
                'device_label' => isset($payload['device_label'])
                    ? mb_substr(trim((string) $payload['device_label']), 0, 120)
                    : 'Dispositivo Biométrico',
                'last_used_at' => now(),
            ]
        );
    }

    public function getLoginOptions(?string $email, string $rpId, string$rpName): array
    {
        $webAuthn = new WebAuthn($rpName,$rpId);

        $credentialIds = [];
        if ($email !== null && trim($email) !== '') {
            $user = User::where('email', mb_strtolower(trim($email)))->first();
            if ($user) {
                $credentialIds = WebauthnCredential::where('user_id',$user->id)
                    ->pluck('credential_id')
                    ->map(fn (string $id) => $this->base64UrlDecode($id))
                    ->all();
            }
        }

        $args =$webAuthn->getGetArgs(
            credentialIds: $credentialIds,
            timeout: 60,
            allowUsb: true,
            allowNfc: true,
            allowBle: true,
            allowHybrid: true,
            allowInternal: true,
            requireUserVerification: 'preferred',
        );

        $challengeToken = (string) Str::uuid();
        $challenge =$webAuthn->getChallenge()->getBinaryString();
        Cache::put($this->loginCacheKey($challengeToken), base64_encode($challenge), self::CHALLENGE_TTL_SECONDS);

        return [
            'challenge_token' => $challengeToken,
            'publicKey' => $this->normalizePublicKeyOptions($args)['publicKey'],
        ];
    }

    public function verifyLogin(array $payload, string $rpId, string$rpName): User
    {
        $challengeToken = (string) ($payload['challenge_token'] ?? '');$cached = Cache::pull($this->loginCacheKey($challengeToken));
        if (! is_string($cached)) {
            throw new RuntimeException('El reto biométrico expiró. Solicita un nuevo acceso.');
        }

        $credentialId = (string) ($payload['id'] ?? '');
        /** @var WebauthnCredential|null $credential */
        $credential = WebauthnCredential::where('credential_id',$credentialId)->first();
        if (! $credential) {
            throw new RuntimeException('Credencial biométrica no reconocida en esta tienda.');
        }

        $challenge = new ByteBuffer(base64_decode($cached, true));$webAuthn = new WebAuthn($rpName,$rpId);

        $webAuthn->processGet(
            clientDataJSON: $this->base64UrlDecode((string)$payload['clientDataJSON']),
            authenticatorData: $this->base64UrlDecode((string)$payload['authenticatorData']),
            signature: $this->base64UrlDecode((string)$payload['signature']),
            credentialPublicKey: $credential->public_key,
            challenge: $challenge,
            prevSignatureCnt: $credential->sign_count > 0 ?$credential->sign_count : null,
            requireUserVerification: false,
            requireUserPresent: true,
        );

        $credential->update([
            'sign_count' => (int) ($webAuthn->getSignatureCounter() ?? $credential->sign_count),
            'last_used_at' => now(),
        ]);

        return User::findOrFail($credential->user_id);
    }

    private function regCacheKey(string $userId): string
    {
        return "webauthn:reg:{$userId}";
    }

    private function loginCacheKey(string $token): string
    {
        return "webauthn:login:{$token}";
    }

    private function normalizePublicKeyOptions(object $args): array
    {
        $encoded = json_encode($args);
        $decoded = json_decode((string)$encoded, true) ?? [];

        return $this->convertByteBuffersToBase64Url($decoded);
    }

    private function convertByteBuffersToBase64Url(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_key_exists('=?BINARY?B?', $value)) {
                $raw = base64_decode((string)$value['=?BINARY?B?'], true);
                return $this->base64UrlEncode($raw !== false ? $raw : '');
            }
            foreach ($value as$k => $v) {$value[$k] = $this->convertByteBuffersToBase64Url($v);
            }
        } elseif (is_string($value) && str_starts_with($value, '=?BINARY?B?') && str_ends_with($value, '?=')) {
            $b64 = substr($value, 11, -2);
            $raw = base64_decode($b64, true);
            return $this->base64UrlEncode($raw !== false ? $raw : '');
        }

        return $value;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 -$remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded !== false ? $decoded : '';
    }
}
