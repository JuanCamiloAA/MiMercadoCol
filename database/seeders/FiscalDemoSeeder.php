<?php

namespace Database\Seeders;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Models\Company;
use App\Models\CompanyEntitlement;
use App\Models\Customer;
use App\Models\DaneMunicipality;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Models\Store;
use App\Models\User;
use App\Services\Fiscal\FiscalActivation;
use App\Services\Membership\CompanyEntitlementService;
use App\Services\Membership\EntitlementService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * La facturacion electronica de «La Canasta», lista para ensayar desde la pantalla.
 *
 * Deja el modulo **en preparacion** (`setup`, que no emite): datos fiscales de la empresa, el
 * conector de prueba conectado, probado y en uso en el ambiente de pruebas, una numeracion de
 * pruebas por tipo, los municipios que usa la demostracion y la ficha fiscal de los clientes con
 * NIT. Los documentos de prueba se emiten con «Probar»; activar no se puede, porque el conector de
 * prueba no sirve para produccion. Asi tiene que ser.
 *
 * Va despues de todas las semillas que venden: lo que ya se vendio no se factura, y con el perfil en
 * `setup` tampoco lo que se venda. El plan «Pro» de la demostracion no trae el modulo: se le suma
 * con una excepcion de plan, como lo haria la plataforma.
 *
 * Idempotente: si la empresa ya tiene perfil fiscal, no toca nada.
 */
class FiscalDemoSeeder extends Seeder
{
    /** Los que usa la demostracion. La lista completa la carga `fiscal:import-municipalities`. */
    protected const MUNICIPALITIES = [
        ['05001', 'Medellín', '05', 'Antioquia'],
        ['05088', 'Bello', '05', 'Antioquia'],
        ['05266', 'Envigado', '05', 'Antioquia'],
        ['05360', 'Itagüí', '05', 'Antioquia'],
        ['05631', 'Sabaneta', '05', 'Antioquia'],
        ['11001', 'Bogotá, D.C.', '11', 'Bogotá, D.C.'],
        ['76001', 'Cali', '76', 'Valle del Cauca'],
    ];

    /** Prefijos de la numeracion de pruebas: distintos de los que tendra la de produccion. */
    protected const TEST_PREFIXES = [
        FiscalDocument::TYPE_POS => 'PPOS',
        FiscalDocument::TYPE_INVOICE => 'PFE',
        FiscalDocument::TYPE_CREDIT_NOTE => 'PNC',
        FiscalDocument::TYPE_POS_ADJUSTMENT => 'PNA',
    ];

    protected const CITY = '05001';

    public function run(): void
    {
        // La primera empresa es la de demostracion (`CompanySeeder`).
        $company = Company::query()->orderBy('id')->first();

        if (! $company || FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            return;
        }

        $admin = User::query()->where('company_id', $company->id)->where('email', 'admin@lacanasta.co')->first()
            ?? User::query()->where('company_id', $company->id)->orderBy('id')->first();
        // La excepcion de plan la firma el super usuario (`UserSeeder`), como en Plataforma > Empresas.
        $super = User::query()->whereNull('company_id')->where('email', 'super@lacanasta.co')->first();

        if (! $admin) {
            return;
        }

        // Todo o nada: con el perfil a medias, volver a correrla no lo arreglaria (ya habria perfil).
        DB::transaction(fn () => $this->prepare($company, $admin, $super ?? $admin));
    }

    protected function prepare(Company $company, User $admin, User $signer): void
    {
        $this->municipalities();
        $this->grantModule($company, $signer);

        $activation = app(FiscalActivation::class);
        $profile = $activation->start($company, $admin);

        // El NIT sale de Ajustes > Empresa, pero el DV se calcula: el de la demostracion no es el que
        // da el algoritmo de la DIAN, y con uno invalido la lista de requisitos no deja avanzar.
        $profile->forceFill([
            'check_digit' => DianCatalog::checkDigit((string) $profile->tax_number),
            'vat_responsible' => true,
            'responsibilities' => ['R-99-PN'],
            // Comercio al por menor en establecimientos no especializados, con surtido de alimentos.
            'economic_activity' => '4711',
            'municipality_code' => self::CITY,
            'email' => 'facturacion@lacanasta.co',
            // Sin direccion en Ajustes > Empresa, la de la primera sede.
            'address' => $profile->address ?: Store::query()->withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->value('address'),
        ])->save();

        // Todas las sedes de la demostracion estan en Medellin.
        Store::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('municipality_code')
            ->update(['municipality_code' => self::CITY]);

        $this->testAccount($company, $admin, $activation);
        $this->testRanges($company, $admin);
        $this->businessCustomers($company);

        $activation->forget((int) $company->id);
    }

