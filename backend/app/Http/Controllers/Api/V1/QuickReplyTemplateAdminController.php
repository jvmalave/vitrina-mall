<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\StoreQuickReplyTemplateRequest;
use App\Http\Requests\Commerce\UpdateQuickReplyTemplateRequest;
use App\Services\Commerce\QuickReplyTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador delgado para el catálogo de Respuestas Rápidas configurables por tienda.
 * Lectura permitida a owner, manager y staff; creación/edición/borrado exclusivos de owner y manager.
 */
class QuickReplyTemplateAdminController extends Controller
{
    public function __construct(
        private readonly QuickReplyTemplateService $templateService,
    ) {}

    /**
     * GET /api/v1/admin/quick-replies
     */
    public function index(Request $request): JsonResponse
    {
        $channel = $request->query('channel');
        $includeInactive = filter_var($request->query('include_inactive', false), FILTER_VALIDATE_BOOLEAN);

        $result = $this->templateService->listForAdmin(
            channel: is_string($channel) ? $channel : null,
            includeInactive: $includeInactive,
        );

        return response()->json(array_merge(['status' => 'success'], $result), Response::HTTP_OK);
    }

    /**
     * POST /api/v1/admin/quick-replies
     */
    public function store(StoreQuickReplyTemplateRequest $request): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $actorId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        $created = $this->templateService->create($request->validated(), $actorId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Plantilla de respuesta rápida creada correctamente.',
            'data'    => $created,
        ], Response::HTTP_CREATED);
    }

    /**
     * PUT /api/v1/admin/quick-replies/{id}
     */
    public function update(UpdateQuickReplyTemplateRequest $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $actorId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        $updated = $this->templateService->update($id, $request->validated(), $actorId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Plantilla de respuesta rápida actualizada.',
            'data'    => $updated,
        ], Response::HTTP_OK);
    }

    /**
     * DELETE /api/v1/admin/quick-replies/{id}
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (! $this->isManagementRole($request)) {
            return $this->forbiddenResponse();
        }

        $this->templateService->delete($id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Plantilla de respuesta rápida eliminada.',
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
            'message' => 'Solo el propietario o encargado de la tienda puede administrar las respuestas rápidas.',
        ], Response::HTTP_FORBIDDEN);
    }
}
