<?php

namespace App\Services\Fiscal;

use App\Models\FiscalNumberingRange;
use RuntimeException;

/**
 * La numeracion se acabo: el siguiente numero se pasaria de `to_number`. No tumba la venta: el
 * documento queda en espera sin numero hasta que aparezca un rango nuevo.
 */
class RangeExhausted extends RuntimeException
{
    public function __construct(public readonly FiscalNumberingRange $range)
    {
        parent::__construct("La numeración {$range->prefix} ({$range->from_number} a {$range->to_number}) se agotó.");
    }
}
