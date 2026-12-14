<?php

namespace App\Imports;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Store;
use App\Services\HistoricalSaleService;
use App\Services\SaleService;
use RuntimeException;

/**
 * Devoluciones de venta del sistema anterior.
 *
 * Entran por el mismo camino que la plata devuelta en caja, `SaleService::refund`: una venta en
 * negativo con cada renglon atado a la linea de la venta original (`refunded_from_sale_item_id`).
 * Asi lo ya devuelto en el sistema anterior no se puede volver a devolver aqui. Sin mover
 * inventario (`move_stock: false`), con la fecha en que paso y sin perdonar cartera
 * (`relieve_credit: false`): el saldo pendiente de la venta importada ya llega neto.
 */
class SaleReturnHistoryImport extends DocumentImport
{
    public function module(): string
    {
        return 'sale_returns_history';
    }

    public function title(): string
    {
        return 'Devoluciones de venta (histórico)';
    }

    public function description(): string
    {
        return 'Devoluciones que ya pasaron en el sistema anterior, contra ventas ya importadas. No mueven inventario.';
    }

    public function model(): string
    {
        return Sale::class;
    }

    public function columns(): array
    {
        return [
            'numero' => 'Número de la devolución o nota crédito en el sistema anterior',
            'venta' => 'Número de la venta devuelta, como venía en Ventas (histórico)',
            'fecha' => 'dd/mm/aaaa, con hora si la tienes',
            'sku' => 'Código del artículo devuelto (SKU); va este o el código de barras',
            'codigo_barras' => 'Código de barras (EAN); va este o el SKU',
            'cantidad' => 'Lo que se devolvió, en positivo',
            'medio' => 'Opcional: cómo salió la plata (efectivo, Nequi…, o crédito si se descontó de la deuda); vacío, el de la venta',
            'motivo' => 'Opcional',
        ];
    }

    public function required(): array
    {
        return ['numero', 'venta', 'fecha', 'cantidad'];
    }

    public function eitherOf(): array
    {
        return [self::PRODUCT_COLUMNS];
    }

    public function example(): array
    {
        return ['NC-311', 'FV-10234', '18/10/2026', '', '7702001000123', '1', '', 'Empaque roto'];
    }

    public function notes(): array
    {
        return [
            'Importa antes las ventas: la devolución busca la venta por el número que traía.',
            'El artículo se busca por SKU o por código de barras: basta uno.',
            'El valor de cada renglón sale de la venta original, con su descuento. No se puede devolver más de lo vendido.',
            'No mueve inventario ni descuenta otra vez la cartera: el saldo pendiente de la venta ya llega neto.',
        ];
    }

    public function headerColumns(): array
    {
        return ['venta', 'fecha'];
    }

    public function documentKey(array $row, int $companyId): string
    {
        return mb_strtolower((string) $this->text($row, 'numero'));
    }

    public function rowLabel(array $row): string
    {
        $sale = $this->text($row, 'venta');

        return implode(' · ', array_filter([$this->text($row, 'numero'), $sale ? "venta {$sale}" : null]));
    }

    public function storeDocument(array $lines, int $companyId): ?string
    {
        $legacy = (string) $this->header($lines, 'numero', 'número');

        if (mb_strlen($legacy) > 40) {
            throw new RuntimeException('el número de la devolución admite hasta 40 caracteres');
        }

        $existing = Sale::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('legacy_number', $legacy)->value('number');

        if ($existing) {
            return "la devolución {$legacy} ya se importó ({$existing})";
        }

        $saleNumber = (string) $this->header($lines, 'venta', 'número de venta');

        $original = Sale::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', '!=', Sale::STATUS_REFUNDED)
            ->where(fn ($query) => $query->where('legacy_number', $saleNumber)->orWhere('number', $saleNumber))
            ->with(['items', 'payments'])
            ->first();

        if (! $original) {
            throw new RuntimeException("no encuentro la venta {$saleNumber}: impórtala primero en Ventas (histórico)");
        }

        $returnedAt = $this->pastMoment($this->header($lines, 'fecha', 'fecha'), 'fecha de la devolución');

        if ($returnedAt->lt($original->sold_at->toImmutable()->startOfDay())) {
            throw new RuntimeException("la devolución es del {$returnedAt->format('d/m/Y')}, antes de la venta ({$original->sold_at->format('d/m/Y')})");
        }

        $user = $this->actor();

        if (! $user) {
            throw new RuntimeException('la devolución necesita a alguien con sesión iniciada que la registre');
        }

        $refunds = app(SaleService::class);
        $left = $refunds->refundedQuantities($original);
        $requested = [];

        // Cada fila se reparte entre las lineas sueltas de ese articulo que aun tengan por devolver.
        foreach ($lines as $line => $row) {
            $product = $this->productFromRow($row, $companyId);
            $quantity = (float) $this->decimal($row, 'cantidad');

            if ($quantity <= 0) {
                throw new RuntimeException("la fila {$line} trae una cantidad que no es mayor que cero");
            }

            $pending = $quantity;

            foreach ($original->items as $item) {
                if ($pending <= 0 || (int) $item->product_id !== $product->id || $item->service_id || $item->parent_sale_item_id) {
                    continue;
                }

                $available = round((float) $item->quantity - ($left[$item->id] ?? 0) - ($requested[$item->id] ?? 0), 3);
                $take = min($pending, max(0, $available));

                if ($take > 0) {
                    $requested[$item->id] = round(($requested[$item->id] ?? 0) + $take, 3);
                    $pending = round($pending - $take, 3);
                }
            }

            if ($pending > 0.0005) {
                throw new RuntimeException("la venta {$saleNumber} no tiene tanto {$product->name} por devolver (fila {$line})");
            }
        }

        // Sin decir por donde salio la plata, por donde entro.
        $medio = $this->header($lines, 'medio', 'medio');

        if ($medio !== null) {
            $method = $this->paymentMethodFor($medio, $companyId);
            [$kind, $methodId] = [$method->kind, $method->id];
        } else {
            $payment = $original->payments->sortBy('sequence')->first();
            [$kind, $methodId] = [$payment?->method ?? SalePayment::METHOD_CASH, $payment?->payment_method_id];
        }

        $reason = $this->header($lines, 'motivo', 'motivo');

        $refunds->refund(
            $original,
            array_map(fn (int $itemId, float $quantity) => ['sale_item_id' => $itemId, 'quantity' => $quantity, 'restock' => true], array_keys($requested), array_values($requested)),
            $user,
            Store::query()->withoutGlobalScopes()->findOrFail($original->store_id),
            null,
            $kind,
            $reason ?? 'Devolución del sistema anterior',
            [
                'move_stock' => false,
                'relieve_credit' => false,
                'sold_at' => $returnedAt,
                'prefix' => HistoricalSaleService::PREFIX,
                'legacy_number' => $legacy,
                'payment_method_id' => $methodId,
                'note' => trim("Devolución importada del sistema anterior ({$legacy}) de la venta {$saleNumber}. ".($reason ?? '')),
                // Lo que paso en el sistema anterior no emite nota electronica aqui.
                'einvoice' => false,
            ],
        );

        return null;
    }
}
