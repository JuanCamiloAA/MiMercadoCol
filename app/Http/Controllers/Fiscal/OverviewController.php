<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\ChangeFiscalStatusRequest;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalActivation;
use App\Services\Fiscal\FiscalAlerts;
use App\Services\Fiscal\FiscalPresenter;
use App\Support\FiscalRoutes;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Facturacion electronica > Resumen: la tarjeta de «Empezar», la lista de requisitos mientras se
 * prepara, y el estado del dia cuando esta activa.
 */
class OverviewController extends Controller
{
    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalAlerts $alerts,
        protected FiscalPresenter $presenter,
    ) {}

    public function index(): Response
    {
        $companyId = TenantContext::requireCompanyId();
        $company = TenantContext::company();
        $profile = $this->activation->profileFor($companyId);
        $account = $this->activation->currentAccount($companyId, FiscalProviderAccount::ENV_PRODUCTION);
        $live = $profile?->status === FiscalProfile::STATUS_LIVE;

        return Inertia::render('EInvoicing/Index', [
            'profile' => $this->presenter->profile($profile),
            'planAllows' => $this->activation->planAllows($companyId),
            'checklist' => $profile && $company && ! $live ? $this->activation->checklist($company) : [],
            'account' => $account ? $this->presenter->account($account) : null,
            'today' => $live ? $this->today($companyId) : null,
            'alerts' => $profile ? $this->alerts->for($companyId) : [],
        ]);
    }

    /** «Empezar» (o «Retomar»): deja la empresa en preparacion con su NIT. */
    public function start(Request $request): RedirectResponse
    {
        TenantContext::requireCompanyId();
        $this->activation->start(TenantContext::company(), $request->user());

        return redirect()->route(FiscalRoutes::name('einvoicing.setup'), ['tab' => 'company'])
            ->with('success', FiscalRoutes::isPlatform()
                ? 'La facturación electrónica de la plataforma quedó en preparación. Las membresías no emiten hasta que la actives.'
                : 'La facturación electrónica quedó en preparación. Nada cambia en tus ventas hasta que la actives.');
    }

    /** Activar, apagar o retomar. Si a la lista le falta algo, vuelve con lo que falta. */
    public function status(ChangeFiscalStatusRequest $request): RedirectResponse
    {
        TenantContext::requireCompanyId();
        $status = (string) $request->validated('status');

        $this->activation->moveTo(TenantContext::company(), $status, $request->user());

        return back()->with('success', match ($status) {
            FiscalProfile::STATUS_LIVE => FiscalRoutes::isPlatform()
                ? 'La facturación electrónica de la plataforma quedó activa: las facturas y notas de membresía nuevas ya emiten su documento.'
                : 'La facturación electrónica quedó activa: las ventas nuevas ya emiten su documento.',
            FiscalProfile::STATUS_OFF => 'La facturación electrónica quedó apagada. Lo que ya estaba numerado se sigue enviando.',
            default => 'La facturación electrónica volvió a preparación.',
        });
    }

    /**
     * Los documentos de hoy por grupo de estado.
     *
     * @return array{accepted: int, open: int, problems: int}
     */
    protected function today(int $companyId): array
    {
        $counts = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_test', false)
            ->where('issued_at', '>=', now()->startOfDay())
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sum = fn (array $statuses) => (int) collect($statuses)->sum(fn (string $status) => (int) ($counts[$status] ?? 0));

        return [
            'accepted' => $sum([FiscalDocument::STATUS_ACCEPTED]),
            'open' => $sum(FiscalDocument::OPEN_STATUSES),
            'problems' => $sum(FiscalDocument::PROBLEM_STATUSES),
        ];
    }
}
