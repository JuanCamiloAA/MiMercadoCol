<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FiscalProvider;
use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Models\FiscalAttempt;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Services\ReceiptService;

/**
 * Lo que viaja al navegador de cuentas, rangos y documentos. Las llaves secretas solo enmascaradas;
 * el token del webhook solo dentro de su URL.
 */
class FiscalPresenter
{
    public function __construct(
        protected FiscalProviderRegistry $providers,
        protected FiscalActivation $activation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function account(FiscalProviderAccount $account): array
    {
        $connector = $this->activation->connector($account);

        return [
            'id' => $account->id,
            'provider' => $account->provider,
            'provider_label' => $connector?->label() ?? $account->provider,
            'environment' => $account->environment,
            'environment_label' => $account->environmentLabel(),
            'label' => $account->label,
            'public_fields' => (object) ($account->public_fields ?? []),
            'secret_fields' => (object) $account->maskedSecrets(),
            'webhook_url' => $account->webhookUrl(),
            'webhook_instructions' => $connector?->webhookInstructions(),
            'capabilities' => $connector ? $connector->capabilitiesFor($account) : [],
            'is_current' => (bool) $account->is_current,
            'provider_enabled' => $this->providers->isEnabled($account->provider),
            'verified_at' => $account->verified_at?->toIso8601String(),
            'last_error' => $account->last_error,
            'documents_count' => (int) ($account->documents_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function range(FiscalNumberingRange $range): array
    {
        $last = $range->lastUsed();

        return [
            'id' => $range->id,
            'environment' => $range->environment,
            'environment_label' => FiscalProviderAccount::ENVIRONMENT_LABELS[$range->environment] ?? $range->environment,
            'document_type' => $range->document_type,
            'type_label' => FiscalDocument::TYPE_SHORT_LABELS[$range->document_type] ?? $range->document_type,
            'store_id' => $range->store_id,
            'register_id' => $range->register_id,
            'reach_label' => $range->reachLabel(),
            'resolution_number' => $range->resolution_number,
            'resolution_date' => $range->resolution_date?->toDateString(),
            'prefix' => $range->prefix,
            'from_number' => $range->from_number,
            'to_number' => $range->to_number,
            'last_used' => $last,
            'used' => $range->used(),
            'remaining' => $range->remaining(),
            'valid_from' => $range->valid_from?->toDateString(),
            'valid_to' => $range->valid_to?->toDateString(),
            'has_technical_key' => $range->technical_key !== null && $range->technical_key !== '',
            'provider_reference' => $range->provider_reference,
            'is_active' => $range->is_active,
            'is_valid' => $range->isValidOn(now()),
            'running_low' => $range->isRunningLow(),
            'expires_soon' => $range->expiresSoon(),
            'has_documents' => $last !== null,
        ];
    }

    /**
     * La fila de la bandeja.
     *
     * @return array<string, mixed>
     */
    public function row(FiscalDocument $document): array
    {
        return [
            ...$document->summary(),
            'number_or_pending' => $document->full_number ?? 'Sin número',
            'sale' => $document->sale ? ['id' => $document->sale->id, 'number' => $document->sale->number] : null,
            // Los documentos del emisor de la plataforma respaldan una factura de membresia, no una venta.
            'membership_invoice' => $document->membership_invoice_id && $document->membershipInvoice
                ? ['id' => $document->membershipInvoice->id, 'number' => $document->membershipInvoice->number]
                : null,
            'buyer_name' => $document->isFinalConsumer() ? 'Consumidor final' : ($document->buyer['name'] ?? '—'),
            'store_name' => $document->store?->name,
            'total' => (int) $document->total,
            'attempts' => (int) $document->attempts,
            'next_attempt_at' => $document->next_attempt_at?->toIso8601String(),
            'is_note' => $document->isNote(),
        ];
    }

    /**
     * El detalle.
     *
     * @return array<string, mixed>
     */
    public function detail(FiscalDocument $document): array
    {
        $document->loadMissing(['lines', 'attemptsLog.user', 'corrects', 'corrections', 'range', 'account', 'sale', 'store', 'register']);
        $issuer = $document->issuer ?? [];

        return [
            ...$this->row($document),
            'revision' => (int) $document->revision,
            'provider' => $document->provider,
            'provider_label' => $document->account ? ($this->activation->connector($document->account)?->label() ?? $document->provider) : $document->provider,
            'environment_label' => FiscalProviderAccount::ENVIRONMENT_LABELS[$document->environment] ?? $document->environment,
            'invoice_requested' => (bool) $document->invoice_requested,
            'correction_concept' => $document->correction_concept,
            'correction_label' => $this->correctionLabel($document),
            'correction_reason' => $document->correction_reason,
            'payment_form_label' => DianCatalog::PAYMENT_FORM_LABELS[$document->payment_form] ?? $document->payment_form,
            'due_date' => $document->due_date?->toDateString(),
            'subtotal' => (int) $document->subtotal,
            'discount_total' => (int) $document->discount_total,
            'tax_total' => (int) $document->tax_total,
            'rounding_total' => (int) $document->rounding_total,
            'taxes' => array_map(fn (array $tax) => [
                'label' => ($tax['code'] ?? '') === DianCatalog::TAX_VAT ? 'IVA '.($tax['rate'] ?? 0).' %' : (DianCatalog::TAXES[$tax['code'] ?? ''] ?? ($tax['code'] ?? '')),
                'base' => (int) ($tax['base'] ?? 0),
                'amount' => (int) ($tax['amount'] ?? 0),
            ], $document->taxes ?? []),
            'payments' => array_map(fn (array $payment) => [
                'name' => $payment['name'] ?? '',
                'means' => $payment['means'] ?? null,
                'means_label' => isset($payment['means']) ? (DianCatalog::PAYMENT_MEANS[$payment['means']] ?? $payment['means']) : null,
                'amount' => (int) ($payment['amount'] ?? 0),
            ], $document->payments ?? []),
            'issuer' => [
                'name' => $issuer['legal_name'] ?? null,
                'tax_number' => isset($issuer['tax_number']) ? $issuer['tax_number'].(isset($issuer['check_digit']) ? '-'.$issuer['check_digit'] : '') : null,
                'address' => $issuer['address'] ?? null,
                'municipality' => $issuer['municipality']['label'] ?? null,
                'software' => $issuer['software']['name'] ?? null,
            ],
            'buyer' => $this->buyer($document),
            'pos' => $document->pos,
            'lines' => $document->lines->map(fn (FiscalDocumentLine $line) => [
                'line' => $line->line_number,
                'code' => $line->code,
                'code_scheme' => $line->code_scheme,
                'description' => $line->description,
                'unit_code' => $line->unit_code,
                'quantity' => (float) $line->quantity,
                'unit_price' => (int) $line->unit_price,
                'discount' => (int) $line->discount,
                'line_total' => (int) $line->line_total,
                'tax_label' => match ($line->vat_treatment) {
                    FiscalDocumentLine::VAT_EXCLUDED => 'Excluido',
                    FiscalDocumentLine::VAT_EXEMPT => 'Exento',
                    default => 'IVA '.FiscalTotals::rate((float) $line->tax_rate).' %',
                },
            ])->values(),
            'range' => $document->range ? [
                'resolution_number' => $document->range->resolution_number,
                'prefix' => $document->range->prefix,
            ] : null,
            'corrects' => $document->corrects ? $document->corrects->summary() : null,
            'corrections' => $document->corrections->map(fn (FiscalDocument $note) => $note->summary())->values(),
            'messages' => array_values(array_filter((array) ($document->provider_messages ?? []), fn ($message) => is_string($message))),
            'qr_payload' => $document->isAccepted() ? $document->qr_payload : null,
            'qr_image' => $document->isAccepted() && $document->qr_payload ? app(ReceiptService::class)->codeDataUri('qr', (string) $document->qr_payload) : null,
            'emailed_at' => $document->emailed_at?->toIso8601String(),
            'can_email' => ! $document->is_test && ! $document->isFinalConsumer() && filter_var($document->buyer['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false,
            'attempts_log' => $document->attemptsLog->map(fn (FiscalAttempt $attempt) => [
                'id' => $attempt->id,
                'action' => $attempt->action,
                'action_label' => FiscalAttempt::ACTION_LABELS[$attempt->action] ?? $attempt->action,
                'outcome' => $attempt->outcome,
                'outcome_label' => FiscalAttempt::OUTCOME_LABELS[$attempt->outcome] ?? $attempt->outcome,
                'http_status' => $attempt->http_status,
                'message' => $attempt->message,
                'user' => $attempt->user?->name,
                'duration_ms' => $attempt->duration_ms,
                'created_at' => $attempt->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /**
     * Lo que imprime el tiquete de una venta con documento electronico: el tiquete es su
     * representacion impresa. Mientras no este aceptado sale «en proceso» y sin QR.
     *
     * @return array<string, mixed>
     */
    public function receipt(FiscalDocument $document): array
    {
        $document->loadMissing('range');
        $accepted = $document->isAccepted();
        $range = $document->range;
        $software = $document->issuer['software'] ?? [];
        $taxes = array_map(fn (array $tax) => [
            'label' => ($tax['code'] ?? '') === DianCatalog::TAX_VAT
                ? 'IVA '.($tax['rate'] ?? 0).' %'.((float) ($tax['rate'] ?? 0) === 0.0 ? ' (exento)' : '')
                : (DianCatalog::TAXES[$tax['code'] ?? ''] ?? ($tax['code'] ?? '')),
            'base' => (int) ($tax['base'] ?? 0),
            'amount' => (int) ($tax['amount'] ?? 0),
        ], $document->taxes ?? []);
        // Lo excluido no lleva IVA y no aparece en `taxes`: es la base que no cubre ninguna tarifa.
        $excluded = (int) $document->subtotal - array_sum(array_column($taxes, 'base'));

        if ($excluded > 0) {
            $taxes[] = ['label' => 'Excluido', 'base' => $excluded, 'amount' => 0];
        }

        return [
            'title' => $document->typeLabel(),
            'number' => $document->full_number,
            'accepted' => $accepted,
            'status_label' => $document->statusLabel(),
            'test' => $document->is_test || $document->environment !== FiscalProviderAccount::ENV_PRODUCTION,
            'code_label' => $document->document_type === FiscalDocument::TYPE_INVOICE ? 'CUFE' : 'CUDE',
            'code' => $accepted ? $document->cufe : null,
            'qr' => $accepted && $document->qr_payload ? app(ReceiptService::class)->codeDataUri('qr', (string) $document->qr_payload) : null,
            'resolution' => $range ? $this->resolutionText($range) : null,
            'software' => trim(implode(' · ', array_filter([
                isset($software['provider']) ? 'Proveedor: '.$software['provider'] : null,
                isset($software['name']) && $software['name'] !== ($software['provider'] ?? null) ? 'Software: '.$software['name'] : null,
            ]))) ?: null,
            'taxes' => $taxes,
            'payment_form' => DianCatalog::PAYMENT_FORM_LABELS[$document->payment_form] ?? null,
            'payment_means' => array_values(array_unique(array_filter(array_map(
                fn (array $payment) => isset($payment['means']) ? (DianCatalog::PAYMENT_MEANS[$payment['means']] ?? null) : null,
                $document->payments ?? [],
            )))),
            'buyer' => $document->isFinalConsumer() ? null : $this->buyer($document),
        ];
    }

    /** «Resolución DIAN 18760000001 del 01/11/2026, prefijo FE, del 1 al 5000, vigente hasta 01/11/2027». */
    public function resolutionText(FiscalNumberingRange $range): string
    {
        return trim(implode(', ', array_filter([
            'Resolución DIAN '.$range->resolution_number.($range->resolution_date ? ' del '.$range->resolution_date->format('d/m/Y') : ''),
            $range->prefix ? 'prefijo '.$range->prefix : null,
            'del '.$range->from_number.' al '.$range->to_number,
            $range->valid_to ? 'vigente hasta '.$range->valid_to->format('d/m/Y') : null,
        ])));
    }

    /**
     * @return array<string, mixed>
     */
    public function buyer(FiscalDocument $document): array
    {
        $buyer = $document->buyer ?? [];

        if ($document->isFinalConsumer()) {
            return ['final_consumer' => true, 'name' => 'Consumidor final', 'document' => '222222222222'];
        }

        return [
            'final_consumer' => false,
            'name' => $buyer['name'] ?? null,
            'document' => trim(($buyer['id_type'] ?? '').' '.($buyer['id_number'] ?? '').(isset($buyer['check_digit']) && $buyer['check_digit'] !== null ? '-'.$buyer['check_digit'] : '')),
            'email' => $buyer['email'] ?? null,
            'address' => $buyer['address'] ?? null,
            'municipality' => $buyer['municipality']['name'] ?? null,
            'customer_id' => $buyer['customer_id'] ?? null,
        ];
    }

    public function correctionLabel(FiscalDocument $document): ?string
    {
        if (! $document->isNote() || ! $document->correction_concept) {
            return null;
        }

        $group = $document->document_type === FiscalDocument::TYPE_CREDIT_NOTE ? 'credit_note' : 'pos_adjustment';

        return DianCatalog::CORRECTION_CONCEPTS[$group][$document->correction_concept] ?? $document->correction_concept;
    }

    /**
     * Los datos del emisor para la pestaña «Empresa».
     *
     * @return array<string, mixed>|null
     */
    public function profile(?FiscalProfile $profile): ?array
    {
        if (! $profile) {
            return null;
        }

        return [
            'status' => $profile->status,
            'status_label' => $profile->statusLabel(),
            'person_type' => $profile->person_type,
            'tax_number' => $profile->tax_number,
            'check_digit' => $profile->check_digit,
            'vat_responsible' => $profile->vat_responsible,
            'responsibilities' => array_values((array) ($profile->responsibilities ?? [])),
            'economic_activity' => $profile->economic_activity,
            'commercial_registration' => $profile->commercial_registration,
            'municipality_code' => $profile->municipality_code,
            'municipality_label' => $profile->municipality?->label(),
            'address' => $profile->address,
            'postal_code' => $profile->postal_code,
            'email' => $profile->email,
            'phone' => $profile->phone,
            'activated_at' => $profile->activated_at?->toIso8601String(),
            'status_changed_at' => $profile->status_changed_at?->toIso8601String(),
        ];
    }

    /**
     * Capacidades en lenguaje llano.
     *
     * @return array<string, string>
     */
    public static function capabilityLabels(): array
    {
        return FiscalProvider::CAPABILITY_LABELS;
    }
}
