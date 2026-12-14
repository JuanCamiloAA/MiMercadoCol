<?php

namespace App\Http\Requests\Pos;

use App\Models\Customer;

/** Completar o corregir los datos de facturacion de un cliente desde la caja. */
class UpdatePosFiscalBuyerRequest extends SavePosFiscalBuyerRequest
{
    protected function ignoredCustomerId(): ?int
    {
        $customer = $this->route('customer');

        return $customer instanceof Customer ? (int) $customer->id : null;
    }
}
