<?php

namespace App\Services\Membership;

use App\Fiscal\DianCatalog;
use App\Models\BillingCycle;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\MembershipCharge;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\MembershipPlan;
use App\Services\Fiscal\FiscalActivation;
use App\Support\PlatformIssuer;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Lo que pintan Plataforma > Cobros de membresía, la pestaña «Cobros y facturas» de cada empresa
 * y Ajustes > Membresía: facturas, pagos, notas y lo que necesitan los formularios. Los precios
 * salen de `MembershipPricing`, nunca del `.tsx`.
 */
class MembershipBillingPresenter
{
    public function __construct(
        protected MembershipInvoiceService $invoices,
        protected CompanyBillingData $billing,
        protected FiscalActivation $activation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function invoiceRow(MembershipInvoice $invoice): array
    {
        $document = $invoice->relationLoaded('fiscalDocument') ? $invoice->fiscalDocument : $invoice->fiscalDocument()->first();
        $notes = $invoice->relationLoaded('creditNotes') ? $invoice->creditNotes : $invoice->creditNotes()->with('fiscalDocument')->get();
        $refundPending = (int) $notes->sum(fn (MembershipCreditNote $note) => $note->refundPending());

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'company' => $invoice->relationLoaded('company') && $invoice->company
                ? ['id' => $invoice->company->id, 'name' => $invoice->company->name]
                : null,
            'concept' => $invoice->concept,
            'period_starts_at' => $invoice->period_starts_at?->copy()->setTimezone('America/Bogota')->toDateString(),
            'period_ends_at' => $invoice->period_ends_at?->copy()->setTimezone('America/Bogota')->subDay()->toDateString(),
            'subtotal' => (int) $invoice->subtotal,
            'tax_total' => (int) $invoice->tax_total,
            'tax_rate' => (float) $invoice->tax_rate,
            'total' => (int) $invoice->total,
            'paid_total' => (int) $invoice->paid_total,
            'credited_total' => (int) $invoice->credited_total,
            'refunded_total' => (int) $invoice->refunded_total,
            'balance' => max(0, $invoice->balance()),
            'refund_pending' => $refundPending,
            'status' => $invoice->status,
            'status_label' => $invoice->statusLabel(),
            'source' => $invoice->source,
            'source_label' => $invoice->sourceLabel(),
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'due_at' => $invoice->due_at?->toIso8601String(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'overdue' => $invoice->isOpen() && $invoice->due_at !== null && $invoice->due_at->isPast(),
            'document' => $document ? $this->document($document) : null,
            // Lo justo para el listado; el detalle completo va en `invoiceDetail`.
            'credit_notes' => $notes->map(fn (MembershipCreditNote $note) => [
                'id' => $note->id,
                'number' => $note->number,
                'amount' => (int) $note->amount,
                'refund_pending' => $note->refundPending(),
                'issued_at' => $note->issued_at?->toIso8601String(),
                'document' => $note->fiscalDocument ? $this->document($note->fiscalDocument) : null,
            ])->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceDetail(MembershipInvoice $invoice): array
    {
        $invoice->loadMissing(['company', 'plan', 'cycle', 'createdBy', 'charges.createdBy', 'creditNotes.createdBy', 'creditNotes.refundedBy', 'creditNotes.fiscalDocument', 'fiscalDocument']);

        return [
            ...$this->invoiceRow($invoice),
            'plan' => $invoice->plan?->name,
            'cycle' => $invoice->cycle?->name,
            'list_price' => $invoice->list_price,
            'price_reason' => $invoice->price_reason,
            'buyer' => $invoice->buyer,
            'created_by' => $invoice->createdBy?->full_name ?? ($invoice->created_by_user_id ? null : 'Sistema'),
            'charges' => $invoice->charges
                ->where('status', MembershipCharge::STATUS_APPROVED)
                ->map(fn (MembershipCharge $charge) => $this->charge($charge))
                ->values(),
            'notes' => $invoice->creditNotes->map(fn (MembershipCreditNote $note) => $this->note($note))->values(),
            'credit_options' => $this->invoices->creditOptions($invoice),
            'can_issue' => $invoice->fiscalDocument === null && $this->platformEmits(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function charge(MembershipCharge $charge): array
    {
        return [
            'id' => $charge->id,
            'reference' => $charge->reference,
            'invoice_id' => $charge->membership_invoice_id,
            'concept' => $charge->concept,
            'amount' => (int) $charge->amount,
            'status' => $charge->status,
            'status_label' => $charge->statusLabel(),
            'method' => $charge->method,
            'method_label' => MembershipCharge::METHOD_LABELS[$charge->method] ?? $charge->method,
            'means_label' => $charge->meansLabel(),
            'external_reference' => $charge->external_reference,
            'note' => $charge->note,
            'failure_reason' => $charge->failure_reason,
            'has_receipt' => $charge->receipt_path !== null,
            'charged_at' => $charge->charged_at?->toIso8601String(),
            'paid_at' => $charge->paid_at?->toIso8601String(),
            'created_by' => $charge->createdBy?->full_name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function note(MembershipCreditNote $note): array
    {
        $document = $note->relationLoaded('fiscalDocument') ? $note->fiscalDocument : $note->fiscalDocument()->first();

        return [
            'id' => $note->id,
            'number' => $note->number,
            'invoice_id' => $note->membership_invoice_id,
            'mode' => $note->mode,
            'mode_label' => $note->modeLabel(),
            'reason' => $note->reason,
            'unused_days' => $note->unused_days,
            'period_days' => $note->period_days,
            'amount' => (int) $note->amount,
            'applied_to_balance' => (int) $note->applied_to_balance,
            'refund_amount' => (int) $note->refund_amount,
            'refunded_amount' => (int) $note->refunded_amount,
            'refund_pending' => $note->refundPending(),
            'refund_means_label' => $note->refundMeansLabel(),
            'refund_reference' => $note->refund_reference,
            'refund_note' => $note->refund_note,
            'refunded_at' => $note->refunded_at?->toIso8601String(),
            'refunded_by' => $note->refundedBy?->full_name,
            'has_refund_receipt' => $note->refund_receipt_path !== null,
            'cancels_membership' => (bool) $note->cancels_membership,
            'issued_at' => $note->issued_at?->toIso8601String(),
            'created_by' => $note->createdBy?->full_name,
            'document' => $document ? $this->document($document) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function document(FiscalDocument $document): array
    {
        return [
            'id' => $document->id,
            'full_number' => $document->full_number,
            'status' => $document->status,
            'status_label' => $document->statusLabel(),
            'type_label' => FiscalDocument::TYPE_SHORT_LABELS[$document->document_type] ?? $document->document_type,
            'cufe' => $document->cufe,
            'has_pdf' => $document->pdf_path !== null,
            'last_error' => $document->last_error,
        ];
    }

    /**
     * Lo que necesitan «Generar cobro», «Registrar pago» y el retiro para una empresa: sus precios
     * por plan y ciclo, la factura que tiene por pagar y lo que le falta para facturarle.
     *
     * @return array<string, mixed>
     */
    public function companyContext(Company $company): array
    {
        $company->loadMissing(['plan', 'cycle', 'nextPlan', 'nextCycle']);
        $plans = MembershipPlan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $cycles = BillingCycle::query()->where('is_active', true)->orderBy('months')->get();
        $prices = [];

        foreach ($plans as $plan) {
            foreach ($cycles as $cycle) {
                $prices[$plan->id.':'.$cycle->id] = MembershipPricing::priceFor($plan, $cycle, $company);
            }
        }

        $open = $this->invoices->openInvoice($company);

        return [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'plans' => $plans->map(fn (MembershipPlan $plan) => ['value' => (string) $plan->id, 'label' => $plan->name])->values(),
            'cycles' => $cycles->map(fn (BillingCycle $cycle) => ['value' => (string) $cycle->id, 'label' => $cycle->name])->values(),
            'prices' => $prices,
            'default_plan_id' => (string) ($company->nextPlan?->id ?? $company->plan?->id ?? $plans->first()?->id ?? ''),
            'default_cycle_id' => (string) ($company->nextCycle?->id ?? $company->cycle?->id ?? $cycles->first()?->id ?? ''),
            'open_invoice' => $open ? ['id' => $open->id, 'number' => $open->number, 'balance' => $open->balance(), 'concept' => $open->concept] : null,
            'billing_missing' => $this->billing->missing($company),
            'platform_emits' => $this->platformEmits(),
        ];
    }

    /**
     * Los datos de facturacion de la empresa para el formulario.
     *
     * @return array<string, mixed>
     */
    public function billingData(Company $company): array
    {
        return [
            'values' => $this->billing->data($company),
            'is_custom' => $this->billing->isCustom($company),
            'missing' => $this->billing->missing($company),
        ];
    }

    /**
     * Las listas fijas de los formularios.
     *
     * @return array<string, mixed>
     */
    public function formOptions(): array
    {
        return [
            // Las llaves numericas ('10', '47') llegan como enteros: se vuelven texto.
            'means' => collect(DianCatalog::PAYMENT_MEANS)->map(fn (string $label, int|string $code) => ['value' => (string) $code, 'label' => $label])->values(),
            'modes' => collect(MembershipCreditNote::MODE_LABELS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'statuses' => collect(MembershipInvoice::STATUS_LABELS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'vat_rate' => $this->invoices->vatRate(),
            // Las listas del formulario de datos de facturacion (`InvoiceDataForm`).
            'buyer' => [
                'document_types' => Customer::documentTypeOptions(),
                ...Arr::only(DianCatalog::forScreens(), ['person_types', 'responsibilities']),
            ],
        ];
    }

    /**
     * Las facturas de una empresa, la mas nueva primero.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function companyInvoices(Company $company, int $limit = 50): Collection
    {
        return MembershipInvoice::query()
            ->where('company_id', $company->id)
            ->with(['fiscalDocument', 'creditNotes.fiscalDocument'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (MembershipInvoice $invoice) => $this->invoiceRow($invoice));
    }

    public function platformEmits(): bool
    {
        $issuerId = PlatformIssuer::existingId();

        return $issuerId !== null && $this->activation->emits($issuerId);
    }
}
