<?php

namespace App\Http\Requests\Platform;

use App\Fiscal\DianCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** La constancia de que se devolvio lo que una nota credito dejo por devolver. */
class RecordMembershipRefundRequest extends FormRequest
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
            'means' => ['required', 'string', Rule::in(array_map('strval', array_keys(DianCatalog::PAYMENT_MEANS)))],
            'reference' => ['nullable', 'string', 'max:80'],
            'refunded_on' => ['required', 'date', 'before_or_equal:today'],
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
            'means.required' => 'Elige el medio con que se devolvió.',
            'means.in' => 'Elige un medio de la lista.',
            'reference.max' => 'La referencia es muy larga.',
            'refunded_on.required' => 'Escribe la fecha de la devolución.',
            'refunded_on.date' => 'Esa fecha no es válida.',
            'refunded_on.before_or_equal' => 'La devolución no puede tener fecha futura.',
            'note.max' => 'La nota es muy larga.',
            'receipt.file' => 'El soporte tiene que ser un archivo.',
            'receipt.mimes' => 'El soporte va en PDF o imagen (JPG, PNG, WebP).',
            'receipt.max' => 'El soporte pesa más de 5 MB.',
        ];
    }
}
