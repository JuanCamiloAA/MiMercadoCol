<?php

namespace App\Http\Requests\Customers;

use App\Models\Customer;

class UpdateCustomerRequest extends SaveCustomerRequest
{
    protected function ignoredCustomerId(): ?int
    {
        $customer = $this->route('customer');

        return $customer instanceof Customer ? (int) $customer->id : null;
    }
}
