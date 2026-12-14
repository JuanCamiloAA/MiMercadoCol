<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

/**
 * «Generar cobro»: la factura por pagar que el super usuario le genera a una empresa. Que el
 * motivo sea obligatorio cuando el valor no es el precio lo decide `MembershipInvoiceService`,
 * que es quien conoce el precio de esa empresa.
 */
class StoreMembershipChargeRequest extends FormRequest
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
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'cycle_id' => ['required', 'integer', 'exists:billing_cycles,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999'],
            'price_reason' => ['nullable', 'string', 'max:255'],
            'due_on' => ['nullable', 'date', 'after_or_equal:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.required' => 'Elige la empresa.',
            'company_id.exists' => 'Esa empresa no existe.',
            'plan_id.required' => 'Elige el plan.',
            'plan_id.exists' => 'Ese plan no existe.',
            'cycle_id.required' => 'Elige el ciclo.',
            'cycle_id.exists' => 'Ese ciclo no existe.',
            'amount.required' => 'Escribe el valor.',
            'amount.integer' => 'El valor va en pesos, sin decimales.',
            'amount.min' => 'El valor tiene que ser mayor que cero.',
            'amount.max' => 'Ese valor es demasiado alto.',
            'price_reason.max' => 'El motivo es muy largo.',
            'due_on.date' => 'Esa fecha no es válida.',
            'due_on.after_or_equal' => 'El vencimiento no puede ser antes de hoy.',
        ];
    }
}
