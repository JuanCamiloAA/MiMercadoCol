<?php

namespace App\Services\Fiscal;

use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\PlatformSettingsService;
use App\Services\SettingsService;

/**
 * Que documento sale de una venta y a nombre de quien. Es la tabla 5.2 del modulo, en un solo lugar:
 *
 * - caja sin pedir factura: POS (o factura si `einvoicing.pos_document = invoice`), consumidor final;
 * - caja con «Factura electronica»: factura al cliente;
 * - caja que llega al tope en UVT: factura, consumidor final salvo que la pida;
 * - venta a credito: factura al cliente, la cartera es suya;
 * - pedido entregado: factura, a la foto del pedido si la pidio y si no, consumidor final;
 * - nada con valor, `skip` o la previa de una pasarela: ninguno.
 *
 * Devuelve `{type, buyer, buyer_missing, requested}`; `buyer_missing` no vacio hace nacer el documento
 * rechazado con lo que falta (la venta sigue).
 */
class FiscalDocumentPolicy
{
    public function __construct(
        protected FiscalBuyerRules $buyers,
        protected SettingsService $settings,
        protected PlatformSettingsService $platform,
    ) {}

    /**
     * @param  array{requested?: bool, buyer?: array<string, mixed>|null, skip?: bool}  $context
     * @return array{type: string, buyer: array<string, mixed>, buyer_missing: list<string>, requested: bool}|null
     */
    public function forSale(Sale $sale, array $context = []): ?array
    {
        if (! empty($context['skip'])) {
            return null;
        }

        $sale->loadMissing(['items', 'payments', 'customer']);

        if (! $sale->items->contains(fn ($item) => (int) $item->line_total !== 0)) {
            return null;
        }

        $requested = (bool) ($context['requested'] ?? false);
        $buyerData = is_array($context['buyer'] ?? null) ? $context['buyer'] : null;
        $credit = $sale->payments->contains(fn (SalePayment $payment) => $payment->method === SalePayment::METHOD_CREDIT)
            || (int) $sale->due_total > 0;
        $customer = $sale->customer;

        // Pedido entregado: factura siempre; la foto del pedido si la pidio.
        if ($sale->channel === Sale::CHANNEL_ONLINE) {
            if ($requested && $buyerData !== null) {
                return $this->decision(FiscalDocument::TYPE_INVOICE, $this->fromData($buyerData), true);
            }

            if ($credit || $requested) {
                return $this->decision(FiscalDocument::TYPE_INVOICE, $this->fromCustomer($customer), $requested);
            }

            return $this->decision(FiscalDocument::TYPE_INVOICE, ['buyer' => FiscalBuyerRules::finalConsumer(), 'missing' => []], false);
        }

        if ($requested && $buyerData !== null) {
            return $this->decision(FiscalDocument::TYPE_INVOICE, $this->fromData($buyerData), true);
        }

        if ($requested || $credit) {
            return $this->decision(FiscalDocument::TYPE_INVOICE, $this->fromCustomer($customer), $requested);
        }

        if ($this->reachesThreshold($sale)) {
            return $this->decision(FiscalDocument::TYPE_INVOICE, ['buyer' => FiscalBuyerRules::finalConsumer(), 'missing' => []], false);
        }

        $type = $this->settings->get((int) $sale->company_id, 'einvoicing.pos_document') === 'invoice'
            ? FiscalDocument::TYPE_INVOICE
            : FiscalDocument::TYPE_POS;

        return $this->decision($type, ['buyer' => FiscalBuyerRules::finalConsumer(), 'missing' => []], false);
    }

    /** El tope en pesos (tope en UVT × UVT), o null si no hay tope o falta la UVT. */
    public function thresholdAmount(int $companyId): ?int
    {
        $uvts = (int) $this->settings->get($companyId, 'einvoicing.invoice_threshold_uvt');
        $uvt = (int) $this->platform->get('einvoicing.uvt_value');

        return $uvts > 0 && $uvt > 0 ? $uvts * $uvt : null;
    }

    public function reachesThreshold(Sale $sale): bool
    {
        $threshold = $this->thresholdAmount((int) $sale->company_id);

        return $threshold !== null && (int) $sale->total >= $threshold;
    }

    /**
     * @return array{buyer: array<string, mixed>, missing: list<string>}
     */
    public function fromCustomer(?Customer $customer): array
    {
        if (! $customer || $customer->isGenericConsumer()) {
            return ['buyer' => FiscalBuyerRules::finalConsumer(), 'missing' => $this->buyers->missing($customer)];
        }

        return ['buyer' => $this->buyers->snapshot($customer), 'missing' => $this->buyers->missing($customer)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{buyer: array<string, mixed>, missing: list<string>}
     */
    public function fromData(array $data): array
    {
        $missing = array_map(fn (string $key) => FiscalBuyerRules::LABELS[$key], $this->buyers->missingKeysFrom($data));

        return ['buyer' => $this->buyers->snapshotFrom($data), 'missing' => $missing];
    }

    /**
     * @param  array{buyer: array<string, mixed>, missing: list<string>}  $buyer
     * @return array{type: string, buyer: array<string, mixed>, buyer_missing: list<string>, requested: bool}
     */
    protected function decision(string $type, array $buyer, bool $requested): array
    {
        return [
            'type' => $type,
            'buyer' => $buyer['buyer'],
            'buyer_missing' => $buyer['missing'],
            'requested' => $requested,
        ];
    }
}
