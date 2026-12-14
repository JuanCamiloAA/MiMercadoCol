<?php

namespace App\Http\Requests\Pos;

/** Crear el adquirente desde la caja. */
class StorePosFiscalBuyerRequest extends SavePosFiscalBuyerRequest
{
    protected function ignoredCustomerId(): ?int
    {
        return null;
    }
}
