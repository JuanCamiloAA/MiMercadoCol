<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Models\Customer;
use App\Models\DaneMunicipality;
use Closure;

/**
 * «¿Se le puede facturar a este cliente?», en un solo lugar: la caja, el checkout, el pedido del
 * panel y el constructor del documento preguntan aqui.
 *
 * Los datos viajan con las mismas claves en todas partes (`document_type`, `document_number`,
 * `check_digit`, `person_type`, `name`, `first_names`, `last_names`, `email`, `phone`, `address`,
 * `municipality_code`, `postal_code`, `vat_responsible`, `responsibilities`).
 */
class FiscalBuyerRules
{
    /** Lo que falta, como se le dice a la persona. */
    public const LABELS = [
        'customer' => 'Un cliente identificado',
        'document_type' => 'Tipo de documento',
        'document_number' => 'Número de documento',
        'check_digit' => 'Dígito de verificación',
        'person_type' => 'Tipo de persona',
        'name' => 'Razón social',
        'full_name' => 'Nombres y apellidos',
        'email' => 'Correo',
        'address' => 'Dirección',
        'municipality_code' => 'Municipio',
        'vat_responsible' => 'Responsable de IVA',
        'responsibilities' => 'Responsabilidades fiscales',
    ];

    /**
     * Lo que le falta a la ficha del cliente para facturarle a su nombre (claves de `LABELS`).
     *
     * @return list<string>
     */
    public function missingKeys(?Customer $customer): array
    {
        if (! $customer || $customer->isGenericConsumer()) {
            return ['customer'];
        }

        return $this->missingKeysFrom($this->dataFrom($customer));
    }

    /**
     * @return list<string>
     */
    public function missing(?Customer $customer): array
    {
        return array_map(fn (string $key) => self::LABELS[$key], $this->missingKeys($customer));
    }

    public function isReady(?Customer $customer): bool
    {
        return $this->missingKeys($customer) === [];
    }

    /**
     * Lo mismo, sobre los datos sueltos (la foto de un pedido).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function missingKeysFrom(array $data): array
    {
        $missing = [];
        $type = (string) ($data['document_type'] ?? '');
        $number = trim((string) ($data['document_number'] ?? ''));

        if (! array_key_exists($type, DianCatalog::ID_TYPES)) {
            $missing[] = 'document_type';
        }

        if ($number === '' || preg_match('/^2{9,}$/', $number)) {
            $missing[] = 'document_number';
        }

        if ($type === 'NIT' && $number !== '' && (string) ($data['check_digit'] ?? '') !== DianCatalog::checkDigit(self::nitDigits($number))) {
            $missing[] = 'check_digit';
        }

        $person = (string) ($data['person_type'] ?? '');

        if (! array_key_exists($person, DianCatalog::PERSON_TYPES)) {
            $missing[] = 'person_type';
        }

        if ($person === DianCatalog::PERSON_NATURAL) {
            if (trim((string) ($data['first_names'] ?? '')) === '' || trim((string) ($data['last_names'] ?? '')) === '') {
                $missing[] = 'full_name';
            }
        } elseif (trim((string) ($data['name'] ?? '')) === '') {
            $missing[] = 'name';
        }

        if (! filter_var((string) ($data['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'email';
        }

        if (trim((string) ($data['address'] ?? '')) === '') {
            $missing[] = 'address';
        }

        if (! DaneMunicipality::known(isset($data['municipality_code']) ? (string) $data['municipality_code'] : null)) {
            $missing[] = 'municipality_code';
        }

        if (! isset($data['vat_responsible']) || ! is_bool($data['vat_responsible'])) {
            $missing[] = 'vat_responsible';
        }

        $responsibilities = $data['responsibilities'] ?? null;

        if (! is_array($responsibilities) || $responsibilities === [] || array_diff($responsibilities, array_keys(DianCatalog::RESPONSIBILITIES)) !== []) {
            $missing[] = 'responsibilities';
        }

        return $missing;
    }

    /**
     * Los datos de facturacion de la ficha, con las claves comunes.
     *
     * @return array<string, mixed>
     */
    public function dataFrom(Customer $customer): array
    {
        $legal = $customer->person_type !== DianCatalog::PERSON_NATURAL;

        return [
            'document_type' => $customer->document_type,
            'document_number' => $customer->document_number,
            'check_digit' => $customer->check_digit,
            'person_type' => $customer->person_type,
            'name' => $legal ? ($customer->business_name ?: $customer->name) : $customer->name,
            'first_names' => $customer->first_names,
            'last_names' => $customer->last_names,
            'email' => $customer->invoice_email ?: $customer->email,
            'phone' => $customer->phone,
            'address' => $customer->address,
            'municipality_code' => $customer->municipality_code,
            'postal_code' => $customer->postal_code,
            'vat_responsible' => $customer->vat_responsible,
            'responsibilities' => $customer->responsibilities,
        ];
    }

