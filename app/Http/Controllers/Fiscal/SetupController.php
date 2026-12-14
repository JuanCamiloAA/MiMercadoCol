<?php

namespace App\Http\Controllers\Fiscal;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FiscalProvider;
use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Http\Controllers\Controller;
use App\Models\FiscalDocument;
use App\Models\FiscalMapping;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProviderAccount;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Store;
use App\Services\Fiscal\FiscalActivation;
use App\Services\Fiscal\FiscalDocumentPolicy;
use App\Services\Fiscal\FiscalMappingCatalog;
use App\Services\Fiscal\FiscalPresenter;
use App\Services\PlatformSettingsService;
use App\Services\SettingsService;
use App\Settings\SettingsSchema;
use App\Support\FiscalRoutes;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Facturacion electronica > Configuracion: Empresa, Proveedor, Numeracion, Equivalencias, Reglas y
 * Pruebas. Cada pestaña la pinta el navegador solo si el usuario tiene su permiso.
 */
class SetupController extends Controller
{
    public const TABS = ['company', 'provider', 'numbering', 'mappings', 'rules', 'tests'];

    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalProviderRegistry $providers,
        protected FiscalPresenter $presenter,
        protected FiscalMappingCatalog $mappingCatalog,
        protected SettingsService $settings,
        protected PlatformSettingsService $platform,
        protected FiscalDocumentPolicy $policy,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $companyId = TenantContext::requireCompanyId();
        $company = TenantContext::company();
        $profile = $this->activation->profileFor($companyId);

        if (! $profile) {
            return redirect()->route(FiscalRoutes::name('einvoicing.index'))->with('error', 'Primero hay que empezar la configuración.');
        }

        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'company';

        $accounts = FiscalProviderAccount::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->withCount('documents')
            ->orderBy('environment')->orderBy('provider')
            ->get();

        $production = $accounts->first(fn (FiscalProviderAccount $account) => $account->is_current && $account->environment === FiscalProviderAccount::ENV_PRODUCTION);
        $productionConnector = $production ? $this->activation->connector($production) : null;

        // El emisor de la plataforma solo emite facturas y notas credito de membresia.
        $platform = (bool) $company?->is_platform_issuer;
        $types = $platform ? [FiscalDocument::TYPE_INVOICE, FiscalDocument::TYPE_CREDIT_NOTE] : FiscalDocument::TYPES;

