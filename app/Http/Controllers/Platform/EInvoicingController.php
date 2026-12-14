<?php

namespace App\Http\Controllers\Platform;

use App\Fiscal\Providers\FiscalProvider;
use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\UpdateEInvoicingPlatformRequest;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Services\PlatformSettingsService;
use App\Support\PlatformIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Plataforma > Facturación electrónica: que conectores pueden usar las empresas, la UVT del año y
 * como va cada empresa. Apagar un conector no borra cuentas: lo ya numerado se sigue enviando.
 */
class EInvoicingController extends Controller
{
    public function __construct(
        protected FiscalProviderRegistry $providers,
        protected PlatformSettingsService $platform,
    ) {}

    public function index(): Response
    {
        $accounts = FiscalProviderAccount::query()->withoutGlobalScopes()
            ->groupBy('provider')
            ->select('provider', DB::raw('COUNT(*) as accounts'), DB::raw('SUM(is_current) as current'))
            ->get()
            ->keyBy('provider');

        $profiles = FiscalProfile::query()->withoutGlobalScopes()->get()->keyBy('company_id');
        $current = FiscalProviderAccount::query()->withoutGlobalScopes()
            ->where('environment', FiscalProviderAccount::ENV_PRODUCTION)
            ->where('is_current', true)
            ->get(['company_id', 'provider'])
            ->keyBy('company_id');
        $problems = FiscalDocument::query()->withoutGlobalScopes()
            ->where('environment', FiscalProviderAccount::ENV_PRODUCTION)
            ->whereIn('status', FiscalDocument::PROBLEM_STATUSES)
            ->groupBy('company_id')
            ->select('company_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'company_id');
        $labels = collect($this->providers->catalogue(false))->pluck('label', 'provider');
        $issuerId = PlatformIssuer::existingId();
        $issuer = $issuerId ? ($profiles[$issuerId] ?? null) : null;

        return Inertia::render('Platform/EInvoicing/Index', [
            // La plataforma como emisor de sus facturas de membresía (pestañas de al lado).
            'issuer' => [
                'started' => $issuer !== null,
                'status' => $issuer?->status ?? 'off',
                'status_label' => $issuer?->statusLabel() ?? 'Apagada',
            ],
            'providers' => collect($this->providers->catalogue(false))->map(fn (array $row) => [
                'provider' => $row['provider'],
                'label' => $row['label'],
                'description' => $row['description'],
                'capabilities' => $row['capabilities'],
                'enabled' => $row['enabled'],
                'testing_only' => $row['testing_only'],
                'accounts' => (int) ($accounts[$row['provider']]->accounts ?? 0),
                'accounts_current' => (int) ($accounts[$row['provider']]->current ?? 0),
            ])->values(),
            'capabilityLabels' => FiscalProvider::CAPABILITY_LABELS,
            'uvt' => [
                'value' => $this->platform->get('einvoicing.uvt_value'),
                'year' => $this->platform->get('einvoicing.uvt_year'),
            ],
            'companies' => Company::query()
                ->whereIn('id', $profiles->keys())
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(function (Company $company) use ($profiles, $current, $problems, $labels) {
                    $profile = $profiles[$company->id];
                    $provider = $current[$company->id]->provider ?? null;

                    return [
                        'id' => $company->id,
                        'name' => $company->name,
                        'status' => $profile->status,
                        'status_label' => $profile->statusLabel(),
                        'live_since' => $profile->activated_at?->toIso8601String(),
                        'provider' => $provider ? ($labels[$provider] ?? $provider) : null,
                        'problems' => (int) ($problems[$company->id] ?? 0),
                    ];
                })
                ->values(),
        ]);
    }

    public function update(UpdateEInvoicingPlatformRequest $request): RedirectResponse
    {
        $this->platform->set('einvoicing.company_providers', array_values($request->validated('providers')));
        $this->platform->set('einvoicing.uvt_value', $request->validated('uvt_value') !== null ? (int) $request->validated('uvt_value') : null);
        $this->platform->set('einvoicing.uvt_year', $request->validated('uvt_year') !== null ? (int) $request->validated('uvt_year') : null);

        return back()->with('success', 'La facturación electrónica de la plataforma quedó guardada.');
    }
}
