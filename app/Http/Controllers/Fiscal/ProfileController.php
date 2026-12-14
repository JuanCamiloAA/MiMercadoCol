<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\UpdateFiscalProfileRequest;
use App\Services\Fiscal\FiscalActivation;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;

/**
 * Pestaña «Empresa»: los datos del emisor. En una empresa, razon social y NIT visible siguen en
 * Ajustes > Empresa. El emisor de la plataforma no tiene esa pantalla: aqui se escriben los dos.
 */
class ProfileController extends Controller
{
    public function __construct(protected FiscalActivation $activation) {}

    public function update(UpdateFiscalProfileRequest $request): RedirectResponse
    {
        $profile = $this->activation->profileFor(TenantContext::requireCompanyId());
        abort_if(! $profile, 404);

        $data = $request->validated();
        $profile->fill(Arr::except($data, ['legal_name', 'trade_name']))->save();

        $company = TenantContext::company();

        if ($company?->is_platform_issuer) {
            // El NIT se queda en el perfil: `companies.tax_id` es unico y el de la plataforma puede
            // ser el de una empresa cliente.
            $company->forceFill([
                'legal_name' => $data['legal_name'] ?? $company->legal_name,
                'name' => $data['trade_name'] ?? $company->name,
                'email' => $profile->email,
                'phone' => $profile->phone,
                'address' => $profile->address,
            ])->save();
            TenantContext::forgetCompany();

            return back()->with('success', 'Los datos fiscales de la plataforma quedaron guardados.');
        }

        return back()->with('success', 'Los datos fiscales de la empresa quedaron guardados.');
    }
}
