<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\StoreProductQuestionRequest;
use App\Services\Auth\CustomerSessionResolver;
use App\Services\Commerce\ProductQuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador público de Preguntas y Respuestas (Q&A) para la ficha de producto.
 */
class ProductQuestionPublicController extends Controller
{
    public function __construct(
        private readonly ProductQuestionService $questionService,
        private readonly CustomerSessionResolver $customerSessionResolver,
    ) {}

    /**
     * GET /api/v1/products/{idOrSlug}/questions
     */
    public function index(Request $request, string $idOrSlug): JsonResponse
    {
        $viewer = $this->customerSessionResolver->resolve($request);
        $perPage = (int) $request->query('per_page', 15);

        $payload = $this->questionService->listPublicForProduct(
            productIdOrSlug: $idOrSlug,
            viewerCustomerUserId: $viewer['id'] ?? null,
            perPage: $perPage,
        );

        return response()->json([
            'status' => 'success',
            'data'   => $payload,
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/products/{idOrSlug}/questions
     * Protegido por EnsureCustomerAuthenticated (cookie HttpOnly vitrina_customer_jwt).
     */
    public function store(StoreProductQuestionRequest $request, string $idOrSlug): JsonResponse
    {
        /** @var array{id: string, name: string, email: string|null, phone: string|null, role: string} $customer */
        $customer = $request->attributes->get('authenticated_customer');

        $question = $this->questionService->createQuestion(
            productIdOrSlug: $idOrSlug,
            customer: $customer,
            questionText: (string) $request->validated('question_text'),
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Tu pregunta fue enviada al comercio. Te avisaremos apenas sea respondida.',
            'data'    => $question,
        ], Response::HTTP_CREATED);
    }
}
