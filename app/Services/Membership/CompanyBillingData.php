<?php

namespace App\Services\Membership;

use App\Fiscal\DianCatalog;
use App\Models\Company;
use App\Services\Fiscal\FiscalActivation;
use App\Services\Fiscal\FiscalBuyerRules;

/**
 * Con que datos le factura la plataforma la membresia a una empresa: los que guardo el super
 * usuario en `companies.billing_data` (claves de `FiscalBuyerRules`), o, mientras no los haya
 * guardado, los de la ficha de la empresa (razon social, NIT, correo, direccion).
 */
class CompanyBillingData
{
    public function __construct(protected FiscalBuyerRules $buyers) {}

    /**
     * @return array<string, mixed>
     */
    public function data(Company $company): array
    {
        $stored = is_array($company->billing_data) ? $company->billing_data : [];

        return $stored !== [] ? [...$this->defaults($company), ...$stored] : $this->defaults($company);
    }

    public function isCustom(Company $company): bool
    {
        return is_array($company->billing_data) && $company->billing_data !== [];
    }

    /**
     * Lo que se sabe de la empresa: persona juridica con NIT, sin municipio ni responsabilidades
     * (esas las confirma el super usuario).
     *
     * @return array<string, mixed>
     */
    public function defaults(Company $company): array
    {
        [$number, $digit] = FiscalActivation::splitTaxId($company->tax_id);

        return [
            'document_type' => 'NIT',
            'document_number' => $number,
            'check_digit' => $digit,
            'person_type' => DianCatalog::PERSON_LEGAL,
            'name' => $company->legal_name ?: $company->name,
            'first_names' => null,
            'last_names' => null,
            'email' => $company->email,
            'phone' => $company->phone,
            'address' => $company->address,
            'municipality_code' => null,
            'postal_code' => null,
            'vat_responsible' => null,
            'responsibilities' => [],
        ];
    }

    /**
     * La foto del adquirente para la factura.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Company $company): array
    {
        return ['company_id' => $company->id, ...$this->buyers->snapshotFrom($this->data($company))];
    }

    /**
     * Lo que le falta, como se le dice a la persona.
     *
     * @return list<string>
     */
    public function missing(Company $company): array
    {
        return array_map(fn (string $key) => FiscalBuyerRules::LABELS[$key], $this->buyers->missingKeysFrom($this->data($company)));
    }

    /**
     * @param  array<string, mixed>  $data  ya validado con `FiscalBuyerRules::rules()`
     */
    public function save(Company $company, array $data): void
    {
        $company->forceFill(['billing_data' => FiscalBuyerRules::normalize($data)])->save();
    }
}
