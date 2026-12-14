<?php

namespace App\Http\Controllers\Fiscal;

use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Fiscal\Providers\ProviderTestResult;
use App\Http\Controllers\Concerns\AuthorizesCompanyRecords;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\StoreFiscalAccountRequest;
use App\Http\Requests\Fiscal\UpdateFiscalAccountRequest;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalActivation;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Pestaña «Proveedor»: las cuentas de la empresa en su proveedor tecnologico. Una en uso por
 * ambiente (`FiscalActivation::useAccount`). Las llaves secretas solo se reemplazan.
 */
class AccountController extends Controller
{
    use AuthorizesCompanyRecords;

    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalProviderRegistry $providers,
    ) {}

    public function store(StoreFiscalAccountRequest $request): RedirectResponse
    {
        $keys = $request->providerKeys();

        FiscalProviderAccount::query()->create([
            'company_id' => TenantContext::requireCompanyId(),
            'provider' => $request->validated('provider'),
            'environment' => $request->validated('environment'),
            'label' => $request->validated('label'),
            'public_fields' => $keys['public'],
            'secret_fields' => $keys['secret'],
            'is_current' => false,
            'created_by_user_id' => $request->user()->id,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return back()->with('success', 'La cuenta quedó guardada. Prueba la conexión y márcala «en uso».');
    }

    public function update(UpdateFiscalAccountRequest $request, FiscalProviderAccount $account): RedirectResponse
    {
        $this->authorizeCompany($account);
        $keys = $request->providerKeys($account);

        $account->forceFill([
            'label' => $request->validated('label'),
            'public_fields' => $keys['public'],
            'secret_fields' => $keys['secret'],
            // Llaves nuevas: hay que volver a probar.
            'verified_at' => null,
            'last_error' => null,
            'updated_by_user_id' => $request->user()->id,
        ])->save();

        return back()->with('success', 'Las llaves quedaron guardadas. Vuelve a probar la conexión.');
    }

    /** «Usar esta cuenta»: la actual de su ambiente. */
    public function use(Request $request, FiscalProviderAccount $account): RedirectResponse
    {
        $this->authorizeCompany($account);
        $this->activation->useAccount($account);

        $account->forceFill(['updated_by_user_id' => $request->user()->id])->save();

        return back()->with('success', "Desde ahora se usa esta cuenta en {$this->environmentNoun($account)}.");
    }

    /** Un token nuevo para la URL del webhook: la vieja deja de funcionar en el acto. */
    public function rotate(Request $request, FiscalProviderAccount $account): RedirectResponse
    {
        $this->authorizeCompany($account);

        $account->forceFill([
            'webhook_token' => FiscalProviderAccount::newWebhookToken(),
            'updated_by_user_id' => $request->user()->id,
        ])->save();

        return back()->with('success', 'La URL del webhook cambió: dásela de nuevo a tu proveedor.');
    }

    /** «Probar conexión»: llena `verified_at` o `last_error`. */
    public function test(FiscalProviderAccount $account): RedirectResponse
    {
        $this->authorizeCompany($account);
        $connector = $this->activation->connector($account);

        try {
            $result = $connector ? $connector->test($account) : new ProviderTestResult(false, 'Ese conector ya no existe.');
        } catch (Throwable) {
            $result = new ProviderTestResult(false, 'No se pudo probar la conexión.');
        }

        $account->forceFill([
            'verified_at' => $result->ok ? now() : null,
            'last_error' => $result->ok ? null : mb_substr($result->message, 0, 250),
        ])->save();

        return back()->with($result->ok ? 'success' : 'error', $result->message);
    }

    /** Solo una cuenta sin documentos, y nunca la de produccion en uso con el modulo activo. */
    public function destroy(FiscalProviderAccount $account): RedirectResponse
    {
        $this->authorizeCompany($account);

        if (FiscalDocument::query()->withoutGlobalScopes()->where('provider_account_id', $account->id)->exists()) {
            return back()->with('error', 'Esta cuenta ya emitió documentos: no se borra. Usa otra y deja esta sin usar.');
        }

        $live = $this->activation->profileFor((int) $account->company_id)?->status === FiscalProfile::STATUS_LIVE;

        if ($live && $account->is_current && $account->environment === FiscalProviderAccount::ENV_PRODUCTION) {
            return back()->with('error', 'Es la cuenta de producción en uso con la facturación activa. Usa otra antes de borrarla.');
        }

        $account->mappings()->delete();
        $account->delete();

        return back()->with('success', 'La cuenta quedó borrada.');
    }

    protected function environmentNoun(FiscalProviderAccount $account): string
    {
        return $account->environment === FiscalProviderAccount::ENV_PRODUCTION ? 'producción' : 'pruebas';
    }
}
