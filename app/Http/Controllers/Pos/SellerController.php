<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Services\EmployeePinService;
use App\Support\StoreContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * El asesor escribe su PIN al cobrar y la venta queda a su nombre.
 *
 * Solo dice quien es: la venta sigue viajando con `seller_employee_id`, igual que cuando el cajero
 * lo elige de la lista, y `SaleService::sellerFor` la valida como siempre.
 */
class SellerController extends Controller
{
    public function __construct(protected EmployeePinService $pins) {}

    public function identify(Request $request): JsonResponse
    {
        $validated = $request->validate(
            ['pin' => ['required', 'digits:4']],
            ['pin.required' => 'Escribe el PIN.', 'pin.digits' => 'El PIN tiene 4 dígitos.']
        );

        // El mismo tope que la autorizacion: un PIN de cuenta tambien abre caja y autoriza, y no se
        // puede dejar adivinar probando de a uno.
        $key = 'pos-seller-pin:'.$request->user()->id.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'message' => 'Demasiados intentos. Espera '.RateLimiter::availableIn($key).' segundos.',
            ], 429);
        }

        try {
            $seller = $this->pins->identify(
                TenantContext::requireCompanyId(),
                StoreContext::requireStoreId(),
                $validated['pin'],
            );
        } catch (ValidationException $exception) {
            RateLimiter::hit($key, 300);

            throw $exception;
        }

        RateLimiter::clear($key);

        return response()->json([
            'seller' => [
                'value' => $seller->id,
                'label' => $seller->full_name,
                'position' => $seller->position,
            ],
        ]);
    }
}
