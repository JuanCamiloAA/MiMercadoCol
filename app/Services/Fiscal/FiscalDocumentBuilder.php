<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Fiscal\VatTreatment;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DaneMunicipality;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalMapping;
use App\Models\FiscalProviderAccount;
use App\Models\MembershipCharge;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Service;
use App\Models\Store;
use App\Services\Catalog\ProductNormalizer;
use App\Services\Membership\CompanyBillingData;
use App\Services\SettingsService;

/**
 * Arma la foto del documento: emisor, adquirente, caja, lineas, impuestos, totales y pagos. Nunca
 * lanza una excepcion que tumbe la venta: lo que falte va en `problems` y el documento nace
 * rechazado con eso, para corregirlo desde la bandeja.
 */
class FiscalDocumentBuilder
{
    public const TOTALS_MISMATCH = 'Los totales no cuadran con la venta.';

    public function __construct(
        protected FiscalActivation $activation,
        protected SettingsService $settings,
        protected ProductNormalizer $normalizer,
    ) {}

    /**
     * El documento de una venta (positiva) o de una devolucion (venta en negativo).
     *
     * @param  array{type: string, buyer: array<string, mixed>, buyer_missing: list<string>, requested: bool}  $decision
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    public function fromSale(Sale $sale, array $decision, FiscalProviderAccount $account, ?FiscalDocument $corrects = null): array
    {
        $sale->loadMissing(['items.product' => fn ($q) => $q->withTrashed(), 'items.service', 'payments.paymentMethod', 'store', 'session.register', 'user', 'seller']);
        $negative = (int) $sale->total < 0;
        $problems = [];

        $lines = $this->lines($sale, $negative);
        $totals = FiscalTotals::summarize($lines, $negative ? 0 : (int) $sale->rounding_total);

        if ($totals['subtotal'] !== abs((int) $sale->subtotal)
            || $totals['tax_total'] !== abs((int) $sale->tax_total)
            || $totals['total'] !== abs((int) $sale->total)) {
            $problems[] = self::TOTALS_MISMATCH;
        }

        [$issuer, $issuerMissing] = $this->issuer((int) $sale->company_id, $sale->store, $account);

        if ($issuerMissing !== []) {
            $problems[] = 'A los datos fiscales de la empresa les falta: '.implode(', ', $issuerMissing).'. Complétalos en Facturación electrónica › Configuración › Empresa.';
        }

        if ($decision['buyer_missing'] !== []) {
            $problems[] = 'Al adquirente le falta: '.implode(', ', array_map('mb_strtolower', $decision['buyer_missing'])).'. Complétalo en la ficha del cliente.';
        }

        [$payments, $paymentsMissing] = $this->payments($sale, $account);

        if ($paymentsMissing !== [] && ! in_array($decision['type'], [FiscalDocument::TYPE_CREDIT_NOTE, FiscalDocument::TYPE_POS_ADJUSTMENT], true)) {
            $problems[] = 'Sin medio de pago DIAN: '.implode(', ', $paymentsMissing).'. Asígnalo en Medios de pago.';
        }

        $credit = $sale->payments->contains(fn (SalePayment $payment) => $payment->method === SalePayment::METHOD_CREDIT) || (int) $sale->due_total > 0;

        return [
            'attributes' => [
                'company_id' => $sale->company_id,
                'store_id' => $sale->store_id,
                'register_id' => $sale->session?->register_id,
                'sale_id' => $sale->id,
                'corrects_document_id' => $corrects?->id,
                'provider_account_id' => $account->id,
                'provider' => $account->provider,
                'environment' => $account->environment,
                'document_type' => $decision['type'],
                'is_test' => $account->isTesting(),
                'invoice_requested' => $decision['requested'],
                'issued_at' => now(),
                'payment_form' => $credit ? FiscalDocument::PAYMENT_FORM_CREDIT : FiscalDocument::PAYMENT_FORM_CASH,
                'due_date' => $credit ? $sale->due_date : null,
                'currency' => 'COP',
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'tax_total' => $totals['tax_total'],
                'rounding_total' => $totals['rounding_total'],
                'total' => $totals['total'],
                'taxes' => $totals['taxes'],
                'payments' => $payments,
                'issuer' => $issuer,
                'buyer' => $decision['buyer'],
                'pos' => $this->pos($sale),
                'reference' => $corrects ? $this->reference($corrects) : null,
                'meta' => [
                    'sale_number' => $sale->number,
                    'channel' => $sale->channel,
                ],
            ],
            'lines' => $lines,
            'problems' => $problems,
        ];
    }

    /**
     * La factura de una membresia, emitida por la plataforma a nombre de la empresa. Una sola linea:
     * el periodo, con el IVA incluido en el total. Si ya estaba pagada al facturarse sale de
     * contado con los medios de sus pagos; si no, a credito con su vencimiento.
     *
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    public function fromMembershipInvoice(MembershipInvoice $invoice, FiscalProviderAccount $account): array
    {
        $invoice->loadMissing(['charges']);
        $lines = [$this->membershipLine(1, $invoice->concept.$this->periodLabel($invoice), (int) $invoice->total, (float) $invoice->tax_rate)];
        $totals = FiscalTotals::summarize($lines, 0);
        $problems = $this->membershipProblems($account, $invoice->buyer ?? []);

        if ($totals['subtotal'] !== (int) $invoice->subtotal || $totals['tax_total'] !== (int) $invoice->tax_total || $totals['total'] !== (int) $invoice->total) {
            $problems[] = self::TOTALS_MISMATCH;
        }

        $approved = $invoice->charges->where('status', MembershipCharge::STATUS_APPROVED)->values();
        $paid = (int) $approved->sum('amount') >= (int) $invoice->total;
        $payments = $paid
            ? $approved->map(fn (MembershipCharge $charge) => [
                'means' => $charge->payment_means ?: 'ZZZ',
                'name' => $charge->meansLabel() ?? (MembershipCharge::METHOD_LABELS[$charge->method] ?? $charge->method),
                'kind' => $charge->method,
                'amount' => (int) $charge->amount,
                'payment_method_id' => null,
            ])->values()->all()
            : [['means' => 'ZZZ', 'name' => 'Crédito', 'kind' => 'credit', 'amount' => (int) $invoice->total, 'payment_method_id' => null]];

        return [
            'attributes' => [
                ...$this->membershipAttributes($account, $totals),
                'membership_invoice_id' => $invoice->id,
                'document_type' => FiscalDocument::TYPE_INVOICE,
                'payment_form' => $paid ? FiscalDocument::PAYMENT_FORM_CASH : FiscalDocument::PAYMENT_FORM_CREDIT,
                'due_date' => $paid ? null : ($invoice->due_at ?? now())->copy()->setTimezone('America/Bogota')->toDateString(),
                'payments' => $payments,
                'buyer' => $invoice->buyer ?? [],
                'meta' => ['membership_invoice' => $invoice->number, 'client_company_id' => $invoice->company_id],
            ],
            'lines' => $lines,
            'problems' => $problems,
        ];
    }

    /**
     * La nota credito de una factura de membresia: una linea por el valor de la nota, referida a
     * la factura electronica que corrige.
     *
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    public function fromMembershipCreditNote(MembershipCreditNote $note, FiscalDocument $source, FiscalProviderAccount $account): array
    {
        $note->loadMissing('invoice');
        $invoice = $note->invoice;
        $description = 'Nota crédito de la factura '.$invoice->number.' · '.$note->modeLabel();
        $lines = [$this->membershipLine(1, $description, (int) $note->amount, (float) $invoice->tax_rate)];
        $totals = FiscalTotals::summarize($lines, 0);
        $problems = [];

        if ($totals['subtotal'] !== (int) $note->subtotal || $totals['tax_total'] !== (int) $note->tax_total || $totals['total'] !== (int) $note->amount) {
            $problems[] = self::TOTALS_MISMATCH;
        }

        return [
            'attributes' => [
                ...$this->membershipAttributes($account, $totals),
                'membership_invoice_id' => $invoice->id,
                'membership_credit_note_id' => $note->id,
                'corrects_document_id' => $source->id,
                'document_type' => FiscalDocument::TYPE_CREDIT_NOTE,
                'correction_concept' => match ($note->mode) {
                    MembershipCreditNote::MODE_FULL => (int) $note->amount >= (int) $source->total ? DianCatalog::CORRECTION_CANCEL : DianCatalog::CORRECTION_DISCOUNT,
                    MembershipCreditNote::MODE_PRORATED => DianCatalog::CORRECTION_RETURN,
                    default => DianCatalog::CORRECTION_DISCOUNT,
                },
                'correction_reason' => mb_substr($note->reason, 0, 255),
                'payment_form' => $source->payment_form,
                'due_date' => $source->due_date,
                'payments' => $source->payments ?? [],
                // La nota sigue a la factura: mismo emisor y mismo adquirente.
                'issuer' => $source->issuer ?? [],
                'buyer' => $source->buyer ?? [],
                'reference' => $this->reference($source),
                'meta' => ['membership_invoice' => $invoice->number, 'membership_credit_note' => $note->number, 'client_company_id' => $note->company_id],
            ],
            'lines' => $lines,
            'problems' => $problems,
        ];
    }

    /**
     * @param  array{subtotal: int, discount_total: int, tax_total: int, rounding_total: int, total: int, taxes: list<array<string, mixed>>}  $totals
     * @return array<string, mixed>
     */
    protected function membershipAttributes(FiscalProviderAccount $account, array $totals): array
    {
        [$issuer] = $this->issuer((int) $account->company_id, null, $account);

        return [
            'company_id' => $account->company_id,
            'store_id' => null,
            'register_id' => null,
            'sale_id' => null,
            'provider_account_id' => $account->id,
            'provider' => $account->provider,
            'environment' => $account->environment,
            'is_test' => $account->isTesting(),
            'invoice_requested' => true,
            'issued_at' => now(),
            'currency' => 'COP',
            'subtotal' => $totals['subtotal'],
            'discount_total' => $totals['discount_total'],
            'tax_total' => $totals['tax_total'],
            'rounding_total' => 0,
            'total' => $totals['total'],
            'taxes' => $totals['taxes'],
            'issuer' => $issuer,
            'pos' => null,
            'reference' => null,
        ];
    }

