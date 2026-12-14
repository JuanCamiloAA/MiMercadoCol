<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\RecordMembershipPaymentRequest;
use App\Http\Requests\Platform\RecordMembershipRefundRequest;
use App\Http\Requests\Platform\StoreMembershipChargeRequest;
use App\Http\Requests\Platform\StoreMembershipCreditNoteRequest;
use App\Http\Requests\Platform\UpdateCompanyBillingDataRequest;
use App\Models\BillingCycle;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\MembershipCharge;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\MembershipPlan;
use App\Services\Membership\CompanyBillingData;
use App\Services\Membership\MembershipBillingPresenter;
use App\Services\Membership\MembershipBillingService;
use App\Services\Membership\MembershipInvoiceService;
use App\Services\PlatformSettingsService;
use App\Support\Money;
use App\Support\Uploads;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Plataforma > Cobros de membresía: todas las facturas con su saldo, y lo que el super usuario hace
 * a mano: generar un cobro, registrar un pago recibido por fuera, la nota credito (retiro) y la
 * devolucion de la plata. Las mismas acciones salen en Empresas > Editar > «Cobros y facturas».
 */
class MembershipBillingController extends Controller
{
    public function __construct(
        protected MembershipInvoiceService $invoices,
        protected MembershipBillingPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search')),
            'status' => in_array($request->query('status'), [...MembershipInvoice::STATUSES, 'open', 'overdue'], true) ? (string) $request->query('status') : '',
            'company' => ctype_digit((string) $request->query('company')) ? (string) $request->query('company') : '',
            'from' => $this->date($request->query('from'))?->toDateString() ?? '',
            'to' => $this->date($request->query('to'))?->toDateString() ?? '',
        ];

