<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\CreditApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreditApplicationPublicController extends Controller
{
    public function __construct(
        private readonly CreditApplicationService $creditService,
    ) {}

    public function show(string $token): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => $this->creditService->getPublicApplicationByToken($token),
        ]);
    }

    public function submitDownPayment(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'terms_accepted' => ['required', 'accepted'],
            'payment_method' => ['required', 'string', 'in:pago_movil,zelle,binance'],
            'reference'      => ['required', 'string', 'min:3', 'max:100'],
            'bank_code'      => ['nullable', 'string', 'max:30'],
            'id_number'      => ['nullable', 'string', 'max:30'],
            'phone_number'     => ['nullable', 'string', 'max:30'],
            'payer_identifier' => ['nullable', 'string', 'max:120'],
            'amount'           => ['nullable', 'numeric', 'min:0.01'],
            'payment_date'     => ['nullable', 'date'],
            'receipt_image'  => ['nullable', 'image', 'max:5120'],
        ]);

        $order = $this->creditService->submitDownPayment(
            $token,
            $validated,
            $request->file('receipt_image')
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Condiciones aceptadas y comprobante de inicial enviado para verificación.',
            'data'    => $order,
        ]);
    }
}
