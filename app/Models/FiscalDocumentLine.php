<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un renglon del documento electronico, con sus montos ya calculados en pesos enteros. Las
 * referencias a la venta, el articulo y el servicio son solo rastro: lo que vale es la foto.
 */
class FiscalDocumentLine extends Model
{
    public const VAT_TAXED = 'taxed';

    public const VAT_EXEMPT = 'exempt';

    public const VAT_EXCLUDED = 'excluded';

    protected $fillable = [
        'fiscal_document_id', 'line_number', 'sale_item_id', 'product_id', 'service_id', 'code', 'code_scheme', 'description',
        'unit_code', 'quantity', 'unit_price', 'unit_price_base', 'gross_total', 'discount', 'line_total', 'discount_base',
        'base', 'tax_total', 'tax_rate', 'vat_treatment', 'taxes',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'quantity' => 'float',
            'unit_price' => 'integer',
            'unit_price_base' => 'float',
            'gross_total' => 'integer',
            'discount' => 'integer',
            'line_total' => 'integer',
            'discount_base' => 'integer',
            'base' => 'integer',
            'tax_total' => 'integer',
            'tax_rate' => 'float',
            'taxes' => 'array',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class, 'fiscal_document_id');
    }
}
