<?php

namespace App\Http\Requests\Platform;

use App\Models\MembershipCreditNote;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * La nota credito de una factura de membresia (casi siempre, el retiro de la empresa). El valor de
 * «dias sin usar» y «periodo completo» lo calcula el servidor; solo el «valor a criterio» viaja.
 */
class StoreMembershipCreditNoteRequest extends FormRequest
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
            'mode' => ['required', 'string', Rule::in(MembershipCreditNote::MODES)],
            'amount' => ['required_if:mode,'.MembershipCreditNote::MODE_CUSTOM, 'nullable', 'integer', 'min:1', 'max:999999999'],
            'reason' => ['required', 'string', 'max:255'],
            'cancels_membership' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mode.required' => 'Elige cómo se calcula la nota.',
            'mode.in' => 'Elige cómo se calcula la nota.',
            'amount.required_if' => 'Escribe el valor de la nota.',
            'amount.integer' => 'El valor va en pesos, sin decimales.',
            'amount.min' => 'La nota tiene que ser mayor que cero.',
            'amount.max' => 'Ese valor es demasiado alto.',
            'reason.required' => 'Escribe el motivo: sale en la nota crédito.',
            'reason.max' => 'El motivo es muy largo.',
            'cancels_membership.required' => 'Indica si la empresa deja el plan.',
            'cancels_membership.boolean' => 'Indica si la empresa deja el plan.',
        ];
    }
}
