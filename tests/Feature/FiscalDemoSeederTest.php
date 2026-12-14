<?php

namespace Tests\Feature;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Models\DaneMunicipality;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalActivation;
use Database\Seeders\FiscalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\ReturnsSales;
use Tests\TestCase;

/**
 * La semilla deja la facturacion de la empresa de demostracion lista para ensayar, sin emitir.
 */
class FiscalDemoSeederTest extends TestCase
{
    use CreatesCompanyEnvironment, RefreshDatabase, ReturnsSales;

    public function test_deja_la_empresa_en_preparacion_con_el_conector_de_prueba_y_sin_emitir(): void
    {
        $this->seedEnvironment();
        $this->seedReturnScenario();
        // Como la de demostracion: con direccion en Ajustes > Empresa.
        $this->company->forceFill(['address' => 'Carrera 48 # 32-15, Medellín'])->save();
        $business =$this->makeCustomer(['document_type' => 'NIT', 'document_number' => '900112233', 'name' => 'Tienda Don Jairo', 'email' => 'donjairo@correo.co']);

        $this->seed(FiscalDemoSeeder::class);
        $this->seed(FiscalDemoSeeder::class);

        $profile = FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $activation = app(FiscalActivation::class);

        $this->assertSame(FiscalProfile::STATUS_SETUP, $profile->status);
        $this->assertSame([], $activation->issuerMissing($profile), 'Los datos fiscales de la empresa quedan completos.');
        $this->assertTrue($activation->planAllows((int) $this->company->id), 'El plan de la demostracion recibe el modulo por excepcion.');
        $this->assertFalse($activation->emits((int) $this->company->id));
        $this->assertTrue(DaneMunicipality::known('05001'));
        $this->assertSame('05001', $this->store->fresh()->municipality_code);

        // Una sola cuenta aunque la semilla corra dos veces: probada y en uso, en pruebas.
        $account = FiscalProviderAccount::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $this->assertSame(FakeFiscalProvider::PROVIDER, $account->provider);
        $this->assertSame(FiscalProviderAccount::ENV_TESTING, $account->environment);
        $this->assertNotNull($account->verified_at);
        $this->assertTrue($account->is_current);

        $ranges = FiscalNumberingRange::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->get();
        $this->assertCount(count(FiscalDocument::TYPES), $ranges);
        $this->assertSame([FiscalProviderAccount::ENV_TESTING], $ranges->pluck('environment')->unique()->values()->all());

        $business->refresh();
        $this->assertSame('05001', $business->municipality_code);
        $this->assertSame(DianCatalog::checkDigit('900112233'), $business->check_digit);
        $this->assertSame('donjairo@correo.co', $business->invoice_email);

        // En preparacion nada emite.
        $this->saleOf([[$this->leche, 1]]);
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
    }
}
