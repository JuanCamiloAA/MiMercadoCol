<?php

namespace App\Http\Requests\Pos;

use App\Fiscal\DianCatalog;
use App\Models\Customer;
use App\Services\Fiscal\FiscalBuyerRules;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * «Datos de facturación» desde la caja: todo lo que pide la DIAN es obligatorio, con las reglas de
 * `FiscalBuyerRules` (las mismas del checkout y de la ficha). Lo comparten crear y completar.
 */
abstract class SavePosFiscalBuyerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('pos.sale.fiscal_buyer') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'document_number' => preg_replace('/[\s.]/', '', (string) $this->input('document_number')),
            'check_digit' => $this->input('document_type') === 'NIT'
                ? ($this->filled('check_digit') ? (string) $this->input('check_digit') : DianCatalog::checkDigit(FiscalBuyerRules::nitDigits((string) $this->input('document_number'))))
                : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = TenantContext::activeCompanyId();
        $rules = FiscalBuyerRules::rules(true);

        $rules['document_type'][] = Rule::in(Customer::DOCUMENT_TYPES);
        $rules['document_number'][] = Rule::unique('customers', 'document_number')
            ->ignore($this->ignoredCustomerId())
            ->where(fn ($query) => $query->where('company_id', $companyId));
        $rules['name'][] = 'max:120';
        $rules['phone'] = ['nullable', 'string', 'max:30'];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document_number.unique' => 'Ya hay un cliente con ese documento: búscalo en la caja.',
            'document_number.regex' => 'El documento lleva solo letras, números y guiones.',
            'name.required_unless' => 'Escribe la razón social.',
            'first_names.required_if' => 'Escribe los nombres.',
            'last_names.required_if' => 'Escribe los apellidos.',
            'check_digit.required_if' => 'Falta el dígito de verificación.',
            'municipality_code.required' => 'Elige el municipio.',
            'responsibilities.min' => 'Marca al menos una responsabilidad (R-99-PN si no tiene ninguna).',
        ];
    }

    /**
     * Lo que se escribe en la ficha: solo datos de facturacion, nunca cupo ni plazos.
     *
     * @return array<string, mixed>
     */
    public function fiscalAttributes(?Customer $current = null): array
    {
        $data = $this->validated();
        $natural = $data['person_type'] === DianCatalog::PERSON_NATURAL;
        $fullName = trim(($data['first_names'] ?? '').' '.($data['last_names'] ?? ''));

        $attributes = [
            'document_type' => $data['document_type'],
            'document_number' => $data['document_number'],
            'check_digit' => $data['document_type'] === 'NIT' ? ($data['check_digit'] ?? null) : null,
            'person_type' => $data['person_type'],
            'first_names' => $natural ? ($data['first_names'] ?? null) : null,
            'last_names' => $natural ? ($data['last_names'] ?? null) : null,
            'business_name' => $natural ? ($current?->business_name) : ($data['name'] ?? null),
            'invoice_email' => $data['email'],
            'address' => $data['address'],
            'municipality_code' => $data['municipality_code'],
            'postal_code' => $data['postal_code'] ?? null,
            'vat_responsible' => (bool) $data['vat_responsible'],
            'responsibilities' => array_values($data['responsibilities']),
        ];

        // El nombre de la ficha solo se llena si esta vacio: puede ser el de siempre en la caja.
        if (! $current || trim((string) $current->name) === '') {
            $attributes['name'] = mb_substr($natural ? $fullName : (string) ($data['name'] ?? ''), 0, 120);
        }

        if (! $current || trim((string) $current->email) === '') {
            $attributes['email'] = $data['email'];
        }

        if (! empty($data['phone']) && (! $current || trim((string) $current->phone) === '')) {
            $attributes['phone'] = $data['phone'];
        }

        return $attributes;
    }

    abstract protected function ignoredCustomerId(): ?int;
}