    /**
     * Lo que impide emitir: datos del emisor de la plataforma o de facturacion de la empresa.
     *
     * @param  array<string, mixed>  $buyer
     * @return list<string>
     */
    public function membershipProblems(FiscalProviderAccount $account, array $buyer): array
    {
        $problems = [];
        [, $issuerMissing] = $this->issuer((int) $account->company_id, null, $account);

        if ($issuerMissing !== []) {
            $problems[] = 'A los datos fiscales de la plataforma les falta: '.implode(', ', $issuerMissing).'. Complétalos en Plataforma › Facturación electrónica › Configuración.';
        }

        $missing = app(FiscalBuyerRules::class)->missingKeysFrom($this->dataFromSnapshot($buyer));

        if ($missing !== []) {
            $problems[] = 'A los datos de facturación de la empresa les falta: '.implode(', ', array_map(fn ($key) => mb_strtolower(FiscalBuyerRules::LABELS[$key]), $missing)).'. Complétalos en Empresas › Cobros y facturas.';
        }

        return $problems;
    }

    /**
     * @return array<string, mixed>
     */
    protected function membershipLine(int $number, string $description, int $total, float $taxRate): array
    {
        return [
            'line_number' => $number,
            'sale_item_id' => null,
            'product_id' => null,
            'service_id' => null,
            'code' => 'MEMBRESIA',
            'code_scheme' => FiscalDocument::SCHEME_INTERNAL,
            'description' => mb_substr($description, 0, 255),
            'unit_code' => DianCatalog::UNIT_DEFAULT,
            ...FiscalTotals::saleLine(1, $total, $taxRate, $total, $this->treatmentFor($taxRate, $taxRate > 0 ? VatTreatment::TAXED : null)),
        ];
    }

