<?php

namespace App\Http\Requests\Fiscal;

use App\Fiscal\Providers\FakeFiscalProvider;
use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Http\Requests\Fiscal\Concerns\ReadsProviderFields;
use App\Models\FiscalProviderAccount;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Conectar una cuenta del proveedor tecnologico (o del conector de prueba). */
class StoreFiscalAccountRequest extends FormRequest
{
    use ReadsProviderFields;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = TenantContext::activeCompanyId();

        return [
            'provider' => ['required', 'string', Rule::in(app(FiscalProviderRegistry::class)->enabled())],
            'environment' => [
                'required', Rule::in(FiscalProviderAccount::ENVIRONMENTS),
                Rule::unique('fiscal_provider_accounts', 'environment')->where(fn ($query) => $query->where('company_id', $companyId)->where('provider', $this->input('provider'))),
            ],
            'label' => ['nullable', 'string', 'max:80'],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $provider = (string) $this->input('provider');

            if ($provider === FakeFiscalProvider::PROVIDER && $this->input('environment') !== FiscalProviderAccount::ENV_TESTING) {
                $validator->errors()->add('environment', 'El conector de prueba solo se usa en el ambiente de pruebas.');
            }

            $this->checkFields($validator, $provider, (array) ($this->input('fields') ?? []), true);
        });
    }

    /**
     * @return array{public: array<string, string>, secret: array<string, string>}
     */
    public function providerKeys(): array
    {
        return $this->splitFields((string) $this->validated('provider'), (array) ($this->input('fields') ?? []));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.in' => 'Ese conector no está disponible.',
            'environment.unique' => 'Ya hay una cuenta de ese conector en ese ambiente.',
        ];
    }
}