        return Inertia::render('EInvoicing/Setup', [
            'tab' => $tab,
            'company' => [
                'name' => $company?->name,
                'legal_name' => $company?->legal_name,
                'tax_id' => $platform ? null : $company?->tax_id,
                'is_platform' => $platform,
            ],
            'profile' => $this->presenter->profile($profile),
            'catalog' => [
                ...DianCatalog::forScreens(),
                'document_types' => collect($types)->map(fn (string $type) => ['value' => $type, 'label' => FiscalDocument::TYPE_LABELS[$type]])->values(),
                'environments' => DianCatalog::options(FiscalProviderAccount::ENVIRONMENT_LABELS),
            ],
            'providers' => $this->providers->catalogue(),
            'capabilityLabels' => FiscalProvider::CAPABILITY_LABELS,
            'accounts' => $accounts->map(fn (FiscalProviderAccount $account) => $this->presenter->account($account))->values(),
            'ranges' => FiscalNumberingRange::query()->withoutGlobalScopes()
                ->with(['store' => fn ($q) => $q->withoutGlobalScopes(), 'register' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('company_id', $companyId)
                ->orderBy('environment')->orderBy('document_type')->orderBy('id')
                ->get()
                ->map(fn (FiscalNumberingRange $range) => $this->presenter->range($range))
                ->values(),
            'stores' => Store::query()->withoutGlobalScopes()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Store $store) => ['value' => (string) $store->id, 'label' => $store->name])->values(),
            'registers' => Register::query()->withoutGlobalScopes()->where('company_id', $companyId)->orderBy('code')->get(['id', 'store_id', 'code', 'name'])
                ->map(fn (Register $register) => ['value' => (string) $register->id, 'label' => trim($register->code.' · '.$register->name), 'store_id' => (string) $register->store_id])->values(),
            'numbering' => [
                'own_numbering' => $production && $productionConnector ? $productionConnector->numbersFor($production) : false,
                'sync' => $production && $productionConnector ? $productionConnector->supportsFor($production, FiscalProvider::CAP_NUMBERING_SYNC) : false,
            ],
            'mappings' => $this->mappings($companyId, $accounts->all()),
            'rules' => $this->rules($companyId),
            'tests' => $this->tests($companyId, $accounts->all()),
        ]);
    }

    /**
     * Las equivalencias de cada cuenta cuyo conector las pide.
     *
     * @param  list<FiscalProviderAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    protected function mappings(int $companyId, array $accounts): array
    {
        $result = [];

        foreach ($accounts as $account) {
            $connector = $this->activation->connector($account);
            $declared = $connector?->mappings() ?? [];

            if ($declared === []) {
                continue;
            }

            $saved = FiscalMapping::query()->withoutGlobalScopes()
                ->where('provider_account_id', $account->id)
                ->get()
                ->groupBy('type')
                ->map(fn ($rows) => $rows->pluck('remote_value', 'local_key'));

            $types = [];

            foreach ($declared as $mapping) {
                $options = [];

                if ($mapping['remote_options']) {
                    try {
                        $options = $connector->remoteOptions($account, $mapping['type']);
                    } catch (Throwable) {
                        $options = [];
                    }
                }

                $items = [];

                foreach ($this->mappingCatalog->localItems($companyId, $mapping['type']) as $key => $label) {
                    $items[] = ['key' => (string) $key, 'label' => $label, 'value' => $saved[$mapping['type']][(string) $key] ?? null];
                }

                $types[] = [
                    'type' => $mapping['type'],
                    'label' => $mapping['label'] ?? (FiscalMappingCatalog::TYPE_LABELS[$mapping['type']] ?? $mapping['type']),
                    'required' => (bool) $mapping['required'],
                    'options' => $options,
                    'items' => $items,
                ];
            }

            $result[] = [
                'account_id' => $account->id,
                'account_label' => ($account->label ?: $connector->label()).' · '.$account->environmentLabel(),
                'types' => $types,
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(int $companyId): array
    {
        $values = [];

        foreach (SettingsSchema::keysFor(SettingsSchema::TAB_EINVOICING) as $key) {
            $values[substr($key, strlen('einvoicing.'))] = $this->settings->get($companyId, $key);
        }

        return [
            'values' => $values,
            'uvt_value' => $this->platform->get('einvoicing.uvt_value'),
            'uvt_year' => $this->platform->get('einvoicing.uvt_year'),
            'threshold_amount' => $this->policy->thresholdAmount($companyId),
        ];
    }

    /**
     * La pestaña «Pruebas»: cuentas de pruebas, ventas recientes, pruebas aceptadas y las ultimas.
     *
     * @param  list<FiscalProviderAccount>  $accounts
     * @return array<string, mixed>
     */
    protected function tests(int $companyId, array $accounts): array
    {
        $testing = array_values(array_filter($accounts, fn (FiscalProviderAccount $account) => $account->environment === FiscalProviderAccount::ENV_TESTING));

        $recentTests = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_test', true)
            ->latest('id')
            ->limit(10)
            ->get();

        return [
            'accounts' => array_map(fn (FiscalProviderAccount $account) => [
                'value' => (string) $account->id,
                'label' => ($account->label ?: ($this->activation->connector($account)?->label() ?? $account->provider)).($account->verified_at ? '' : ' (sin probar)'),
                'is_current' => (bool) $account->is_current,
            ], $testing),
            'sales' => Sale::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('total', '>', 0)
                ->latest('id')
                ->limit(15)
                ->get(['id', 'number', 'total', 'sold_at'])
                ->map(fn (Sale $sale) => ['value' => (string) $sale->id, 'label' => $sale->number.' · $ '.number_format($sale->total, 0, ',', '.')])
                ->values(),
            'accepted' => FiscalDocument::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('is_test', true)
                ->where('status', FiscalDocument::STATUS_ACCEPTED)
                ->whereIn('document_type', [FiscalDocument::TYPE_POS, FiscalDocument::TYPE_INVOICE])
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (FiscalDocument $document) => [
                    'value' => (string) $document->id,
                    'label' => (FiscalDocument::TYPE_SHORT_LABELS[$document->document_type] ?? $document->document_type).' '.($document->full_number ?? $document->uuid),
                    'document_type' => $document->document_type,
                ])
                ->values(),
            'recent' => $recentTests->map(fn (FiscalDocument $document) => $this->presenter->row($document))->values(),
        ];
    }
}