        $invoices = MembershipInvoice::query()
            ->whereHas('company')
            ->with(['company:id,name', 'fiscalDocument', 'creditNotes.fiscalDocument'])
            ->when($filters['search'], fn (Builder $query, string $search) => $query->where(function (Builder $inner) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $inner->where('number', 'like', $like)
                    ->orWhere('concept', 'like', $like)
                    ->orWhereHas('company', fn (Builder $company) => $company->where('name', 'like', $like)->orWhere('legal_name', 'like', $like)->orWhere('tax_id', 'like', $like));
            }))
            ->when($filters['status'], fn (Builder $query, string $status) => match ($status) {
                'open' => $query->whereIn('status', MembershipInvoice::OPEN_STATUSES),
                'overdue' => $query->whereIn('status', MembershipInvoice::OPEN_STATUSES)->whereNotNull('due_at')->where('due_at', '<', now()),
                default => $query->where('status', $status),
            })
            ->when($filters['company'], fn (Builder $query, string $company) => $query->where('company_id', (int) $company))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('issued_at', '>=', Carbon::parse($from, 'America/Bogota')->startOfDay()))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('issued_at', '<=', Carbon::parse($to, 'America/Bogota')->endOfDay()))
            ->latest('issued_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (MembershipInvoice $invoice) => $this->presenter->invoiceRow($invoice));

        return Inertia::render('Platform/MembershipBilling/Index', [
            'invoices' => $invoices,
            'filters' => $filters,
            'summary' => $this->summary(),
            'companies' => Company::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Company $company) => ['value' => (string) $company->id, 'label' => $company->name])->values(),
            'options' => $this->presenter->formOptions(),
        ]);
    }

    public function show(MembershipInvoice $invoice): Response
    {
        abort_unless($invoice->company()->exists(), 404);

        return Inertia::render('Platform/MembershipBilling/Show', [
            'invoice' => $this->presenter->invoiceDetail($invoice),
            'context' => $this->presenter->companyContext($invoice->company),
            'options' => $this->presenter->formOptions(),
        ]);
    }

    /** Lo que necesitan los formularios para una empresa elegida en el listado. */
    public function options(Company $company): JsonResponse
    {
        return response()->json($this->presenter->companyContext($company));
    }

    /** «Generar cobro». */
    public function store(StoreMembershipChargeRequest $request): RedirectResponse
    {
        $company = Company::query()->findOrFail($request->validated('company_id'));
        $invoice = $this->invoices->charge(
            $company,
            MembershipPlan::query()->findOrFail($request->validated('plan_id')),
            BillingCycle::query()->findOrFail($request->validated('cycle_id')),
            (int) $request->validated('amount'),
            $request->validated('price_reason'),
            $request->validated('due_on') ? Carbon::parse($request->validated('due_on'), 'America/Bogota')->endOfDay() : null,
            $request->user(),
        );

        return redirect()->route('platform.membership_billing.show', $invoice)
            ->with('success', "Factura {$invoice->number} generada por ".Money::format($invoice->total).'.'.$this->documentNotice($invoice));
    }

    /** «Registrar pago». */
    public function pay(RecordMembershipPaymentRequest $request, MembershipBillingService $billing): RedirectResponse
    {
        $company = Company::query()->findOrFail($request->validated('company_id'));
        $charge = $billing->recordPayment($company, $request->safe()->except('receipt'), $request->file('receipt'), $request->user());
        $invoice = $charge->invoice()->firstOrFail();
        $company->refresh();

        $message = $invoice->balance() > 0
            ? "Abono de ".Money::format($charge->amount)." a la factura {$invoice->number}. Queda un saldo de ".Money::format($invoice->balance()).'.'
            : "Pago registrado: la factura {$invoice->number} quedó pagada y la membresía vence el ".$company->membership_ends_at?->timezone('America/Bogota')->format('d/m/Y').'.';

        return back()->with('success', $message.$this->documentNotice($invoice));
    }

    /** La nota credito (retiro de la empresa). */
    public function credit(StoreMembershipCreditNoteRequest $request, MembershipInvoice $invoice): RedirectResponse
    {
        $note = $this->invoices->credit(
            $invoice,
            (string) $request->validated('mode'),
            $request->validated('amount') !== null ? (int) $request->validated('amount') : null,
            (string) $request->validated('reason'),
            (bool) $request->validated('cancels_membership'),
            $request->user(),
        );

        $message = "Nota crédito {$note->number} por ".Money::format($note->amount).'.';

        if ($note->applied_to_balance > 0) {
            $message .= ' Saldó '.Money::format($note->applied_to_balance).' de lo que faltaba por pagar.';
        }

        if ($note->refund_amount > 0) {
            $message .= ' Quedan '.Money::format($note->refund_amount).' por devolver: regístralo cuando salga la plata.';
        }

        return back()->with('success', $message);
    }

    /** «Registrar devolución». */
    public function refund(RecordMembershipRefundRequest $request, MembershipCreditNote $note): RedirectResponse
    {
        $amount = $note->refundPending();
        $this->invoices->refund($note, $request->safe()->except('receipt'), $request->file('receipt'), $request->user());

        return back()->with('success', 'Devolución de '.Money::format($amount)." registrada en la nota {$note->number}.");
    }

    /** «Emitir factura electrónica»: la que nacio cuando la plataforma no emitia. */
    public function issue(Request $request, MembershipInvoice $invoice): RedirectResponse
    {
        $this->invoices->issueElectronic($invoice, $request->user());

        return back()->with('success', "La factura {$invoice->number} quedó en cola para emitirse.".$this->documentNotice($invoice->fresh()));
    }

    /** Los datos con que se le factura a la empresa. */
    public function billingData(UpdateCompanyBillingDataRequest $request, Company $company, CompanyBillingData $billing): RedirectResponse
    {
        $billing->save($company, $request->validated());

        return back()->with('success', 'Los datos de facturación de la empresa quedaron guardados. Las facturas nuevas salen con ellos.');
    }

    public function pdf(MembershipInvoice $invoice, PlatformSettingsService $platform): SymfonyResponse
    {
        return self::invoicePdf($invoice, $platform);
    }

    public function paymentReceipt(MembershipCharge $charge): SymfonyResponse
    {
        abort_if($charge->receipt_path === null || ! Uploads::privateDisk()->exists($charge->receipt_path), 404);

        return Uploads::privateDisk()->response($charge->receipt_path, 'soporte-'.$charge->reference.'.'.pathinfo($charge->receipt_path, PATHINFO_EXTENSION));
    }

    public function refundReceipt(MembershipCreditNote $note): SymfonyResponse
    {
        abort_if($note->refund_receipt_path === null || ! Uploads::privateDisk()->exists($note->refund_receipt_path), 404);

        return Uploads::privateDisk()->response($note->refund_receipt_path, 'devolucion-'.$note->number.'.'.pathinfo($note->refund_receipt_path, PATHINFO_EXTENSION));
    }

    /**
     * La representacion de la factura en PDF (la misma para la plataforma y para la empresa). No es
     * la factura electronica: esa la entrega el proveedor y se descarga aparte.
     */
    public static function invoicePdf(MembershipInvoice $invoice, PlatformSettingsService $platform): SymfonyResponse
    {
        $invoice->loadMissing(['company', 'charges', 'creditNotes', 'fiscalDocument']);

        return Pdf::loadView('pdf.membership-invoice', [
            'invoice' => $invoice,
            'charges' => $invoice->charges->where('status', MembershipCharge::STATUS_APPROVED)->values(),
            'notes' => $invoice->creditNotes,
            'document' => $invoice->fiscalDocument,
            'platformName' => $platform->name(),
            'supportEmail' => $platform->get('platform.support_email'),
        ])->setPaper('letter')->download("factura-{$invoice->number}.pdf");
    }

    /**
     * Las cifras de arriba: lo que se debe, lo vencido, lo cobrado en el mes y lo que hay por devolver.
     *
     * @return array<string, int>
     */
    protected function summary(): array
    {
        $open = MembershipInvoice::query()->whereHas('company')->whereIn('status', MembershipInvoice::OPEN_STATUSES)->get(['id', 'total', 'paid_total', 'credited_total', 'refunded_total', 'due_at']);
        $monthStart = now()->setTimezone('America/Bogota')->startOfMonth()->setTimezone(config('app.timezone'));

        return [
            'receivable' => (int) $open->sum(fn (MembershipInvoice $invoice) => max(0, $invoice->balance())),
            'overdue' => (int) $open->filter(fn (MembershipInvoice $invoice) => $invoice->due_at?->isPast())->sum(fn (MembershipInvoice $invoice) => max(0, $invoice->balance())),
            'open_count' => $open->count(),
            'collected_month' => (int) MembershipCharge::query()->whereHas('company')
                ->where('status', MembershipCharge::STATUS_APPROVED)
                ->where('paid_at', '>=', $monthStart)
                ->sum('amount'),
            'refund_pending' => (int) MembershipCreditNote::query()->whereHas('company')
                ->whereColumn('refunded_amount', '<', 'refund_amount')
                ->selectRaw('COALESCE(SUM(refund_amount - refunded_amount), 0) as pending')
                ->value('pending'),
        ];
    }

    protected function documentNotice(MembershipInvoice $invoice): string
    {
        $document = FiscalDocument::query()->withoutGlobalScopes()
            ->where('membership_invoice_id', $invoice->id)
            ->whereNull('membership_credit_note_id')
            ->where('is_test', false)
            ->first();

        if (! $document) {
            return $this->presenter->platformEmits() ? '' : ' La plataforma todavía no emite factura electrónica.';
        }

        return $document->status === FiscalDocument::STATUS_REJECTED
            ? ' La factura electrónica quedó rechazada: '.$document->last_error
            : ' La factura electrónica va en camino al proveedor.';
    }

    protected function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
