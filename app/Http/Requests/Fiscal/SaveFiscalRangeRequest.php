<?php

namespace App\Http\Requests\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProviderAccount;
use App\Models\Register;
use App\Models\Store;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Agregar o editar una numeracion. Dos rangos del mismo prefijo y ambiente no se pisan (el numero
 * fiscal es unico en la empresa). Un rango ya usado no cambia de documento, prefijo, ambiente ni
 * inicio, y no se achica por debajo de lo que ya entrego.
 */
class SaveFiscalRangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'prefix' => mb_strtoupper(trim((string) $this->input('prefix', ''))),
            'store_id' => $this->filled('store_id') ? $this->input('store_id') : null,
            'register_id' => $this->filled('register_id') ? $this->input('register_id') : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = TenantContext::activeCompanyId();

        return [
            'environment' => ['required', Rule::in(FiscalProviderAccount::ENVIRONMENTS)],
            'document_type' => ['required', Rule::in(FiscalDocument::TYPES)],
            'store_id' => ['nullable', 'integer', Rule::exists('stores', 'id')->where('company_id', $companyId)],
            'register_id' => ['nullable', 'integer', Rule::exists('registers', 'id')->where('company_id', $companyId)],
            'resolution_number' => ['nullable', 'string', 'max:40'],
            'resolution_date' => ['nullable', 'date'],
            'prefix' => ['present', 'nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]*$/'],
            'from_number' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'to_number' => ['required', 'integer', 'gte:from_number', 'max:999999999999'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'technical_key' => ['nullable', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var FiscalNumberingRange|null $current */
            $current = $this->route('range');
            $companyId = TenantContext::activeCompanyId();

            if ($this->input('register_id')) {
                $register = Register::query()->withoutGlobalScopes()->find($this->input('register_id'));

                if ($register && $this->input('store_id') && (int) $this->input('store_id') !== (int) $register->store_id) {
                    $validator->errors()->add('register_id', 'Esa caja no es de la sede elegida.');
                }
            }

            $overlap = FiscalNumberingRange::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('environment', $this->input('environment'))
                ->where('prefix', (string) $this->input('prefix'))
                ->when($current, fn ($query) => $query->whereKeyNot($current->id))
                ->where('from_number', '<=', (int) $this->input('to_number'))
                ->where('to_number', '>=', (int) $this->input('from_number'))
                ->exists();

            if ($overlap) {
                $validator->errors()->add('from_number', 'Ese rango se cruza con otra numeración del mismo prefijo en ese ambiente.');
            }

            if ($current && ($last = $current->lastUsed()) !== null) {
                foreach (['document_type', 'environment', 'prefix'] as $key) {
                    if ((string) $this->input($key) !== (string) $current->{$key}) {
                        $validator->errors()->add($key, 'Esta numeración ya se usó: no cambia de documento, ambiente ni prefijo. Crea una nueva.');
                    }
                }

                if ((int) $this->input('from_number') !== (int) $current->from_number) {
                    $validator->errors()->add('from_number', 'Esta numeración ya se usó: el número inicial no cambia.');
                }

                if ((int) $this->input('to_number') < $last) {
                    $validator->errors()->add('to_number', "Ya se usó hasta el {$last}: el final no puede quedar por debajo.");
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesToSave(): array
    {
        $data = $this->validated();

        // Con caja, la sede es la de la caja.
        if (! empty($data['register_id'])) {
            $data['store_id'] = Register::query()->withoutGlobalScopes()->whereKey($data['register_id'])->value('store_id');
        }

        if (! empty($data['store_id']) && ! Store::query()->withoutGlobalScopes()->whereKey($data['store_id'])->exists()) {
            $data['store_id'] = null;
        }

        // Una llave tecnica vacia en la edicion conserva la que habia.
        if (($data['technical_key'] ?? null) === null || $data['technical_key'] === '') {
            unset($data['technical_key']);
        }

        $data['prefix'] = (string) ($data['prefix'] ?? '');

        return $data;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prefix.regex' => 'El prefijo solo lleva letras mayúsculas y números.',
            'to_number.gte' => 'El número final no puede ser menor que el inicial.',
            'valid_to.after_or_equal' => 'La vigencia no puede terminar antes de empezar.',
        ];
    }
}
