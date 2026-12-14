<?php

namespace App\Http\Requests\Customers;

use App\Fiscal\DianCatalog;
use App\Models\Customer;
use App\Services\Fiscal\FiscalBuyerRules;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * La ficha del cliente en el panel. Los datos de facturacion son opcionales al guardar, pero si
 * vienen se validan con las mismas reglas de `FiscalBuyerRules`: el DV contra el NIT, el municipio
 * contra el DANE y las listas de la DIAN.
 */
abstract class SaveCustomerRequest extends FormRequest
{
    /** Las claves fiscales de la ficha (ademas de nombre, correo y direccion, que ya existian). */
    public const FISCAL_KEYS = [
        'check_digit', 'person_type', 'first_names', 'last_names', 'vat_responsible', 'responsibilities',
        'municipality_code', 'postal_code', 'invoice_email',
    ];

    abstract protected function ignoredCustomerId(): ?int;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nit = $this->input('document_type') === 'NIT';
        $number = FiscalBuyerRules::nitDigits((string) $this->input('document_number'));
        $digit = trim((string) $this->input('check_digit'));

        // El DV de un NIT se calcula si no vino. Sin NIT no hay DV. Si el formulario no trae los
        // datos fiscales (el modulo apagado no los pinta), la ficha conserva los suyos.
        if ($nit && $digit === '' && $number !== '') {
            $digit = DianCatalog::checkDigit($number);
        }

        $fields = ['check_digit' => $nit && $digit !== '' ? $digit : null];

        if ($this->has('responsibilities')) {
            $fields['responsibilities'] = array_values(array_filter((array) ($this->input('responsibilities') ?? []), fn ($value) => is_string($value) && $value !== ''));
        }

        $this->merge($fields);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = TenantContext::requireCompanyId();
        $fiscal = FiscalBuyerRules::rules(false);

        return [
            'document_type' => ['required', Rule::in(Customer::DOCUMENT_TYPES)],
            'document_number' => [
                'required', 'string', 'max:40',
                Rule::unique('customers', 'document_number')->ignore($this->ignoredCustomerId())->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'name' => ['required', 'string', 'max:120'],
            'business_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:160'],
            'neighborhood' => ['nullable', 'string', 'max:80'],
            'delivery_notes' => ['nullable', 'string', 'max:160'],
            'credit_enabled' => ['boolean'],
            'credit_limit' => ['required_if:credit_enabled,true', 'integer', 'min:0'],
            'payment_term_id' => ['required_if:credit_enabled,true', 'nullable', 'integer'],
            'is_online_user' => ['boolean'],
            'password' => ['nullable', 'string', 'min:8', 'max:60'],
            'is_active' => ['boolean'],
            // Facturacion electronica: opcional, pero si viene, valida.
            'check_digit' => $fiscal['check_digit'],
            'person_type' => $fiscal['person_type'],
            'first_names' => ['nullable', 'string', 'max:120'],
            'last_names' => ['nullable', 'string', 'max:120'],
            'vat_responsible' => ['nullable', 'boolean'],
            'responsibilities' => ['nullable', 'array'],
            'responsibilities.*' => $fiscal['responsibilities.*'],
            'municipality_code' => ['nullable', 'string', 'size:5', FiscalBuyerRules::municipalityRule()],
            'postal_code' => $fiscal['postal_code'],
            'invoice_email' => ['nullable', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document_number.required' => 'El documento es obligatorio.',
            'document_number.unique' => 'Ya hay un cliente con ese documento.',
            'name.required' => 'El nombre es obligatorio.',
            'credit_limit.required_if' => 'Indica el cupo del cliente.',
            'payment_term_id.required_if' => 'Elige el plazo de pago.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'postal_code.regex' => 'El código postal lleva solo números.',
        ];
    }

    /**
     * Lo que se guarda en la ficha. Sin datos fiscales en el formulario (el modulo apagado no los
     * pinta), no se tocan los que la ficha ya tuviera.
     *
     * @return array<string, mixed>
     */
    public function customerAttributes(): array
    {
        $data = $this->validated();

        foreach (self::FISCAL_KEYS as $key) {
            if (! $this->has($key)) {
                unset($data[$key]);
            }
        }

        if (array_key_exists('responsibilities', $data) && $data['responsibilities'] === []) {
            $data['responsibilities'] = null;
        }

        return $data;
    }
}