    protected function periodLabel(MembershipInvoice $invoice): string
    {
        if (! $invoice->period_starts_at || ! $invoice->period_ends_at) {
            return '';
        }

        $format = fn ($date) => $date->copy()->setTimezone('America/Bogota')->format('d/m/Y');

        return ' ('.$format($invoice->period_starts_at).' – '.$format($invoice->period_ends_at->copy()->subDay()).')';
    }

    /**
     * Las lineas con valor de la venta. Un articulo de $0 de un servicio cerrado no entra: es
     * consumo, no venta.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(Sale $sale, bool $negative): array
    {
        $lines = [];
        $number = 0;
        $deliveryCode = (string) ($this->settings->get((int) $sale->company_id, 'einvoicing.delivery_code') ?: 'DOMICILIO');

        foreach ($sale->items->sortBy('id') as $item) {
            /** @var SaleItem $item */
            if ((int) $item->line_total === 0) {
                continue;
            }

            $product = $item->product;
            $service = $item->service_id ? $item->service : null;
            $treatment = $this->treatmentFor((float) $item->tax_rate, $product?->vat_treatment ?? $service?->vat_treatment);

            $amounts = $negative
                ? FiscalTotals::refundLine((float) $item->quantity, (float) $item->tax_rate, (int) $item->line_total, $treatment)
                : FiscalTotals::saleLine((float) $item->quantity, (int) $item->unit_price, (float) $item->tax_rate, (int) $item->line_total, $treatment);

