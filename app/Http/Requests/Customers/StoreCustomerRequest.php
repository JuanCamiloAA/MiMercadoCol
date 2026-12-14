<?php

namespace App\Http\Requests\Customers;

class StoreCustomerRequest extends SaveCustomerRequest
{
    protected function ignoredCustomerId(): ?int
    {
        return null;
    }
}
