<?php

namespace App\Http\Requests\Payments;

use App\Fiscal\DianCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Solo el medio de pago para la DIAN. Es lo unico que se edita del cambio por devolucion, que no
 * se configura pero tambien viaja en los documentos.
 */
class UpdatePaymentMethodDianRequest extends FormRequest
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
        return [
            'dian_means_code' => ['nullable', 'string', Rule::in(array_keys(DianCatalog::PAYMENT_MEANS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['dian_means_code.in' => 'Elige un medio de pago de la lista de la DIAN.'];
    }
}
