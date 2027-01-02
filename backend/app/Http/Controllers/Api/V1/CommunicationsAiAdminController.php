<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\SuggestAiReplyRequest;
use App\Services\Commerce\CommunicationsAiAssistantService;
use Illuminate\Http\JsonResponse;

class CommunicationsAiAdminController extends Controller
{
    public function __construct(
        private readonly CommunicationsAiAssistantService $assistantService
    ) {}

    public function status(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->assistantService->getAssistantStatus(),
        ]);
    }

    public function suggestForQuestion(
        SuggestAiReplyRequest $request,
        string $questionId
    ): JsonResponse {
        $result = $this->assistantService->suggestForPublicQuestion(
            $questionId,
            $request->resolvedTone()
        );

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function suggestForConversation(
        SuggestAiReplyRequest $request,
        string $conversationId
    ): JsonResponse {
        $result = $this->assistantService->suggestForPrivateConversation(
            $conversationId,
            $request->resolvedTone()
        );

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }
}
