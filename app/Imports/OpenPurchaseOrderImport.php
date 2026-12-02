<?php

namespace App\Imports;

use App\Models\PaymentTerm;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\NumberSequenceService;
use App\Services\PaymentTermService;
use App\Services\PurchaseOrderSplitter;
use App\Services\PurchaseSuggestionService;
use RuntimeException;

/**
 * Ordenes de compra que estaban pedidas y no habian llegado completas en el sistema anterior.
 *
 * Entran enviadas (o en `partial` si algo ya habia llegado) y desde ahi siguen el flujo normal:
 * se reciben por partes, dejan su lote y su movimiento, escriben `last_cost`. Lo que ya habia
 * llegado se anota en `received_quantity` pero no mueve inventario: esa mercancia esta contada en el
 * inventario inicial. Codigo propio del consecutivo; el del sistema anterior en `legacy_number`.
 */
class OpenPurchaseOrderImport extends DocumentImport
{
    public function module(): string
    {
        return 'open_purchase_orders';
    }

    public function title(): string
    {
        return 'Órdenes de compra abiertas';
    }

    public function description(): string
    {
        return 'Pedidos a proveedores que todavía no han llegado completos. Una fila por renglón; las filas con el mismo número son una orden.';
    }

    public function model(): string
    {
        return PurchaseOrder::class;
    }

    public function columns(): array
    {
        return [
            'numero' => 'Número de la orden en el sistema anterior',
            'proveedor' => 'NIT o nombre exacto del proveedor, ya importado',
            'sku' => 'Código del artículo (SKU); va este o el código de barras',
            'codigo_barras' => 'Código de barras (EAN); va este o el SKU',
            'cantidad' => 'Lo que se pidió',
            'costo' => 'Opcional: costo unitario con IVA; vacío, el último con ese proveedor o el del artículo',
            'recibido' => 'Opcional: lo que ya llegó de ese renglón (no mueve inventario)',
            'fecha' => 'Opcional: fecha de la orden, dd/mm/aaaa',
            'fecha_esperada' => 'Opcional: cuándo se espera, dd/mm/aaaa',
            'sede' => 'Opcional: código o nombre; vacío, la primera sede',
            'bodega' => 'Opcional: dónde se recibe; vacío, la de recibo de la sede',
            'plazo' => 'Opcional: nombre del plazo de pago (30 días…); vacío, el del proveedor',
            'nota' => 'Opcional',
        ];
    }

    public function required(): array
    {
        return ['numero', 'proveedor', 'cantidad'];
    }

    public function eitherOf(): array
    {
        return [self::PRODUCT_COLUMNS];
    }

    public function example(): array
    {
        return ['OC-5521', '900123456-7', 'ACE-900', '', '24', '9800', '', '20/11/2026', '05/12/2026', '', '', '30 días', ''];
    }

    public function notes(): array
    {
        return [
            'El artículo se busca por SKU o por código de barras: basta uno. Formatea el código de barras como texto en Excel.',
            'Quedan enviadas, o recibidas en parte si algo ya llegó, y se reciben por el flujo normal de Compras.',
            'Lo que ya llegó no entra al inventario: está contado en el Inventario inicial.',
            'Una orden que ya llegó completa no está abierta: no se importa.',
            'Un artículo va una sola vez por orden. Proveedor, fechas, sede, bodega y plazo salen de la primera fila de la orden.',
        ];
    }

    public function headerColumns(): array
    {
        return ['proveedor'];
    }

    public function documentKey(array $row, int $companyId): string
    {
        return mb_strtolower((string) $this->text($row, 'numero'));
    }

    public function rowLabel(array $row): string
    {
        return implode(' · ', array_filter([$this->text($row, 'numero'), $this->text($row, 'proveedor')]));
    }

