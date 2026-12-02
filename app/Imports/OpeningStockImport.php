<?php

namespace App\Imports;

use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Services\StockService;
use RuntimeException;

/**
 * Inventario inicial: lo que hay en cada bodega el dia en que la empresa empieza en el sistema.
 *
 * Un documento por articulo y bodega; cada fila puede ser un lote. Entra como ajuste del kardex
 * («Inventario inicial»), igual que la existencia con que se crea un articulo a mano, y solo en una
 * bodega donde el articulo todavia no tiene movimientos: corregir una existencia viva es un ajuste,
 * no otra carga, y asi volver a subir el archivo no suma dos veces.
 *
 * Con costo es la valoracion de apertura y recalcula el costo promedio, como una compra. Es la otra
 * puerta que lo toca: las entradas de bodega no, porque mercancia con un costo nuevo es una compra.
 */
class OpeningStockImport extends DocumentImport
{
    public function module(): string
    {
        return 'opening_stock';
    }

    public function title(): string
    {
        return 'Inventario inicial';
    }

    public function description(): string
    {
        return 'Las existencias con que arranca la empresa, por artículo y bodega. Solo entra donde el artículo todavía no tiene movimientos.';
    }

    public function model(): string
    {
        return StockMovement::class;
    }

    public function columns(): array
    {
        return [
            'sku' => 'Código del artículo (SKU); va este o el código de barras',
            'codigo_barras' => 'Código de barras (EAN); va este o el SKU',
            'cantidad' => 'Lo que hay contado; admite decimales con coma (2,5)',
            'costo' => 'Opcional: costo unitario en pesos; vacío, el costo del artículo',
            'sede' => 'Opcional: código o nombre; vacío, la primera sede',
            'bodega' => 'Opcional: nombre o código de la bodega; vacío, la de recibo de la sede',
            'lote' => 'Opcional: código del lote, si el artículo los controla',
            'vencimiento' => 'Opcional: vencimiento del lote, dd/mm/aaaa',
        ];
    }

    public function required(): array
    {
        return ['cantidad'];
    }

    public function eitherOf(): array
    {
        return [self::PRODUCT_COLUMNS];
    }

    public function example(): array
    {
        return ['ACE-900', '', '48', '9800', 'PRINCIPAL', '', 'L-2611', '30/06/2027'];
    }

    public function notes(): array
    {
        return [
            'El artículo se busca por SKU o por código de barras: basta uno. Formatea el código de barras como texto en Excel para que no pierda los ceros.',
            'Las filas del mismo artículo en la misma bodega se suman: una por lote.',
            'Si el artículo ya tiene movimientos en esa bodega, no entra: corrígelo con un ajuste de inventario.',
            'Con costo se recalcula el costo promedio del artículo, como al recibir una compra.',
            'Lote y vencimiento solo se guardan si el artículo controla lotes.',
        ];
    }

    public function documentKey(array $row, int $companyId): string
    {
        // Por el articulo ya encontrado: una fila por SKU y otra por codigo de barras del mismo
        // articulo son el mismo documento. Si no se encuentra, la fila va sola y dice por que.
        try {
            $product = $this->productFromRow($row, $companyId);
        } catch (RuntimeException) {
            return '';
        }

        return mb_strtolower($product->id.'|'.$this->text($row, 'sede').'|'.$this->text($row, 'bodega'));
    }

    public function rowLabel(array $row): string
    {
        return (string) ($this->text($row, 'sku') ?? $this->text($row, 'codigo_barras'));
    }

    public function storeDocument(array $lines, int $companyId): ?string
    {
        $first = reset($lines);
        $product = $this->productFromRow($first, $companyId);
        $store = $this->storeFor($this->text($first, 'sede'), $companyId);
        $warehouse = $this->warehouseFor($store, $this->text($first, 'bodega'));

        $moved = StockMovement::query()
            ->withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->exists();

        if ($moved) {
            $current = (float) ProductStock::query()
                ->withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse->id)
                ->value('quantity');

            return "{$product->name} ya tiene movimientos en {$warehouse->name} (hay ".StockService::quantityText($current).'): corrígelo con un ajuste';
        }

        $entries = [];

        foreach ($lines as $line => $row) {
            $quantity = (float) $this->decimal($row, 'cantidad');

            if ($quantity < 0) {
                throw new RuntimeException("la fila {$line} trae una cantidad negativa");
            }

            $cost = $this->money($row, 'costo');

            if ($cost !== null && $cost < 0) {
                throw new RuntimeException("la fila {$line} trae un costo negativo");
            }

            if ($quantity > 0) {
                $entries[] = [
                    'quantity' => $quantity,
                    'cost' => $cost,
                    'lot' => $this->text($row, 'lote'),
                    'expires_at' => $this->moment($this->text($row, 'vencimiento'), 'fecha de vencimiento')?->toDateString(),
                ];
            }
        }

        if ($entries === []) {
            return 'la cantidad es cero: no hay nada que cargar';
        }

        $stock = app(StockService::class);
        $user = $this->actor();

        foreach ($entries as $entry) {
            // El lote se registra aparte, como en una compra: sin esto el kardex lo echaria al
            // ultimo lote sin codigo ni vencimiento.
            $stock->move(
                product: $product,
                warehouse: $warehouse,
                type: StockMovement::TYPE_ADJUSTMENT,
                quantity: $entry['quantity'],
                userId: $user?->id,
                note: 'Inventario inicial (carga masiva)',
                unitCost: $entry['cost'] ?? $product->cost,
                touchLots: false,
            );

            $stock->receiveLot($product, $warehouse, $entry['quantity'], $entry['lot'], $entry['expires_at'], $entry['cost'] ?? $product->cost);

            if ($entry['cost'] !== null) {
                $stock->recalculateAverageCost($product, $entry['quantity'], $entry['cost']);
            }
        }

        return null;
    }
}