    /**
     * La foto del adquirente para el documento.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Customer $customer): array
    {
        if ($customer->isGenericConsumer()) {
            return self::finalConsumer();
        }

        return ['customer_id' => $customer->id, ...$this->snapshotFrom($this->dataFrom($customer))];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function snapshotFrom(array $data): array
    {
        $type = (string) ($data['document_type'] ?? '');
        $person = (string) ($data['person_type'] ?? '');
        $code = isset($data['municipality_code']) ? (string) $data['municipality_code'] : null;
        $municipality = $code ? DaneMunicipality::query()->find($code) : null;
        $natural = $person === DianCatalog::PERSON_NATURAL;
        $fullName = trim(trim((string) ($data['first_names'] ?? '')).' '.trim((string) ($data['last_names'] ?? '')));

        return [
            'final_consumer' => false,
            'id_type' => $type,
            'id_type_dian' => DianCatalog::ID_TYPES[$type] ?? null,
            'id_number' => $type === 'NIT' ? self::nitDigits((string) ($data['document_number'] ?? '')) : trim((string) ($data['document_number'] ?? '')),
            'check_digit' => $type === 'NIT' ? ($data['check_digit'] ?? null) : null,
            'person_type' => $person ?: null,
            'person_type_dian' => DianCatalog::PERSON_TYPES[$person] ?? null,
            'name' => $natural && $fullName !== '' ? $fullName : trim((string) ($data['name'] ?? '')),
            'first_names' => $natural ? ($data['first_names'] ?? null) : null,
            'last_names' => $natural ? ($data['last_names'] ?? null) : null,
            'vat_responsible' => isset($data['vat_responsible']) ? (bool) $data['vat_responsible'] : null,
            'responsibilities' => array_values((array) ($data['responsibilities'] ?? [])),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'municipality' => $municipality ? [
                'code' => $municipality->code,
                'name' => $municipality->name,
                'department_code' => $municipality->department_code,
                'department_name' => $municipality->department_name,
            ] : null,
            'postal_code' => $data['postal_code'] ?? null,
        ];
    }

    /**
     * El consumidor final: asi se presenta el cliente generico, se llame como se llame su ficha, y
     * nunca se le escribe.
     *
     * @return array<string, mixed>
     */
    public static function finalConsumer(): array
    {
        return ['final_consumer' => true, ...DianCatalog::FINAL_CONSUMER];
    }

    /**
     * Reglas de validacion de los datos de facturacion.
     *
     * Con `$complete`, todo lo que pide la DIAN es obligatorio (la caja que factura a un cliente,
     * el checkout con factura). Sin, es opcional pero lo que venga se valida (la ficha del cliente).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $complete = true, string $prefix = ''): array
    {
        $required = $complete ? 'required' : 'nullable';
        $p = fn (string $key) => $prefix.$key;

        return [
            $p('document_type') => [$complete ? 'required' : 'sometimes', 'string', 'in:'.implode(',', array_keys(DianCatalog::ID_TYPES))],
            $p('document_number') => [$complete ? 'required' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            $p('check_digit') => [$complete ? 'required_if:'.$p('document_type').',NIT' : 'nullable', 'nullable', 'string', 'size:1', 'regex:/^\d$/', self::checkDigitRule($prefix)],
            $p('person_type') => [$required, 'string', 'in:'.implode(',', array_keys(DianCatalog::PERSON_TYPES))],
            $p('name') => [$complete ? 'required_unless:'.$p('person_type').','.DianCatalog::PERSON_NATURAL : 'nullable', 'nullable', 'string', 'max:255'],
            $p('first_names') => [$complete ? 'required_if:'.$p('person_type').','.DianCatalog::PERSON_NATURAL : 'nullable', 'nullable', 'string', 'max:120'],
            $p('last_names') => [$complete ? 'required_if:'.$p('person_type').','.DianCatalog::PERSON_NATURAL : 'nullable', 'nullable', 'string', 'max:120'],
            $p('email') => [$required, 'email', 'max:255'],
            $p('phone') => ['nullable', 'string', 'max:40'],
            $p('address') => [$required, 'string', 'max:255'],
            $p('municipality_code') => [$required, 'string', 'size:5', self::municipalityRule()],
            $p('postal_code') => ['nullable', 'string', 'max:10', 'regex:/^\d+$/'],
            $p('vat_responsible') => [$required, 'boolean'],
            $p('responsibilities') => [$required, 'array', $complete ? 'min:1' : 'min:0'],
            $p('responsibilities').'.*' => ['string', 'in:'.implode(',', array_keys(DianCatalog::RESPONSIBILITIES))],
        ];
    }

    /**
     * Los mensajes de `rules()`. Sin traducciones de validacion en `lang/es`, una regla sin mensaje
     * propio le mostraria al cliente la clave cruda (`validation.email`).
     *
     * @return array<string, string>
     */
    public static function messages(string $prefix = ''): array
    {
        $p = fn (string $key) => $prefix.$key;

        return [
            $p('document_type').'.required' => 'Elige el tipo de documento.',
            $p('document_type').'.in' => 'Elige un tipo de documento de la lista.',
            $p('document_number').'.required' => 'Escribe el número de documento.',
            $p('document_number').'.max' => 'El documento tiene como máximo 20 caracteres.',
            $p('document_number').'.regex' => 'El documento lleva solo letras, números y guiones.',
            $p('check_digit').'.required_if' => 'Falta el dígito de verificación.',
            $p('check_digit').'.size' => 'El dígito de verificación es un solo número.',
            $p('check_digit').'.regex' => 'El dígito de verificación es un solo número.',
            $p('person_type').'.required' => 'Elige el tipo de persona.',
            $p('person_type').'.in' => 'Elige el tipo de persona.',
            $p('name').'.required_unless' => 'Escribe la razón social.',
            $p('name').'.max' => 'La razón social es muy larga.',
            $p('first_names').'.required_if' => 'Escribe los nombres.',
            $p('first_names').'.max' => 'Los nombres son muy largos.',
            $p('last_names').'.required_if' => 'Escribe los apellidos.',
            $p('last_names').'.max' => 'Los apellidos son muy largos.',
            $p('email').'.required' => 'Escribe el correo donde llega la factura.',
            $p('email').'.email' => 'Ese correo no es válido.',
            $p('email').'.max' => 'El correo es muy largo.',
            $p('phone').'.max' => 'El teléfono es muy largo.',
            $p('address').'.required' => 'Escribe la dirección.',
            $p('address').'.max' => 'La dirección es muy larga.',
            $p('municipality_code').'.required' => 'Elige el municipio.',
            $p('municipality_code').'.size' => 'Elige el municipio de la lista.',
            $p('postal_code').'.max' => 'El código postal es muy largo.',
            $p('postal_code').'.regex' => 'El código postal lleva solo números.',
            $p('vat_responsible').'.required' => 'Indica si es responsable de IVA.',
            $p('vat_responsible').'.boolean' => 'Indica si es responsable de IVA.',
            $p('responsibilities').'.required' => 'Marca al menos una responsabilidad (R-99-PN si no tiene ninguna).',
            $p('responsibilities').'.array' => 'Marca al menos una responsabilidad (R-99-PN si no tiene ninguna).',
            $p('responsibilities').'.min' => 'Marca al menos una responsabilidad (R-99-PN si no tiene ninguna).',
            $p('responsibilities').'.*.in' => 'Esa responsabilidad no está en la lista.',
        ];
    }

