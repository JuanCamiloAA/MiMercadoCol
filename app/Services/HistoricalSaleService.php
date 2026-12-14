<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Ventas que pasaron en el sistema anterior y entran por la carga masiva: el historico de ventas
 * y la cartera inicial de los clientes.
 *
 * No pasan por `SaleService::create` a proposito. Alla se aplican las promociones de hoy, se mide
 * el cupo y el tope de descuento del cajero, se revalida el medio de pago y se descuenta la
 * mercancia: nada de eso aplica a algo que ya ocurrio. El inventario de arranque entra aparte
 * (inventario inicial), asi que descontar aqui lo contaria dos veces.
 *
 * Lo que si se respeta: totales con `SaleTotalsCalculator`, numero propio del consecutivo (prefijo
 * `PREFIX`), el del sistema anterior en `legacy_number`, sin turno de caja (no entra a ningun
 * arqueo) y el saldo del cliente recalculado por `CreditService`.
 *
 * Tampoco emite documento electronico: como no pasa por `create()`, `FiscalDocumentService` no se
 * entera, y asi debe ser. Lo que se facturo, se facturo en el sistema anterior. Sus devoluciones
 * tampoco emiten nota (ver `SaleReturnHistoryImport`).
 */
class HistoricalSaleService
{
    /** Prefijo del consecutivo de lo importado: no choca con el de ninguna caja ni con el de la tienda. */
    public const PREFIX = 'IMP';

    /** Medios que se pueden importar. Los de pasarela y el saldo a favor exigen su propio movimiento. */
    public const IMPORTABLE_KINDS = [
        PaymentMethod::KIND_CASH,
        PaymentMethod::KIND_CARD,
        PaymentMethod::KIND_TRANSFER,
        PaymentMethod::KIND_CREDIT,
        PaymentMethod::KIND_OTHER,
    ];

    public function __construct(
        protected NumberSequenceService $numbers,
        protected SaleTotalsCalculator $totals,
        protected CreditService $credit,
    ) {}

    /**
     * @param  array{
     *     store: Store,
     *     customer: Customer|null,
     *     user: User|null,
     *     sold_at: CarbonImmutable,
     *     legacy_number: string,
     *     note: string|null,
     *     method: PaymentMethod,
     *     due_total: int,
     *     due_date: CarbonImmutable|null,
     *     lines: list<array{product: Product|null, description: string, quantity: float, unit_price: int, tax_rate: float, discount: int, unit_cost: int}>
     * }  $data
     */
    public function record(array $data): Sale
    {
        /** @var Store $store */
        $store = $data['store'];
        /** @var Customer|null $customer */
        $customer = $data['customer'];
        /** @var PaymentMethod $method */
        $method = $data['method'];

        if (! in_array($method->kind, self::IMPORTABLE_KINDS, true)) {
            throw ValidationException::withMessages(['payments' => ["el medio «{$method->name}» no se puede importar: usa efectivo, datáfono, transferencia, crédito u otro"]]);
        }

        $totals = $this->totals->calculate(array_map(fn (array $line) => [
            'quantity' => $line['quantity'],
            'unit_price' => $line['unit_price'],
            'tax_rate' => $line['tax_rate'],
            'discount' => $line['discount'],
        ], $data['lines']));

        if ($totals['total'] <= 0) {
            throw ValidationException::withMessages(['items' => ['el total de la venta tiene que ser mayor que cero']]);
        }

        $due = (int) $data['due_total'];
        $isCredit = $method->kind === PaymentMethod::KIND_CREDIT;

        if ($due < 0 || $due > $totals['total']) {
            throw ValidationException::withMessages(['due_total' => ['el saldo pendiente no puede pasar del total de la venta ('.$totals['total'].')']]);
        }

        if ($due > 0 && ! $isCredit) {
            throw ValidationException::withMessages(['due_total' => ['solo una venta a crédito queda con saldo pendiente']]);
        }

        if ($isCredit && (! $customer || $customer->isGenericConsumer())) {
            throw ValidationException::withMessages(['customer_id' => ['una venta a crédito necesita el documento del cliente']]);
        }

        $soldAt = $data['sold_at'];
        $dueDate = $due > 0
            ? ($data['due_date'] ?? $soldAt->addDays((int) ($customer?->credit_term_days ?? 0)))
            : null;

        $sale = Sale::create([
            'company_id' => $store->company_id,
            'store_id' => $store->id,
            'register_session_id' => null,
            'customer_id' => $customer?->id,
            'user_id' => $data['user']?->id,
            'number' => $this->numbers->nextSaleNumber($store->company_id, self::PREFIX),
            'legacy_number' => $data['legacy_number'],
            'channel' => Sale::CHANNEL_POS,
            'status' => $due > 0 ? Sale::STATUS_CREDIT : Sale::STATUS_PAID,
            'subtotal' => $totals['subtotal'],
            'tax_total' => $totals['tax_total'],
            'discount_total' => $totals['discount_total'],
            'rounding_total' => 0,
            'total' => $totals['total'],
            'paid_total' => $totals['total'] - $due,
            'due_total' => $due,
            'due_date' => $dueDate,
            'note' => $data['note'],
            'sold_at' => $soldAt,
        ]);

        foreach ($data['lines'] as $index => $line) {
            $computed = $totals['items'][$index];

            SaleItem::create([
                'sale_id' => $sale->id,
                'product_id' => $line['product']?->id,
                'description' => $line['description'],
                'quantity' => $computed['quantity'],
                'unit_price' => $computed['unit_price'],
                'tax_rate' => $computed['tax_rate'],
                'discount' => $computed['discount'],
                'line_total' => $computed['line_total'],
                'unit_cost' => $line['unit_cost'],
            ]);
        }

        // Un solo pago por el total, con el medio de la venta. A credito es lo mismo que en la caja:
        // la venta se fio entera y lo abonado despues ya no se debe (`paid_total`).
        SalePayment::create([
            'sale_id' => $sale->id,
            'sequence' => 1,
            'payment_method_id' => $method->id,
            'method' => $method->kind,
            'amount' => $totals['total'],
        ]);

        if ($customer) {
            $this->credit->recalculate($customer);
        }

        return $sale;
    }
}