            [$code, $scheme] = $this->codeFor($product, $service?->code, $deliveryCode);

            $lines[] = [
                'line_number' => ++$number,
                'sale_item_id' => $item->id,
                'product_id' => $product?->id,
                'service_id' => $service?->id,
                'code' => $code,
                'code_scheme' => $scheme,
                'description' => mb_substr((string) $item->description, 0, 255),
                'unit_code' => $product ? DianCatalog::unitCode($product->unit) : DianCatalog::UNIT_DEFAULT,
                ...$amounts,
            ];
        }

        return $lines;
    }

    /** Con tarifa, siempre gravado; al 0 %, lo que diga el articulo (una linea suelta, exenta). */
    public function treatmentFor(float $rate, ?string $treatment): string
    {
        return VatTreatment::normalize($rate, $treatment);
    }

    /**
     * El codigo de la linea: GTIN valido, si no el SKU; un servicio, su codigo; la linea sin
     * articulo (el domicilio), el codigo de Ajustes.
     *
     * @return array{0: string, 1: string}
     */
    public function codeFor(?Product $product, ?string $serviceCode, string $deliveryCode): array
    {
        if ($product) {
            $gtin = $this->normalizer->ean($product->barcode);

            if ($gtin !== null) {
                return [$gtin, FiscalDocument::SCHEME_GTIN];
            }

            return [(string) ($product->sku ?: 'ART-'.$product->id), FiscalDocument::SCHEME_INTERNAL];
        }

        if ($serviceCode !== null && $serviceCode !== '') {
            return [$serviceCode, FiscalDocument::SCHEME_INTERNAL];
        }

        return [$deliveryCode, FiscalDocument::SCHEME_INTERNAL];
    }

    /**
     * El emisor y lo que le falta.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function issuer(int $companyId, ?Store $store, FiscalProviderAccount $account): array
    {
        $profile = $this->activation->profileFor($companyId);
        $company = Company::withIssuer()->find($companyId);
        $connector = $this->activation->connector($account);

        if (! $profile || ! $company) {
            return [[], ['todos los datos']];
        }

        $missing = $this->activation->issuerMissing($profile);
        $municipality = $profile->municipality_code ? DaneMunicipality::query()->find($profile->municipality_code) : null;
        $storeMunicipality = $store?->municipality_code ? DaneMunicipality::query()->find($store->municipality_code) : null;
        $software = $connector?->softwareInfo($account) ?? ['name' => $account->provider, 'nit' => null];

        return [[
            'id_type' => 'NIT',
            'id_type_dian' => DianCatalog::ID_TYPES['NIT'],
            'tax_number' => $profile->tax_number,
            'check_digit' => $profile->check_digit,
            'person_type' => $profile->person_type,
            'person_type_dian' => DianCatalog::PERSON_TYPES[$profile->person_type] ?? null,
            'legal_name' => $company->legal_name ?: $company->name,
            'trade_name' => $company->name,
            'vat_responsible' => $profile->vat_responsible,
            'responsibilities' => array_values((array) $profile->responsibilities),
            'economic_activity' => $profile->economic_activity,
            'commercial_registration' => $profile->commercial_registration,
            'email' => $profile->email,
            'phone' => $profile->phone,
            'address' => $profile->address,
            'municipality' => $municipality?->present(),
            'postal_code' => $profile->postal_code,
            'store' => $store ? [
                'id' => $store->id,
                'code' => $store->code,
                'name' => $store->name,
                'address' => $store->address,
                'municipality' => $storeMunicipality?->present(),
                'postal_code' => $store->postal_code,
            ] : null,
            'software' => [
                'provider' => $connector?->label() ?? $account->provider,
                'name' => $software['name'] ?? null,
                'nit' => $software['nit'] ?? null,
            ],
        ], $missing];
    }

    /**
     * La caja, el cajero y el vendedor.
     *
     * @return array<string, mixed>|null
     */
    public function pos(Sale $sale): ?array
    {
        $register = $sale->session?->register;

        return [
            'register_code' => $register?->code,
            'register_name' => $register?->name,
            'terminal_code' => $register?->terminal_code,
            'terminal_location' => $register?->terminal_location,
            'cashier' => $sale->user?->name,
            'seller' => $sale->seller?->full_name,
            'sale_number' => $sale->number,
        ];
    }

    /**
     * Los pagos, y los medios configurados que no tienen medio DIAN ni equivalencia.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    public function payments(Sale $sale, FiscalProviderAccount $account): array
    {
        $mapped = FiscalMapping::query()->withoutGlobalScopes()
            ->where('provider_account_id', $account->id)
            ->where('type', FiscalMapping::TYPE_PAYMENT_METHOD)
            ->pluck('local_key')
            ->map(fn ($key) => (string) $key)
            ->all();

        $payments = [];
        $missing = [];

        foreach ($sale->payments->sortBy('sequence') as $payment) {
            /** @var SalePayment $payment */
            $amount = abs($payment->netAmount());

            if ($amount === 0) {
                continue;
            }

            $method = $payment->paymentMethod;
            $means = $method?->dian_means_code;
            $name = $method?->name ?? $payment->methodLabel();

            if (($means === null || $means === '') && ! in_array((string) $payment->payment_method_id, $mapped, true)) {
                $missing[] = $name;
            }

            $payments[] = [
                'means' => $means ?: null,
                'name' => $name,
                'kind' => $payment->method,
                'amount' => $amount,
                'payment_method_id' => $payment->payment_method_id,
            ];
        }

        return [$payments, array_values(array_unique($missing))];
    }

    /**
     * A que documento se refiere una nota. Se vuelve a leer antes de enviarla: el CUFE del original
     * puede llegar despues de crearla.
     *
     * @return array<string, mixed>
     */
    public function reference(FiscalDocument $original): array
    {
        return [
            'document_id' => $original->id,
            'uuid' => $original->uuid,
            'document_type' => $original->document_type,
            'full_number' => $original->full_number,
            'cufe' => $original->cufe,
            'issued_at' => $original->issued_at?->copy()->setTimezone('America/Bogota')->format('Y-m-d\TH:i:sP'),
        ];
    }

    /**
     * Las lineas de un documento, para la nota de anulacion: se copian del documento, no de la venta.
     *
     * @return list<array<string, mixed>>
     */
    public function copyLines(FiscalDocument $document): array
    {
        return $document->lines->map(fn (FiscalDocumentLine $line) => [
            'line_number' => $line->line_number,
            'sale_item_id' => $line->sale_item_id,
            'product_id' => $line->product_id,
            'service_id' => $line->service_id,
            'code' => $line->code,
            'code_scheme' => $line->code_scheme,
            'description' => $line->description,
            'unit_code' => $line->unit_code,
            'quantity' => (float) $line->quantity,
            'unit_price' => (int) $line->unit_price,
            'unit_price_base' => (float) $line->unit_price_base,
            'gross_total' => (int) $line->gross_total,
            'discount' => (int) $line->discount,
            'line_total' => (int) $line->line_total,
            'discount_base' => (int) $line->discount_base,
            'base' => (int) $line->base,
            'tax_total' => (int) $line->tax_total,
            'tax_rate' => (float) $line->tax_rate,
            'vat_treatment' => $line->vat_treatment,
            'taxes' => $line->taxes ?? [],
        ])->values()->all();
    }

    /**
     * «Corregir y reenviar»: rehace emisor, adquirente, codigos y medios de pago sin tocar la plata.
     *
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    public function refresh(FiscalDocument $document, FiscalDocumentPolicy $policy, FiscalBuyerRules $buyers): array
    {
        $document->loadMissing(['lines', 'sale.payments.paymentMethod', 'sale.store', 'account']);
        $account = $document->account;
        $problems = [];

        [$issuer, $issuerMissing] = $this->issuer((int) $document->company_id, $document->store, $account);

        if ($issuerMissing !== []) {
            $problems[] = 'A los datos fiscales de la empresa les falta: '.implode(', ', $issuerMissing).'. Complétalos en Facturación electrónica › Configuración › Empresa.';
        }

        // El adquirente se vuelve a leer de la ficha del cliente; la foto de un pedido no cambia.
        $buyer = $document->buyer ?? FiscalBuyerRules::finalConsumer();
        $customerId = $buyer['customer_id'] ?? null;
        $clientCompany = $document->membership_invoice_id && ! $document->isNote()
            ? Company::query()->find($buyer['company_id'] ?? $document->membershipInvoice?->company_id)
            : null;

        if ($clientCompany) {
            // Factura de membresia: el adquirente se vuelve a leer de los datos de facturacion de la empresa.
            $billing = app(CompanyBillingData::class);
            $buyer = $billing->snapshot($clientCompany);
            $missing = $billing->missing($clientCompany);

            if ($missing !== []) {
                $problems[] = 'A los datos de facturación de la empresa les falta: '.implode(', ', array_map('mb_strtolower', $missing)).'. Complétalos en Empresas › Cobros y facturas.';
            }
        } elseif ($customerId && ! $document->isNote()) {
            $customer = Customer::query()->withoutGlobalScopes()->find($customerId);
            $fresh = $policy->fromCustomer($customer);
            $buyer = $fresh['buyer'];

            if ($fresh['missing'] !== []) {
                $problems[] = 'Al adquirente le falta: '.implode(', ', array_map('mb_strtolower', $fresh['missing'])).'. Complétalo en la ficha del cliente.';
            }
        } elseif (! $document->isNote() && ! ($buyer['final_consumer'] ?? false)) {
            $missing = $buyers->missingKeysFrom($this->dataFromSnapshot($buyer));

            if ($missing !== []) {
                $problems[] = 'Al adquirente le falta: '.implode(', ', array_map(fn ($key) => mb_strtolower(FiscalBuyerRules::LABELS[$key]), $missing)).'.';
            }
        }

        $payments = $document->payments ?? [];

        if ($document->sale && ! $document->is_test) {
            [$payments, $paymentsMissing] = $this->payments($document->sale, $account);

            if ($paymentsMissing !== [] && ! $document->isNote()) {
                $problems[] = 'Sin medio de pago DIAN: '.implode(', ', $paymentsMissing).'. Asígnalo en Medios de pago.';
            }
        }

        $deliveryCode = (string) ($this->settings->get((int) $document->company_id, 'einvoicing.delivery_code') ?: 'DOMICILIO');
        $lines = $this->copyLines($document);

        foreach ($lines as $index => $line) {
            $product = $line['product_id'] ? Product::query()->withoutGlobalScopes()->withTrashed()->find($line['product_id']) : null;
            $serviceCode = $line['service_id'] ? Service::query()->withoutGlobalScopes()->withTrashed()->whereKey($line['service_id'])->value('code') : null;

            if ($product || $serviceCode || (! $line['product_id'] && ! $line['service_id'])) {
                [$code, $scheme] = $this->codeFor($product, $serviceCode, $deliveryCode);
                $lines[$index]['code'] = $code;
                $lines[$index]['code_scheme'] = $scheme;
            }

            if ($product) {
                $lines[$index]['unit_code'] = DianCatalog::unitCode($product->unit);
            }
        }

        if ($document->corrects_document_id && $document->corrects) {
            $reference = $this->reference($document->corrects);
        }

        // Los totales que no cuadraban siguen sin cuadrar: no se arreglan rehaciendo la foto.
        if (str_starts_with((string) $document->last_error, self::TOTALS_MISMATCH)) {
            $problems[] = self::TOTALS_MISMATCH;
        }

        return [
            'attributes' => array_filter([
                'issuer' => $issuer,
                'buyer' => $buyer,
                'payments' => $payments,
                'reference' => $reference ?? null,
            ], fn ($value) => $value !== null),
            'lines' => $lines,
            'problems' => $problems,
        ];
    }

    /**
     * La foto del adquirente con las claves de `FiscalBuyerRules`, para volver a revisarla.
     *
     * @param  array<string, mixed>  $buyer
     * @return array<string, mixed>
     */
    public function dataFromSnapshot(array $buyer): array
    {
        return [
            'document_type' => $buyer['id_type'] ?? null,
            'document_number' => $buyer['id_number'] ?? null,
            'check_digit' => $buyer['check_digit'] ?? null,
            'person_type' => $buyer['person_type'] ?? null,
            'name' => $buyer['name'] ?? null,
            'first_names' => $buyer['first_names'] ?? null,
            'last_names' => $buyer['last_names'] ?? null,
            'email' => $buyer['email'] ?? null,
            'phone' => $buyer['phone'] ?? null,
            'address' => $buyer['address'] ?? null,
            'municipality_code' => $buyer['municipality']['code'] ?? null,
            'postal_code' => $buyer['postal_code'] ?? null,
            'vat_responsible' => $buyer['vat_responsible'] ?? null,
            'responsibilities' => $buyer['responsibilities'] ?? null,
        ];
    }

    /**
     * Una venta de muestra para las pruebas cuando la empresa todavia no vende: un articulo de
     * $11.900 con IVA del 19 %.
     *
     * @return list<array<string, mixed>>
     */
    public function sampleLines(): array
    {
        return [[
            'line_number' => 1,
            'sale_item_id' => null,
            'product_id' => null,
            'service_id' => null,
            'code' => 'PRUEBA-1',
            'code_scheme' => FiscalDocument::SCHEME_INTERNAL,
            'description' => 'Artículo de prueba',
            'unit_code' => DianCatalog::UNIT_DEFAULT,
            ...FiscalTotals::saleLine(1, 11900, 19, 11900, VatTreatment::TAXED),
        ]];
    }
}
