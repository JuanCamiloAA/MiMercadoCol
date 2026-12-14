<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Models\FiscalDocumentLine;
use App\Support\Money;

/**
 * Los montos del documento, en pesos enteros y con la misma regla de `SaleTotalsCalculator`: la
 * base de cada linea se calcula hacia atras desde lo cobrado (`Money::baseFromGross`) y el IVA es
 * la diferencia. Los totales suman las lineas; nunca se recalculan sobre la suma, asi el documento
 * cuadra al peso con la venta.
 */
final class FiscalTotals
{
    /**
     * Una linea de una venta: `line_total` es el de la venta y `gross_total − discount` da lo mismo.
     *
     * @return array<string, mixed>
     */
    public static function saleLine(float $quantity, int $unitPrice, float $taxRate, int $lineTotal, string $treatment): array
    {
        $quantity = round(abs($quantity), 3);
        $gross = (int) round($quantity * $unitPrice);

        // Lo que la venta rebajo (descuento manual, cupon, promocion) es la diferencia.
        if ($gross < $lineTotal) {
            $gross = $lineTotal;
        }

        return self::compute($quantity, $unitPrice, $gross, $gross - $lineTotal, $lineTotal, $taxRate, $treatment);
    }

    /**
     * Una linea de una venta en negativo (devolucion). Alli `unit_price` es el de lista, `discount`
     * vale 0 y `line_total` ya viene neto del descuento original: la linea sale de `line_total`,
     * nunca de `quantity × unit_price`.
     *
     * @return array<string, mixed>
     */
    public static function refundLine(float $quantity, float $taxRate, int $lineTotal, string $treatment): array
    {
        $quantity = round(abs($quantity), 3);
        $lineTotal = abs($lineTotal);
        $unitPrice = $quantity > 0 ? (int) round($lineTotal / $quantity) : $lineTotal;

        return self::compute($quantity, $unitPrice, $lineTotal, 0, $lineTotal, $taxRate, $treatment);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function compute(float $quantity, int $unitPrice, int $gross, int $discount, int $lineTotal, float $taxRate, string $treatment): array
    {
        $rate = $treatment === FiscalDocumentLine::VAT_EXCLUDED ? 0.0 : max(0.0, $taxRate);
        $base = Money::baseFromGross($lineTotal, $rate);
        $tax = $lineTotal - $base;
        $grossBase = Money::baseFromGross($gross, $rate);

        return [
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'unit_price_base' => $quantity > 0 ? round($grossBase / $quantity, 6) : 0.0,
            'gross_total' => $gross,
            'discount' => $discount,
            'line_total' => $lineTotal,
            'discount_base' => $grossBase - $base,
            'base' => $base,
            'tax_total' => $tax,
            'tax_rate' => $rate,
            'vat_treatment' => $treatment,
            // El exento lleva IVA al 0 %; el excluido no lleva IVA y el conector decide como lo dice.
            'taxes' => $treatment === FiscalDocumentLine::VAT_EXCLUDED
                ? []
                : [['code' => DianCatalog::TAX_VAT, 'rate' => self::rate($rate), 'base' => $base, 'amount' => $tax]],
        ];
    }

    /**
     * Los totales y el IVA por tarifa, sumando lo de las lineas.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{subtotal: int, discount_total: int, tax_total: int, rounding_total: int, total: int, taxes: list<array{code: string, rate: int|float, base: int, amount: int}>}
     */
    public static function summarize(array $lines, int $rounding): array
    {
        $subtotal = 0;
        $tax = 0;
        $discount = 0;
        $total = 0;
        $groups = [];

        foreach ($lines as $line) {
            $subtotal += (int) $line['base'];
            $tax += (int) $line['tax_total'];
            $discount += (int) $line['discount'];
            $total += (int) $line['line_total'];

            foreach ($line['taxes'] as $entry) {
                $key = $entry['code'].'|'.$entry['rate'];
                $groups[$key] ??= ['code' => $entry['code'], 'rate' => $entry['rate'], 'base' => 0, 'amount' => 0];
                $groups[$key]['base'] += (int) $entry['base'];
                $groups[$key]['amount'] += (int) $entry['amount'];
            }
        }

        $taxes = array_values($groups);
        usort($taxes, fn (array $a, array $b) => [$a['code'], $b['rate']] <=> [$b['code'], $a['rate']]);

        return [
            'subtotal' => $subtotal,
            'discount_total' => $discount,
            'tax_total' => $tax,
            'rounding_total' => $rounding,
            'total' => $total + $rounding,
            'taxes' => $taxes,
        ];
    }

    /** 19.0 → 19; 5.5 → 5.5. */
    public static function rate(float $rate): int|float
    {
        return floor($rate) === $rate ? (int) $rate : $rate;
    }
}
