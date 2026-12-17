<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\Notifications\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function __construct(private readonly WebPushService $webPushService) {}

    public function publicKey(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'enabled' => $this->webPushService->isConfigured(),
                'public_key' => $this->webPushService->getPublicKey(),
            ],
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->id;
        $count = PushSubscription::where('user_id', $userId)->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'enabled' => $this->webPushService->isConfigured(),
                'subscribed_devices' => $count,
            ],
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'max:32'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ]);

        $sub = $this->webPushService->subscribe((string) $request->user()->id, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Suscripción push registrada correctamente.',
            'data' => [
                'id' => $sub->id,
                'device_label' => $sub->device_label,
            ],
        ], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
        ]);

        $deleted = $this->webPushService->unsubscribe((string) $request->user()->id, $validated['endpoint']);

        return response()->json([
            'status' => 'success',
            'data' => ['deleted' => $deleted],
        ]);
    }

    public function sendTest(Request $request): JsonResponse
    {
        if (!$this->webPushService->isConfigured()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Las llaves VAPID no están configuradas en el servidor.',
            ], 503);
        }

        $result = $this->webPushService->sendToUser((string) $request->user()->id, [
            'title' => '🔔 Vitrina Mall — Prueba Push',
            'body' => 'Las notificaciones en tiempo real están activas en este dispositivo.',
            'url' => '/dashboard',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }
}
