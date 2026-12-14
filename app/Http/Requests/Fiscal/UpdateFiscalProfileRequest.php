<?php

namespace App\Http\Requests\Fiscal;

use App\Fiscal\DianCatalog;
use App\Services\Fiscal\FiscalBuyerRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Los datos de la empresa como emisor. El DV se valida con el algoritmo de la DIAN. */
class UpdateFiscalProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'tax_number' => preg_replace('/\D/', '', (string) $this->input('tax_number', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'person_type' => ['required', Rule::in(array_keys(DianCatalog::PERSON_TYPES))],
            'tax_number' => ['required', 'string', 'regex:/^\d{5,15}$/'],
            'check_digit' => ['required', 'string', 'regex:/^\d$/'],
            'vat_responsible' => ['required', 'boolean'],
            'responsibilities' => ['required', 'array', 'min:1'],
            'responsibilities.*' => ['string', Rule::in(array_keys(DianCatalog::RESPONSIBILITIES))],
            'economic_activity' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            'commercial_registration' => ['nullable', 'string', 'max:40'],
            'municipality_code' => ['required', 'string', 'size:5', FiscalBuyerRules::municipalityRule()],
            'address' => ['required', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            // Solo el emisor de la plataforma: no tiene Ajustes > Empresa, se escriben aqui.
            'legal_name' => ['sometimes', 'required', 'string', 'max:160'],
            'trade_name' => ['sometimes', 'required', 'string', 'max:120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $number = (string) $this->input('tax_number');

            if ($number !== '' && (string) $this->input('check_digit') !== DianCatalog::checkDigit($number)) {
                $validator->errors()->add('check_digit', 'El dígito de verificación no corresponde al NIT.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tax_number.regex' => 'Escribe el NIT sin el dígito de verificación, solo números.',
            'economic_activity.regex' => 'La actividad económica es el código CIIU de cuatro dígitos.',
            'postal_code.regex' => 'El código postal tiene seis dígitos.',
            'responsibilities.required' => 'Marca al menos una responsabilidad (si no tienes, «No aplica»).',
        ];
    }
}