    /**
     * Los datos ya validados, con las claves comunes y sin sobrantes: la foto que guarda un pedido
     * (`orders.invoice_data`). El NIT va sin puntos ni DV; a la persona natural el nombre se le arma
     * con nombres y apellidos.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        $text = function (string $key) use ($data): ?string {
            $value = trim((string) ($data[$key] ?? ''));

            return $value === '' ? null : $value;
        };

        $type = (string) ($data['document_type'] ?? '');
        $nit = $type === 'NIT';
        $natural = ($data['person_type'] ?? null) === DianCatalog::PERSON_NATURAL;
        $number = (string) ($data['document_number'] ?? '');
        $fullName = trim(($text('first_names') ?? '').' '.($text('last_names') ?? ''));

        return [
            'document_type' => $type,
            'document_number' => $nit ? self::nitDigits($number) : (preg_replace('/[\s.]/', '', $number) ?? ''),
            'check_digit' => $nit ? DianCatalog::checkDigit(self::nitDigits($number)) : null,
            'person_type' => $text('person_type'),
            'name' => $natural && $fullName !== '' ? $fullName : $text('name'),
            'first_names' => $natural ? $text('first_names') : null,
            'last_names' => $natural ? $text('last_names') : null,
            'email' => $text('email'),
            'phone' => $text('phone'),
            'address' => $text('address'),
            'municipality_code' => $text('municipality_code'),
            'postal_code' => $text('postal_code'),
            'vat_responsible' => (bool) ($data['vat_responsible'] ?? false),
            'responsibilities' => array_values(array_unique(array_map('strval', (array) ($data['responsibilities'] ?? [])))),
        ];
    }

    /**
     * Los digitos del NIT sin el DV: `900.111.222-3` → `900111222`. Hay fichas viejas que guardaron
     * el DV pegado con guion; sin quitarlo, el DV se calcularia sobre diez digitos.
     */
    public static function nitDigits(string $number): string
    {
        return preg_replace('/\D/', '', explode('-', trim($number), 2)[0]) ?? '';
    }

    /** El DV tiene que ser el del NIT (si el tipo es NIT). */
    public static function checkDigitRule(string $prefix = ''): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($prefix) {
            $data = request()->all();
            $type = data_get($data, rtrim($prefix, '.') === '' ? 'document_type' : rtrim($prefix, '.').'.document_type');
            $number = (string) data_get($data, rtrim($prefix, '.') === '' ? 'document_number' : rtrim($prefix, '.').'.document_number', '');

            if ($type === 'NIT' && $value !== null && $value !== '' && (string) $value !== DianCatalog::checkDigit(self::nitDigits($number))) {
                $fail('El dígito de verificación no corresponde al NIT.');
            }
        };
    }

    public static function municipalityRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if ($value !== null && $value !== '' && ! DaneMunicipality::known((string) $value)) {
                $fail('Ese municipio no existe en la lista del DANE.');
            }
        };
    }
}