    public function storeDocument(array $lines, int $companyId): ?string
    {
        $legacy = (string) $this->header($lines, 'numero', 'número');

        if (mb_strlen($legacy) > 40) {
            throw new RuntimeException('el número de la orden admite hasta 40 caracteres');
        }

        $existing = PurchaseOrder::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('legacy_number', $legacy)->value('code');

        if ($existing) {
            return "la orden {$legacy} ya se importó ({$existing})";
        }

        $supplier = $this->supplierFor((string) $this->header($lines, 'proveedor', 'proveedor'), $companyId);
        $store = $this->storeFor($this->header($lines, 'sede', 'sede'), $companyId);
        $warehouse = $this->warehouseFor($store, $this->header($lines, 'bodega', 'bodega'));
        $orderedAt = $this->pastMoment($this->header($lines, 'fecha', 'fecha'), 'fecha de la orden');
        $expectedAt = $this->moment($this->header($lines, 'fecha_esperada', 'fecha esperada'), 'fecha esperada');
        $term = $this->termFor($this->header($lines, 'plazo', 'plazo'), $companyId, $supplier->payment_term_id);

        $rows = [];

        foreach ($lines as $line => $row) {
            $product = $this->productFromRow($row, $companyId, onlyActive: true);

            if (isset($rows[$product->id])) {
                throw new RuntimeException("{$product->name} va dos veces en la orden (fila {$line}): júntalo en un renglón");
            }

            $quantity = (float) $this->decimal($row, 'cantidad');
            $received = (float) ($this->decimal($row, 'recibido') ?? 0);
            $cost = $this->money($row, 'costo');

            if ($quantity <= 0 || $received < 0 || ($cost !== null && $cost < 0)) {
                throw new RuntimeException("la fila {$line} trae una cantidad, un recibido o un costo que no sirve");
            }

            $rows[$product->id] = ['product' => $product, 'quantity' => $quantity, 'received' => $received, 'cost' => $cost];
        }

        if (collect($rows)->every(fn (array $row) => $row['received'] >= $row['quantity'])) {
            return "la orden {$legacy} ya llegó completa: no está abierta";
        }

        $suggestions = app(PurchaseSuggestionService::class);
        $stock = $suggestions->stockByProduct($companyId, $store->id, array_keys($rows));
        $note = $this->header($lines, 'nota', 'nota');

        $order = PurchaseOrder::create([
            'company_id' => $companyId,
            'store_id' => $store->id,
            'warehouse_id' => $warehouse->id,
            'supplier_id' => $supplier->id,
            'payment_term_id' => $term?->id,
            'code' => app(NumberSequenceService::class)->nextPurchaseOrderCode($companyId),
            'legacy_number' => $legacy,
            'status' => collect($rows)->contains(fn (array $row) => $row['received'] > 0) ? PurchaseOrder::STATUS_PARTIAL : PurchaseOrder::STATUS_SENT,
            'expected_at' => $expectedAt?->toDateString(),
            'subtotal' => 0,
            'tax_total' => 0,
            'total' => 0,
            'suggested_total' => 0,
            'source' => PurchaseOrder::SOURCE_MANUAL,
            'user_id' => $this->actor()?->id,
            'note' => mb_substr(trim("Orden {$legacy} del sistema anterior. ".($note ?? '')), 0, 255),
        ]);

        if ($orderedAt !== null) {
            $order->forceFill(['created_at' => $orderedAt])->save();
        }

        foreach ($rows as $row) {
            $product = $row['product'];
            $product->loadMissing('suppliers');
            $available = (float) ($stock[$product->id] ?? 0);

            // El proveedor del renglon, con la misma regla de la pantalla: el de la orden si lo
            // surte, y si no, el principal del articulo.
            $links = $product->suppliers;
            $ownLink = $links->firstWhere('supplier_id', $supplier->id);
            $rowSupplier = $ownLink ? $supplier->id : ($links->firstWhere('is_primary', true)?->supplier_id ?? $links->first()?->supplier_id);

            PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'product_id' => $product->id,
                'supplier_id' => $rowSupplier,
                'is_off_supplier' => $rowSupplier !== null && (int) $rowSupplier !== $supplier->id,
                'quantity' => $row['quantity'],
                'suggested_quantity' => $suggestions->suggestFor($product, $available),
                'stock_at_order' => $available,
                'min_at_order' => (float) $product->min_stock,
                'origin' => PurchaseOrderItem::ORIGIN_MANUAL,
                'received_quantity' => $row['received'],
                'unit_cost' => $row['cost'] ?? (int) ($ownLink?->last_cost ?: $product->cost),
            ]);
        }

        app(PurchaseOrderSplitter::class)->recalculate($order->refresh());

        return null;
    }

    protected function termFor(?string $name, int $companyId, ?int $supplierTermId): ?PaymentTerm
    {
        $terms = app(PaymentTermService::class);

        if ($name !== null) {
            $term = PaymentTerm::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->get()
                ->first(fn (PaymentTerm $term) => $this->key($term->name) === $this->key($name));

            if (! $term) {
                throw new RuntimeException("no encuentro el plazo de pago «{$name}»");
            }

            return $term;
        }

        return ($supplierTermId ? $terms->find($companyId, $supplierTermId) : null)
            ?? $terms->defaultFor($companyId, PaymentTermService::TYPE_SUPPLIERS);
    }
}
