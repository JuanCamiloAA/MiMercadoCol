<?php

namespace App\Http\Requests\Platform;

use App\Services\Fiscal\FiscalBuyerRules;
use Illuminate\Foundation\Http\FormRequest;

/** Con que datos le factura la plataforma la membresia a una empresa: todo lo que pide la DIAN. */
class UpdateCompanyBillingDataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return FiscalBuyerRules::rules(complete: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return FiscalBuyerRules::messages();
    }
}
