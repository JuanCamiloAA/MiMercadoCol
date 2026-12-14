<?php

namespace App\Http\Requests\Fiscal;

use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalActivation;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Las equivalencias de una cuenta: `mappings[tipo][clave local] = valor en el proveedor`. Solo los
 * tipos que declara su conector; un valor vacio borra la equivalencia.
 */
class UpdateFiscalMappingsRequest extends FormRequest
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
            'account_id' => ['required', 'integer', Rule::exists('fiscal_provider_accounts', 'id')->where('company_id', TenantContext::activeCompanyId())],
            'mappings' => ['present', 'array'],
            'mappings.*' => ['array'],
            'mappings.*.*' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $account = $this->account();
            $connector = $account ? app(FiscalActivation::class)->connector($account) : null;

            if (! $connector) {
                return;
            }

            $declared = array_column($connector->mappings(), 'type');

            foreach (array_keys((array) $this->input('mappings', [])) as $type) {
                if (! in_array($type, $declared, true)) {
                    $validator->errors()->add('mappings', 'Ese conector no pide equivalencias de ese tipo.');
                }
            }
        });
    }

    public function account(): ?FiscalProviderAccount
    {
        return FiscalProviderAccount::query()->withoutGlobalScopes()
            ->where('company_id', TenantContext::activeCompanyId())
            ->find($this->input('account_id'));
    }
}
