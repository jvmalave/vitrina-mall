<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\CustomerSessionResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige una sesión válida de comprador (cookie HttpOnly `vitrina_customer_jwt`)
 * antes de ejecutar validaciones o acciones de escritura en el Storefront.
 */
class EnsureCustomerAuthenticated
{
    public function __construct(
        private readonly CustomerSessionResolver $sessionResolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $customer = $this->sessionResolver->resolve($request);

        if ($customer === null) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'CUSTOMER_AUTH_REQUIRED',
                'message' => 'Debes iniciar sesión con tu cuenta de Vitrina Mall para realizar esta acción.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // Inyectar la identidad verificada en los atributos de la petición para el controlador delgado
        $request->attributes->set('authenticated_customer', $customer);

        return $next($request);
    }
}
