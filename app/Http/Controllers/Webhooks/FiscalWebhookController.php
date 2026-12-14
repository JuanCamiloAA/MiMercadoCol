<?php

namespace App\Http\Controllers\Webhooks;

use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Http\Controllers\Controller;
use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Los avisos de los proveedores de facturacion electronica: `/webhooks/facturacion/{provider}/{token}`.
 * El token dice de que cuenta es. Mismo orden que `PaymentWebhookController`:
 *
 * 1. Cuenta: token y proveedor tienen que casar → si no, 404.
 * 2. Firma, con el secreto DE ESA CUENTA → si no sirve, 401.
 * 3. Relectura con `fetch()`: el aviso es una pista, nunca cambia el estado solo → 503 si el
 *    proveedor no responde, para que reintente.
 *
 * Un documento que no se reconoce responde 200 sin hacer nada. Es idempotente: un aceptado no se
 * vuelve a tocar.
 */
class FiscalWebhookController extends Controller
{
    public function __construct(
        protected FiscalProviderRegistry $providers,
        protected FiscalDispatcher $dispatcher,
    ) {}

    public function __invoke(Request $request, string $provider, string $token): JsonResponse
    {
        $account = FiscalProviderAccount::query()->withoutGlobalScopes()
            ->where('provider', $provider)
            ->where('webhook_token', $token)
            ->first();

        if (! $account || ! $this->providers->exists($provider)) {
            return response()->json(['message' => 'Cuenta desconocida.'], 404);
        }

        try {
            $event = $this->providers->for($provider)->verifyWebhook($request, $account);
        } catch (Throwable) {
            $event = null;
        }

        if ($event === null) {
            Log::warning('Facturación electrónica: aviso con firma inválida.', ['provider' => $provider, 'account' => $account->id, 'ip' => $request->ip()]);

            return response()->json(['message' => 'Firma inválida.'], 401);
        }

        $outcome = $this->dispatcher->handleEvent($account, $event);

        return match ($outcome) {
            FiscalDispatcher::EVENT_UNANSWERED => response()->json(['message' => 'No se pudo verificar el documento.'], 503),
            FiscalDispatcher::EVENT_UNKNOWN => response()->json(['message' => 'Documento desconocido.']),
            default => response()->json(['message' => 'Recibido.']),
        };
    }
}