    protected function municipalities(): void
    {
        // `insertOrIgnore`: si ya se cargo la DIVIPOLA completa, manda lo cargado.
        DaneMunicipality::query()->insertOrIgnore(array_map(
            fn (array $row) => array_combine(['code', 'name', 'department_code', 'department_name'], $row),
            self::MUNICIPALITIES,
        ));
    }

    protected function grantModule(Company $company, User $user): void
    {
        $granted = CompanyEntitlement::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('node', 'einvoicing.*')
            ->where('effect', CompanyEntitlement::EFFECT_GRANT)
            ->exists();

        if (! $granted) {
            app(CompanyEntitlementService::class)->addException($company, [
                'node' => 'einvoicing.*',
                'effect' => CompanyEntitlement::EFFECT_GRANT,
                'reason' => 'Demostración de facturación electrónica.',
            ], $user);
        }

        app(EntitlementService::class)->forget();
    }

    /** El conector de prueba, probado con su propio `test()` y marcado «en uso», como en la pantalla. */
    protected function testAccount(Company $company, User $admin, FiscalActivation $activation): void
    {
        $account = FiscalProviderAccount::query()->withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'provider' => FakeFiscalProvider::PROVIDER,
            'environment' => FiscalProviderAccount::ENV_TESTING,
            'label' => 'Conector de prueba',
            // Como lo guarda la pantalla: los interruptores van como '1' o '0'.
            'public_fields' => ['behavior' => FakeFiscalProvider::BEHAVIOR_ACCEPT, 'own_numbering' => '0'],
            'secret_fields' => [],
            'is_current' => false,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);

        $result = $activation->connector($account)?->test($account);
        $account->forceFill(['verified_at' => $result?->ok ? now() : null, 'last_error' => $result?->ok ? null : $result?->message])->save();

        if ($result?->ok) {
            $activation->useAccount($account);
        }
    }

    /** Una numeracion de pruebas por tipo, para toda la empresa (sin sede ni caja). */
    protected function testRanges(Company $company, User $admin): void
    {
        foreach (self::TEST_PREFIXES as $type => $prefix) {
            FiscalNumberingRange::query()->withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'environment' => FiscalProviderAccount::ENV_TESTING,
                'document_type' => $type,
                'resolution_number' => '18760000001',
                'resolution_date' => now()->subMonth()->toDateString(),
                'prefix' => $prefix,
                'from_number' => 1,
                'to_number' => 5000,
                'valid_from' => now()->subMonth()->toDateString(),
                'valid_to' => now()->addYears(2)->toDateString(),
                'is_active' => true,
                'created_by_user_id' => $admin->id,
            ]);
        }
    }

    /**
     * Los clientes con NIT quedan listos para facturarles a su nombre. Solo se llena lo vacio: lo que
     * alguien ya escribio en la ficha se respeta.
     */
    protected function businessCustomers(Company $company): void
    {
        Customer::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('document_type', 'NIT')
            ->whereNull('municipality_code')
            ->get()
            ->each(function (Customer $customer) {
                $number = preg_replace('/\D/', '', (string) $customer->document_number);

                $customer->forceFill([
                    'person_type' => DianCatalog::PERSON_LEGAL,
                    'check_digit' => $customer->check_digit ?: DianCatalog::checkDigit($number),
                    'vat_responsible' => $customer->vat_responsible ?? true,
                    'responsibilities' => $customer->responsibilities ?: ['R-99-PN'],
                    'municipality_code' => self::CITY,
                    'invoice_email' => $customer->invoice_email ?: $customer->email,
                ])->save();
            });
    }
}
