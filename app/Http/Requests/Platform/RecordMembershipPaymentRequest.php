<?php

namespace App\Http\Requests\Platform;

use App\Fiscal\DianCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * «Registrar pago»: plata que entro por fuera. Abona una factura por pagar (`invoice_id`) o, si la
 * empresa no tiene, factura el plan y el ciclo elegidos por el valor recibido.
 */
class RecordMembershipPaymentRequest extends FormRequest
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
            'invoice_id' => ['nullable', 'integer'],
            'plan_id' => ['required_without:invoice_id', 'nullable', 'integer', 'exists:membership_plans,id'],
            'cycle_id' => ['required_without:invoice_id', 'nullable', 'integer', 'exists:billing_cycles,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999'],
            'price_reason' => ['nullable', 'string', 'max:255'],
            'means' => ['required', 'string', Rule::in(array_map('strval', array_keys(DianCatalog::PAYMENT_MEANS)))],
            'reference' => ['nullable', 'string', 'max:80'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
            'receipt' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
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
            'invoice_id.integer' => 'Elige una factura de la lista.',
            'plan_id.required_without' => 'Elige el plan que paga.',
            'plan_id.exists' => 'Ese plan no existe.',
            'cycle_id.required_without' => 'Elige el ciclo que paga.',
            'cycle_id.exists' => 'Ese ciclo no existe.',
            'amount.required' => 'Escribe cuánto pagó.',
            'amount.integer' => 'El valor va en pesos, sin decimales.',
            'amount.min' => 'El pago tiene que ser mayor que cero.',
            'amount.max' => 'Ese valor es demasiado alto.',
            'price_reason.max' => 'El motivo es muy largo.',
            'means.required' => 'Elige el medio con que pagó.',
            'means.in' => 'Elige un medio de la lista.',
            'reference.max' => 'La referencia es muy larga.',
            'paid_on.required' => 'Escribe la fecha del pago.',
            'paid_on.date' => 'Esa fecha no es válida.',
            'paid_on.before_or_equal' => 'El pago no puede tener fecha futura.',
            'note.max' => 'La nota es muy larga.',
            'receipt.file' => 'El soporte tiene que ser un archivo.',
            'receipt.mimes' => 'El soporte va en PDF o imagen (JPG, PNG, WebP).',
            'receipt.max' => 'El soporte pesa más de 5 MB.',
        ];
    }
}
