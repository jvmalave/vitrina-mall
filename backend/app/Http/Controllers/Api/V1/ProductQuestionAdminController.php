<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\AnswerProductQuestionRequest;
use App\Services\Commerce\ProductQuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador administrativo para la Bandeja Unificada de Preguntas y Respuestas.
 */
class ProductQuestionAdminController extends Controller
{
    public function __construct(
        private readonly ProductQuestionService $questionService,
    ) {}

    /**
     * GET /api/v1/admin/questions
     */
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');
        $search = $request->query('search');
        $perPage = (int) $request->query('per_page', 20);

        $result = $this->questionService->listForAdmin(
            status: $status,
            search: is_string($search) ? $search : null,
            perPage: $perPage,
        );

        return response()->json(array_merge(['status' => 'success'], $result), Response::HTTP_OK);
    }

    /**
     * GET /api/v1/admin/questions/pending-count
     */
    public function pendingCount(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => [
                'pending_count' => $this->questionService->getPendingCount(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * PATCH /api/v1/admin/questions/{id}/answer
     * Permitido para owner, manager y staff.
     */
    public function answer(AnswerProductQuestionRequest $request, string $id): JsonResponse
    {
        $actorId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');

        $updated = $this->questionService->answerQuestion(
            questionId: $id,
            answerText: (string) $request->validated('answer_text'),
            actorUserId: $actorId,
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Respuesta publicada correctamente.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * PATCH /api/v1/admin/questions/{id}/pin
     * Moderación reservada para owner y manager.
     */
    public function togglePin(Request $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $updated = $this->questionService->togglePin($id);

        return response()->json([
            'status'  => 'success',
            'message' => $updated['is_pinned'] ? 'Pregunta fijada en la parte superior.' : 'Pregunta desfijada.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * PATCH /api/v1/admin/questions/{id}/visibility
     * Moderación reservada para owner y manager.
     */
    public function updateVisibility(Request $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'hidden' => ['required', 'boolean'],
        ]);

        $updated = $this->questionService->updateVisibility($id, (bool) $validated['hidden']);

        return response()->json([
            'status'  => 'success',
            'message' => $validated['hidden'] ? 'Pregunta ocultada de la vitrina pública.' : 'Pregunta restaurada.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * DELETE /api/v1/admin/questions/{id}
     * Borrado lógico reservado para owner y manager.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $this->questionService->deleteQuestion($id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Pregunta eliminada lógicamente.',
        ], Response::HTTP_OK);
    }

    private function isManagementRole(Request $request): bool
    {
        $role = strtolower((string) ($request->attributes->get('jwt_role') ?? $request->user()?->role ?? ''));
        return in_array($role, ['owner', 'manager'], true);
    }

    private function forbiddenResponse(): JsonResponse
    {
        return response()->json([
            'status'  => 'error',
            'message' => 'Solo el propietario o encargado de la tienda puede fijar, ocultar o eliminar preguntas.',
        ], Response::HTTP_FORBIDDEN);
    }
}
