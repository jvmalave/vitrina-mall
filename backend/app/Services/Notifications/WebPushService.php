<?php

namespace App\Services\Notifications;

use App\Models\PushSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    public function isConfigured(): bool
    {
        return !empty(config('webpush.vapid.public_key'))
            && !empty(config('webpush.vapid.private_key'));
    }

    public function getPublicKey(): ?string
    {
        $key = config('webpush.vapid.public_key');
        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    public function subscribe(string $userId, array $payload): PushSubscription
    {
        $endpoint = trim((string) $payload['endpoint']);
        $hash = hash('sha256', $endpoint);

        return PushSubscription::updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'public_key' => (string) $payload['keys']['p256dh'],
                'auth_token' => (string) $payload['keys']['auth'],
                'content_encoding' => (string) ($payload['content_encoding'] ?? 'aes128gcm'),
                'device_label' => isset($payload['device_label']) ? mb_substr((string) $payload['device_label'], 0, 120) : null,
                'last_used_at' => now(),
            ]
        );
    }

    public function unsubscribe(string $userId, string $endpoint): int
    {
        $hash = hash('sha256', trim($endpoint));

        return PushSubscription::where('user_id', $userId)
            ->where('endpoint_hash', $hash)
            ->delete();
    }

    public function sendToUser(string $userId, array $notification): array
    {
        $subs = PushSubscription::where('user_id', $userId)->get();
        return $this->dispatchBatch($subs, $notification);
    }

    public function sendToTenantAdmins(array $notification): array
    {
        $subs = PushSubscription::all();
        return $this->dispatchBatch($subs, $notification);
    }

    protected function dispatchBatch(Collection $subscriptions, array $notification): array
    {
        if (!$this->isConfigured() || $subscriptions->isEmpty()) {
            return ['sent' => 0, 'failed' => 0, 'expired' => 0];
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => (string) config('webpush.vapid.subject', 'mailto:soporte@vitrinamall.local'),
                'publicKey' => (string) config('webpush.vapid.public_key'),
                'privateKey' => (string) config('webpush.vapid.private_key'),
            ],
        ]);

        // Formato compatible con Angular Service Worker (ngsw-worker.js)
        $body = json_encode([
            'notification' => [
                'title' => $notification['title'] ?? 'Vitrina Mall',
                'body' => $notification['body'] ?? '',
                'icon' => $notification['icon'] ?? '/icons/icon-192x192.png',
                'badge' => $notification['badge'] ?? '/icons/icon-72x72.png',
                'data' => [
                    'url' => $notification['url'] ?? '/dashboard',
                    'onActionClick' => [
                        'default' => [
                            'operation' => 'navigateLastFocusedOrOpen',
                            'url' => $notification['url'] ?? '/dashboard',
                        ],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        foreach ($subscriptions as $sub) {
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $sub->endpoint,
                    'publicKey' => $sub->public_key,
                    'authToken' => $sub->auth_token,
                    'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                ]),
                $body
            );
        }

        $sent = 0;
        $failed = 0;
        $expired = 0;

        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getRequest()->getUri()->__toString();
            if ($report->isSuccess()) {
                $sent++;
            } elseif ($report->isSubscriptionExpired()) {
                $expired++;
                PushSubscription::where('endpoint_hash', hash('sha256', $endpoint))->delete();
            } else {
                $failed++;
                Log::warning('WebPush delivery failed', [
                    'endpoint' => mb_substr($endpoint, 0, 80),
                    'reason' => $report->getReason(),
                ]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'expired' => $expired];
    }
}
