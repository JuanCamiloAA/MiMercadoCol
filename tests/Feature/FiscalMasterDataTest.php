<?php

namespace Tests\Feature;

use App\Fiscal\VatTreatment;
use App\Imports\CustomerImport;
use App\Imports\ProductImport;
use App\Imports\ServiceImport;
use App\Models\Customer;
use App\Models\FiscalProfile;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\Service;
use App\Models\User;
use App\Services\Fiscal\FiscalActivation;
use App\Services\ProductAttributeCatalog;
use App\Services\MasterImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * Los datos maestros que necesita la factura: la ficha fiscal del cliente (pantalla e importacion),
 * el IVA exento o excluido de articulos y servicios, el medio DIAN de cada medio de pago y el
 * municipio de la sede. Con el modulo apagado nada de esto estorba ni borra lo que habia.
 */
class FiscalMasterDataTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->seedMunicipalities();
        $this->admin = $this->makeUser('admin');
    }

    protected function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession($this->withActiveStore());
    }

    /** @return array<string, mixed> */
    protected function company(array $overrides = []): array
    {
        return [
            'document_type' => 'NIT',
            'document_number' => '800197268',
            'name' => 'Distribuidora Andina SAS',
            'email' => 'compras@andina.co',
            'credit_enabled' => false,
            'credit_limit' => 0,
            'is_active' => true,
            ...$overrides,
        ];
    }

    // ---- Clientes ----------------------------------------------------------------------------

    public function test_la_ficha_calcula_el_dv_y_valida_el_municipio(): void
    {
        $this->asAdmin()->post(route('customers.store'), $this->company(['municipality_code' => '99999']))
            ->assertSessionHasErrors('municipality_code');
        $this->asAdmin()->post(route('customers.store'), $this->company(['check_digit' => '5']))
            ->assertSessionHasErrors('check_digit');

        $this->asAdmin()->post(route('customers.store'), $this->company([
            'person_type' => 'legal',
            'vat_responsible' => true,
            'responsibilities' => ['O-13', ''],
            'municipality_code' => '05001',
            'postal_code' => '050021',
            'invoice_email' => 'facturas@andina.co',
        ]))->assertSessionHasNoErrors();

        $customer = Customer::query()->withoutGlobalScopes()->where('document_number', '800197268')->sole();
        $this->assertSame('4', $customer->check_digit);
        $this->assertSame('05001', $customer->municipality_code);
        $this->assertSame(['O-13'], $customer->responsibilities);
        $this->assertSame('facturas@andina.co', $customer->invoice_email);

        // Una cedula no lleva DV, aunque el formulario mande uno.
        $this->asAdmin()->post(route('customers.store'), ['document_type' => 'CC', 'document_number' => '43112233', 'name' => 'Luz Marina', 'check_digit' => '7', 'credit_enabled' => false, 'credit_limit' => 0])
            ->assertSessionHasNoErrors();
        $this->assertNull(Customer::query()->withoutGlobalScopes()->where('document_number', '43112233')->sole()->check_digit);
    }

    public function test_sin_los_campos_fiscales_la_ficha_conserva_los_suyos(): void
    {
        $customer = $this->makeCustomer([
            'document_type' => 'NIT', 'document_number' => '800197268', 'check_digit' => '4',
            'person_type' => 'legal', 'municipality_code' => '05001', 'responsibilities' => ['O-13'],
            'invoice_email' => 'facturas@andina.co',
        ]);

        // Asi guarda el formulario con el modulo apagado: sin las claves fiscales.
        $this->asAdmin()->put(route('customers.update', $customer), $this->company(['name' => 'Andina Distribuciones']))
            ->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('Andina Distribuciones', $customer->name);
        $this->assertSame('05001', $customer->municipality_code);
        $this->assertSame(['O-13'], $customer->responsibilities);
        $this->assertSame('facturas@andina.co', $customer->invoice_email);
        $this->assertSame('legal', $customer->person_type);
    }

    public function test_la_ficha_del_cliente_dice_que_le_falta_para_facturar(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);
        $customer = $this->makeCustomer(['document_type' => 'NIT', 'document_number' => '800197268']);

        $this->asAdmin()->get(route('customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customers/Show')
                ->has('personTypes')
                ->where('fiscalMissing', fn ($missing) => count($missing) > 0));
    }

    public function test_importar_clientes_con_sus_datos_de_facturacion(): void
    {
        $result = $this->importCustomers([
            ['800197268', 'NIT', 'Distribuidora Andina SAS', '', 'compras@andina.co', 'Cra 50 # 10-20', '', '0', '', '', 'jurídica', '', '', 'Sí', 'O-13 O-15', '5001', '050021', 'facturas@andina.co'],
            ['43112233', 'CC', 'Luz Marina Agudelo', '', '', '', '', '0', '', '', 'natural', 'Luz Marina', 'Agudelo', 'No', 'R-99-PN', '11001', '', ''],
            ['900111222', 'NIT', 'DV errado', '', '', '', '', '0', '', '9', '', '', '', '', '', '', '', ''],
            ['900333444', 'NIT', 'Municipio raro', '', '', '', '', '0', '', '', '', '', '', '', '', '99999', '', ''],
            ['900555666', 'NIT', 'Responsabilidad rara', '', '', '', '', '0', '', '', '', '', '', '', 'X-99', '', '', ''],
        ]);

        $this->assertSame(2, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $reasons = json_encode($result['failures'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('no corresponde al NIT 900111222', $reasons);
        $this->assertStringContainsString('no está en la lista del DANE', $reasons);
        $this->assertStringContainsString('responsabilidad desconocida: X-99', $reasons);

        $andina = Customer::query()->withoutGlobalScopes()->where('document_number', '800197268')->sole();
        $this->assertSame('4', $andina->check_digit);
        $this->assertSame('legal', $andina->person_type);
        // Excel se comio el cero: 5001 es Medellin.
        $this->assertSame('05001', $andina->municipality_code);
        $this->assertSame(['O-13', 'O-15'], $andina->responsibilities);
        $this->assertTrue((bool) $andina->vat_responsible);

        $luz = Customer::query()->withoutGlobalScopes()->where('document_number', '43112233')->sole();
        $this->assertSame('natural', $luz->person_type);
        $this->assertSame('Agudelo', $luz->last_names);
        $this->assertNull($luz->check_digit);

        // Volver a importar con las celdas vacias no borra lo que ya tenia.
        $this->importCustomers([['800197268', 'NIT', 'Distribuidora Andina SAS', '', '', '', '', '0', '', '', '', '', '', '', '', '', '', '']]);
        $this->assertSame('05001', $andina->fresh()->municipality_code);
    }

    // ---- IVA exento o excluido ---------------------------------------------------------------

    public function test_el_articulo_distingue_exento_de_excluido(): void
    {
        $base = [
            'category_id' => $this->makeProduct()->category_id,
            'name' => 'Arepa blanca',
            'sku' => 'ARE-001',
            'unit' => 'pack',
            'cost' => 1500,
            'price' => 2500,
            'min_stock' => 0,
        ];

        $this->asAdmin()->post(route('products.store'), $base + ['tax_rate' => 19, 'vat_treatment' => 'excluded'])
            ->assertSessionHasErrors('vat_treatment');
        $this->asAdmin()->post(route('products.store'), $base + ['tax_rate' => 0, 'vat_treatment' => 'taxed'])
            ->assertSessionHasErrors('vat_treatment');
        $this->asAdmin()->post(route('products.store'), $base + ['tax_rate' => 0, 'vat_treatment' => 'excluded'])
            ->assertSessionHasNoErrors();

        $arepa = Product::query()->withoutGlobalScopes()->where('sku', 'ARE-001')->sole();
        $this->assertSame(VatTreatment::EXCLUDED, $arepa->vat_treatment);

        // Un formulario viejo sin el tratamiento: al 0 % queda exento, como antes.
        $this->asAdmin()->post(route('products.store'), ['sku' => 'ARE-002', 'tax_rate' => 0] + $base)->assertSessionHasNoErrors();
        $this->assertSame(VatTreatment::EXEMPT, Product::query()->withoutGlobalScopes()->where('sku', 'ARE-002')->sole()->vat_treatment);

        // Subir la tarifa lo vuelve gravado aunque nadie diga el tratamiento.
        $arepa->update(['tax_rate' => 5]);
        $this->assertSame(VatTreatment::TAXED, $arepa->fresh()->vat_treatment);
    }

    public function test_el_listado_filtra_por_iva_y_el_formulario_trae_las_opciones(): void
    {
        $this->makeProduct(['name' => 'Arepa', 'sku' => 'ARE-1', 'tax_rate' => 0, 'vat_treatment' => VatTreatment::EXCLUDED]);
        $this->makeProduct(['name' => 'Leche', 'sku' => 'LEC-1', 'tax_rate' => 0, 'vat_treatment' => VatTreatment::EXEMPT]);
        $this->makeProduct(['name' => 'Gaseosa', 'sku' => 'GAS-1', 'tax_rate' => 19]);

        $this->asAdmin()->get(route('products.index', ['vat' => 'excluded']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('vatFilters')
                ->where('products.data', fn ($rows) => collect($rows)->pluck('sku')->all() === ['ARE-1']));

        $this->asAdmin()->get(route('products.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('vatOptions', fn ($options) => collect($options)->pluck('value')->all() === ['19', '5', 'exempt', 'excluded']));
    }

    public function test_importar_y_exportar_articulos_exentos_y_excluidos(): void
    {
        $result = $this->importProducts([
            ['ARE-001', 'Arepa blanca', '', 'unit', '1500', '2500', 'excluido', '0'],
            ['LEC-001', 'Leche entera', '', 'unit', '3000', '4200', 'Exento', '0'],
            ['GAS-001', 'Gaseosa', '', 'unit', '2000', '3500', '19%', '0'],
            ['MAL-001', 'Raro', '', 'unit', '2000', '3500', 'medio', '0'],
        ]);

        $this->assertSame(4, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(VatTreatment::EXCLUDED, Product::query()->withoutGlobalScopes()->where('sku', 'ARE-001')->sole()->vat_treatment);
        $this->assertSame(VatTreatment::EXEMPT, Product::query()->withoutGlobalScopes()->where('sku', 'LEC-001')->sole()->vat_treatment);
        $this->assertSame(VatTreatment::TAXED, Product::query()->withoutGlobalScopes()->where('sku', 'GAS-001')->sole()->vat_treatment);
        // Lo que no se entiende entra al 0 % y exento, como antes de que existiera el excluido.
        $odd = Product::query()->withoutGlobalScopes()->where('sku', 'MAL-001')->sole();
        $this->assertSame(0.0, (float) $odd->tax_rate);
        $this->assertSame(VatTreatment::EXEMPT, $odd->vat_treatment);

        $csv = (string) $this->asAdmin()->get(route('products.export'))->assertOk()->streamedContent();
        $this->assertMatchesRegularExpression('/ARE-001;.*;excluido;/', $csv);
        $this->assertMatchesRegularExpression('/LEC-001;.*;exento;/', $csv);
    }

    public function test_el_excluido_es_comun_a_la_familia_y_no_se_mezcla_con_el_exento(): void
    {
        app(ProductAttributeCatalog::class)->seedDefaults($this->company->id);
        $header = ['sku', 'nombre', 'categoria', 'unidad', 'costo', 'precio', 'iva', 'minimo', 'articulo_principal', 'atributo_1', 'valor_1'];

        $result = $this->runImport(new ProductImport, [
            ['ARE-1', 'Arepa', '', 'unit', '1000', '2000', 'excluido', '0', 'Arepa de maíz', 'Sabor', 'Natural'],
            ['ARE-2', 'Arepa', '', 'unit', '1800', '3500', '', '0', 'Arepa de maíz', 'Sabor', 'Queso'],
            ['ARE-3', 'Arepa', '', 'unit', '3000', '6000', 'exento', '0', 'Arepa de maíz', 'Sabor', 'Chócolo'],
        ], $header);

        $this->assertSame(2, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('el IVA no coincide con el de «Arepa de maíz» (Excluido)', json_encode($result['failures'], JSON_UNESCAPED_UNICODE));

        $family = ProductFamily::query()->withoutGlobalScopes()->where('name', 'Arepa de maíz')->sole();
        $this->assertSame(VatTreatment::EXCLUDED, $family->vat_treatment);
        // La fila sin IVA lo hereda de la familia, con el tratamiento.
        $this->assertSame(VatTreatment::EXCLUDED, Product::query()->withoutGlobalScopes()->where('sku', 'ARE-2')->sole()->vat_treatment);
    }

    public function test_el_servicio_importado_puede_ser_excluido(): void
    {
        $this->makeProduct(['name' => 'Vino', 'sku' => 'LIC-001']);

        $result = $this->importServices([
            ['SRV-EMP', 'Empaque de regalo', '', '5000', '', 'excluido', 'cerrado', 'no', '', 'si', 'no', 'LIC-001:1', ''],
        ]);

        $this->assertSame(1, $result['created'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $service = Service::query()->withoutGlobalScopes()->where('code', 'SRV-EMP')->sole();
        $this->assertSame(0.0, (float) $service->tax_rate);
        $this->assertSame(VatTreatment::EXCLUDED, $service->vat_treatment);

        $csv = (string) $this->asAdmin()->get(route('services.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('excluido', $csv);
    }

    // ---- Medios de pago ----------------------------------------------------------------------

    public function test_el_medio_de_pago_guarda_su_codigo_dian_y_la_lista_nombra_los_que_faltan(): void
    {
        $nequi = PaymentMethod::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'name' => 'Nequi', 'kind' => PaymentMethod::KIND_TRANSFER,
            'is_active' => true, 'availability' => ['channels' => ['pos']],
        ]);
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $checklist = collect(app(FiscalActivation::class)->checklist($this->company))->keyBy('key');
        $this->assertFalse($checklist['payment_means']['ok']);
        $this->assertStringContainsString('Nequi', (string) $checklist['payment_means']['hint']);

        $payload = $this->nequiPayload();

        $this->asAdmin()->put(route('payment_methods.update', $nequi), $payload + ['dian_means_code' => '99'])
            ->assertSessionHasErrors('dian_means_code');
        $this->asAdmin()->put(route('payment_methods.update', $nequi), $payload + ['dian_means_code' => '47'])
            ->assertSessionHasNoErrors();
        $this->assertSame('47', $nequi->fresh()->dian_means_code);

        // Sin la clave (el modulo apagado no la pinta) se conserva.
        $this->asAdmin()->put(route('payment_methods.update', $nequi), $payload)->assertSessionHasNoErrors();
        $this->assertSame('47', $nequi->fresh()->dian_means_code);

        // El cambio por devolucion no sale en el listado: tiene su propia ruta, solo para el codigo.
        $exchange = PaymentMethod::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('kind', PaymentMethod::KIND_EXCHANGE)->first();

        if ($exchange) {
            $this->asAdmin()->put(route('payment_methods.dian', $exchange), ['dian_means_code' => 'ZZZ'])->assertSessionHasNoErrors();
            $this->assertSame('ZZZ', $exchange->fresh()->dian_means_code);
        }

        $this->asAdmin()->get(route('payment_methods.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('paymentMeans')
                ->where('methods', fn ($methods) => collect($methods)->firstWhere('name', 'Nequi')['dian_means_code'] === '47'));
    }

    public function test_el_codigo_dian_del_medio_pide_su_permiso(): void
    {
        $method = PaymentMethod::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $cashier = $this->makeUser('cajero');

        $this->actingAs($cashier)->withSession($this->withActiveStore())
            ->put(route('payment_methods.dian', $method), ['dian_means_code' => '10'])
            ->assertForbidden();
    }

    // ---- Sedes y cajas -----------------------------------------------------------------------

    public function test_la_sede_guarda_su_municipio_y_la_caja_su_identificacion(): void
    {
        $store = $this->store;
        $payload = [
            'name' => $store->name, 'code' => $store->code, 'opens_at' => '07:00', 'closes_at' => '21:00',
            'suggested_cash_base' => 200000, 'is_active' => true,
        ];

        $this->asAdmin()->put(route('stores.update', $store), $payload + ['municipality_code' => '99999'])
            ->assertSessionHasErrors('municipality_code');
        $this->asAdmin()->put(route('stores.update', $store), $payload + ['municipality_code' => '05001', 'postal_code' => '0500'])
            ->assertSessionHasErrors('postal_code');
        $this->asAdmin()->put(route('stores.update', $store), $payload + ['municipality_code' => '05001', 'postal_code' => '050021'])
            ->assertSessionHasNoErrors();
        $this->assertSame('05001', $store->fresh()->municipality_code);

        // Sin las claves (modulo apagado) se conservan.
        $this->asAdmin()->put(route('stores.update', $store), $payload)->assertSessionHasNoErrors();
        $this->assertSame('050021', $store->fresh()->postal_code);

        $this->asAdmin()->get(route('stores.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('stores', fn ($stores) => collect($stores)->firstWhere('id', $store->id)['municipality_label'] === 'Medellín, Antioquia'));

        $register = $this->register;
        $registerPayload = ['store_id' => $store->id, 'name' => $register->name, 'code' => $register->code, 'is_active' => true];

        $this->asAdmin()->put(route('registers.update', $register), $registerPayload + ['terminal_code' => 'SER-4411', 'terminal_location' => 'Entrada principal'])
            ->assertSessionHasNoErrors();
        $this->assertSame('SER-4411', $register->fresh()->terminal_code);

        $this->asAdmin()->put(route('registers.update', $register), $registerPayload)->assertSessionHasNoErrors();
        $this->assertSame('Entrada principal', $register->fresh()->terminal_location);
    }

    // ---- Ayudas ------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    protected function nequiPayload(): array
    {
        return [
            'name' => 'Nequi',
            'kind' => PaymentMethod::KIND_TRANSFER,
            'gateway_account_id' => '',
            'icon' => 'device-mobile',
            'display' => ['description_pos' => '', 'description_online' => '', 'instructions' => '', 'highlight' => false],
            'requires_reference' => false,
            'reference_label' => '',
            'fee_percent' => 0,
            'fee_fixed' => '',
            'is_active' => true,
            'availability' => [
                'channels' => ['pos'], 'stores' => [], 'channel_stores' => ['online' => []], 'registers' => [],
                'schedule' => [], 'valid_from' => '', 'valid_until' => '', 'min_amount' => '', 'max_amount' => '',
                'delivery_modes' => [], 'customer' => ['registered' => false, 'credit_line' => false, 'store_credit' => false],
                'combinable' => true,
            ],
        ];
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array<string, mixed>
     */
    protected function importCustomers(array $rows): array
    {
        return $this->runImport(new CustomerImport, $rows);
    }

    /**
     * Solo las primeras columnas de articulos: las demas son opcionales.
     *
     * @param  list<list<string>>  $rows
     * @return array<string, mixed>
     */
    protected function importProducts(array $rows): array
    {
        $header = array_slice(array_keys((new ProductImport)->columns()), 0, 8);

        return $this->runImport(new ProductImport, $rows, $header);
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array<string, mixed>
     */
    protected function importServices(array $rows): array
    {
        return $this->runImport(new ServiceImport, $rows);
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<string>|null  $header
     * @return array<string, mixed>
     */
    protected function runImport(object $import, array $rows, ?array $header = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'fis');
        $handle = fopen($path, 'w');

        foreach ([$header ?? array_keys($import->columns()), ...$rows] as $row) {
            fputcsv($handle, $row, ';');
        }

        fclose($handle);

        return app(MasterImportService::class)->run($import, $path, $this->company->id);
    }
}
