<?php

namespace App\Http\Requests\Fiscal;

use App\Settings\SettingsSchema;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Los ajustes `einvoicing.*`. Viajan anidados (`{einvoicing: {pos_document}}`): el validador lee
 * `einvoicing.pos_document` como `einvoicing[pos_document]`.
 */
class UpdateFiscalRulesRequest extends FormRequest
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
        return ['einvoicing' => ['required', 'array'], ...SettingsSchema::rulesFor(SettingsSchema::TAB_EINVOICING)];
    }

    /**
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return SettingsSchema::pluck(SettingsSchema::TAB_EINVOICING, $this->validated());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'einvoicing.delivery_code.regex' => 'El código del domicilio solo lleva letras, números, punto, guion y guion bajo.',
        ];
    }
}
