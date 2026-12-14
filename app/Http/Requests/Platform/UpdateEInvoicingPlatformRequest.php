<?php

namespace App\Http\Requests\Platform;

use App\Fiscal\Providers\FiscalProviderRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Plataforma > Facturación electrónica: los conectores que pueden usar las empresas y la UVT. */
class UpdateEInvoicingPlatformRequest extends FormRequest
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
            'providers' => ['present', 'array'],
            'providers.*' => ['string', 'distinct', Rule::in(app(FiscalProviderRegistry::class)->providers())],
            'uvt_value' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'uvt_year' => ['nullable', 'required_with:uvt_value', 'integer', 'min:2000', 'max:2100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'uvt_value.integer' => 'La UVT va en pesos, sin decimales.',
            'uvt_year.required_with' => 'Di de qué año es la UVT.',
        ];
    }
}
