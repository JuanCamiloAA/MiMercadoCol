<?php

namespace App\Http\Requests\Fiscal;

use App\Http\Requests\Fiscal\Concerns\ReadsProviderFields;
use App\Models\FiscalProviderAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Cambiar las llaves de una cuenta. Las secretas nunca se leen: se reemplazan, y vacias quieren
 * decir «la dejo como esta».
 */
class UpdateFiscalAccountRequest extends FormRequest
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
        return [
            'label' => ['nullable', 'string', 'max:80'],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $account = $this->route('account');

            if ($account instanceof FiscalProviderAccount) {
                $this->checkFields($validator, $account->provider, (array) ($this->input('fields') ?? []), false);
            }
        });
    }

    /**
     * @return array{public: array<string, string>, secret: array<string, string>}
     */
    public function providerKeys(FiscalProviderAccount $account): array
    {
        return $this->splitFields($account->provider, (array) ($this->input('fields') ?? []), (array) ($account->secret_fields ?? []));
    }
}
