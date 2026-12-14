<?php

namespace App\Http\Requests\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * «Enviar prueba»: siempre con una cuenta del ambiente de pruebas; de una venta real (sin tocarla)
 * o de la venta de ejemplo; una nota, sobre una prueba aceptada.
 */
class StoreFiscalTestRequest extends FormRequest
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
        $companyId = TenantContext::activeCompanyId();

        return [
            'account_id' => [
                'required', 'integer',
                Rule::exists('fiscal_provider_accounts', 'id')->where('company_id', $companyId)->where('environment', FiscalProviderAccount::ENV_TESTING),
            ],
            'document_type' => ['required', Rule::in(FiscalDocument::TYPES)],
            'sale_id' => ['nullable', 'integer', Rule::exists('sales', 'id')->where('company_id', $companyId)],
            'corrects_id' => [
                Rule::requiredIf(fn () => in_array($this->input('document_type'), [FiscalDocument::TYPE_CREDIT_NOTE, FiscalDocument::TYPE_POS_ADJUSTMENT], true)),
                'nullable', 'integer',
                Rule::exists('fiscal_documents', 'id')->where('company_id', $companyId)->where('is_test', true)->where('status', FiscalDocument::STATUS_ACCEPTED),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'account_id.exists' => 'Las pruebas se envían con una cuenta del ambiente de pruebas.',
            'corrects_id.required' => 'Elige la prueba aceptada que corrige esta nota.',
            'corrects_id.exists' => 'Elige una prueba aceptada.',
        ];
    }
}
