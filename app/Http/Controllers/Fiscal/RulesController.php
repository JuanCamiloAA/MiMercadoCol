<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\UpdateFiscalRulesRequest;
use App\Services\SettingsService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;

/** Pestaña «Reglas»: los ajustes `einvoicing.*`, por `SettingsService`. */
class RulesController extends Controller
{
    public function update(UpdateFiscalRulesRequest $request, SettingsService $settings): RedirectResponse
    {
        $settings->setMany(TenantContext::requireCompanyId(), $request->values());

        return back()->with('success', 'Las reglas quedaron guardadas.');
    }
}
