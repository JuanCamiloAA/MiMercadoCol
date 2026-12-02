<?php

namespace App\Imports;

use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Services\HistoricalSaleService;
use RuntimeException;

/**
 * Ventas del sistema anterior, para que informes, mas vendidos, historial del cliente y cartera
 * arranquen con historia.
 *
 * Una venta por numero; una fila por renglon. Entra por `HistoricalSaleService`: sin mover
 * inventario (el de arranque es el inventario inicial), sin las promociones de hoy, sin turno de
 * caja y con numero propio `IMP-…`; el del sistema anterior queda en `legacy_number` y es lo que
 * impide importarla dos veces.
 */
class SalesHistoryImport extends DocumentImport
{
    public function module(): string
    {
        return 'sales_history';
    }

    public function title(): string
    {
        return 'Ventas (histórico)';
    }

    public function description(): string
    {
        return 'Ventas que ya pasaron en el sistema anterior. Una fila por renglón; las filas con el mismo número son una venta. No mueven inventario.';
    }

    public function model(): string
    {
        return Sale::class;
    }

    public function columns(): array
    {
        return [
            'numero' => 'Número de la venta o factura en el sistema anterior',
            'fecha' => 'dd/mm/aaaa, con hora si la tienes (dd/mm/aaaa hh:mm)',
            'sku' => 'Código del artículo (SKU); va este o el código de barras',
            'codigo_barras' => 'Código de barras (EAN); va este o el SKU',
            'cantidad' => 'Admite decimales con coma (2,5)',
            'precio' => 'Opcional: precio unitario con IVA; vacío, el precio actual del artículo',
            'descuento' => 'Opcional: descuento del renglón, en pesos',
            'sede' => 'Opcional: código o nombre; vacío, la primera sede',
            'cliente' => 'Opcional: documento del cliente, ya importado en Clientes',
            'medio_pago' => 'Opcional: nombre del medio (Nequi…) o efectivo, tarjeta, transferencia, crédito; vacío, efectivo',
            'saldo_pendiente' => 'Solo a crédito: lo que todavía se debe de esta venta, neto de abonos y devoluciones; vacío, el total',
            'vencimiento' => 'Solo a crédito: dd/mm/aaaa; vacío, según el plazo del cliente',
            'nota' => 'Opcional',
        ];
    }

    public function required(): array
    {
        return ['numero', 'fecha', 'cantidad'];
    }

    public function eitherOf(): array
    {
        return [self::PRODUCT_COLUMNS];
    }

    public function example(): array
    {
        return ['FV-10234', '15/10/2026 10:42', 'ACE-900', '', '2', '13900', '', '', '1020304050', 'crédito', '27800', '15/11/2026', ''];
    }

    public function notes(): array
    {
        return [
            'Importa primero artículos, clientes y sedes: la venta los busca por SKU o código de barras, documento y código de sede.',
            'Formatea el código de barras como texto en Excel para que no pierda los ceros de la izquierda.',
            'No descuentan inventario: el de arranque entra con Inventario inicial.',
            'Fecha, sede, cliente, medio de pago, saldo y vencimiento se toman de la primera fila de la venta; otra fila que diga algo distinto la rechaza.',
            'Quedan con número propio IMP-000001 y el del sistema anterior a la vista. Subir el archivo otra vez no las duplica.',
            'El IVA de cada renglón es el del artículo. El costo, el actual del artículo.',
            'Un archivo de hasta 5 MB. Si la historia es más larga, pártela por meses: lo que ya entró se omite.',
        ];
    }

    public function headerColumns(): array
    {
        return ['fecha'];
    }

    public function documentKey(array $row, int $companyId): string
    {
        return mb_strtolower((string) $this->text($row, 'numero'));
    }

    public function rowLabel(array $row): string
    {
        return (string) $this->text($row, 'numero');
    }

    public function storeDocument(array $lines, int $companyId): ?string
    {
        $legacy = (string) $this->header($lines, 'numero', 'número');

        if (mb_strlen($legacy) > 40) {
            throw new RuntimeException('el número de la venta admite hasta 40 caracteres');
        }

        $existing = Sale::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('legacy_number', $legacy)->value('number');

        if ($existing) {
            return "la venta {$legacy} ya se importó ({$existing})";
        }

        $soldAt = $this->pastMoment($this->header($lines, 'fecha', 'fecha'), 'fecha de la venta');
        $customer = $this->customerFor($this->header($lines, 'cliente', 'cliente'), $companyId);
        $method = $this->paymentMethodFor($this->header($lines, 'medio_pago', 'medio de pago'), $companyId);
        $due = $this->header($lines, 'saldo_pendiente', 'saldo pendiente');
        $note = $this->header($lines, 'nota', 'nota');

        $items = [];

        foreach ($lines as $line => $row) {
            $product = $this->productFromRow($row, $companyId);
            $quantity = (float) $this->decimal($row, 'cantidad');

            if ($quantity <= 0) {
                throw new RuntimeException("la fila {$line} trae una cantidad que no es mayor que cero (las devoluciones van en su propia carga)");
            }

            $price = $this->money($row, 'precio') ?? (int) $product->price;
            $discount = $this->money($row, 'descuento') ?? 0;

            if ($price < 0 || $discount < 0) {
                throw new RuntimeException("la fila {$line} trae un precio o un descuento negativo");
            }

            $items[] = [
                'product' => $product,
                'description' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $price,
                'tax_rate' => (float) $product->tax_rate,
                'discount' => $discount,
                'unit_cost' => (int) $product->cost,
            ];
        }

        $total = array_sum(array_map(fn (array $item) => max(0, (int) round($item['quantity'] * $item['unit_price']) - $item['discount']), $items));
        $isCredit = $method->kind === PaymentMethod::KIND_CREDIT;

        app(HistoricalSaleService::class)->record([
            'store' => $this->storeFor($this->header($lines, 'sede', 'sede'), $companyId),
            'customer' => $customer,
            'user' => $this->actor(),
            'sold_at' => $soldAt,
            'legacy_number' => $legacy,
            'note' => trim("Importada del sistema anterior (venta {$legacy}). ".($note ?? '')),
            'method' => $method,
            // A credito sin decir cuanto se debe: se debe todo. De contado no se debe nada.
            'due_total' => $due !== null ? (int) $this->pesos($due, 'saldo_pendiente') : ($isCredit ? $total : 0),
            'due_date' => $this->moment($this->header($lines, 'vencimiento', 'vencimiento'), 'fecha de vencimiento'),
            'lines' => $items,
        ]);

        return null;
    }
}
