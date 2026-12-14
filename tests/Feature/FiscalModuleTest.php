<?php

namespace Tests\Feature;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Fiscal\Providers\GenericApiProvider;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\PlatformSettingsService;
use App\Services\RegisterSessionService;
use App\Services\SaleService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * Las pantallas y acciones del modulo: permisos, «Empezar», datos de la empresa, cuentas,
 * numeracion, activacion, pruebas, bandeja, aviso del proveedor, buscador de municipios, la caja
 * y la pantalla de plataforma.
 */
class FiscalModuleTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->admin = $this->makeUser('admin');
    }

    protected function enableGeneric(): void
    {
        app(PlatformSettingsService::class)->set('einvoicing.company_providers', ['fake', 'generic']);
    }

    protected function sell(?Customer $customer = null, bool $invoice = false): Sale
    {
        $product = $this->makeProduct(['price' => 11900, 'tax_rate' => 19], 100);

        return app(SaleService::class)->create([
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => SalePayment::METHOD_CASH, 'amount' => 11900, 'received_amount' => 11900]],
            'customer_id' => $customer?->id,
            'einvoice' => ['requested' => $invoice],
        ],$this->admin, $this->store, $this->openSession ??= app(RegisterSessionService::class)->open($this->register, $this->admin, 200000));
    }

    protected ?RegisterSession $openSession = null;

    /** Respuesta del servicio generico para un documento. */
    protected function genericReply(string $status = 'accepted'): callable
    {
        return function (ClientRequest $request) use ($status) {
            $uuid = $request->method() === 'POST' ? ($request->data()['uuid'] ?? null) : Str::afterLast($request->url(), '/');

            return Http::response([
                'status' => $status,
                'cufe' => $status === 'accepted' ? hash('sha384', (string) $uuid) : null,
                'qr' => $status === 'accepted' ? 'https://catalogo-vpfe.dian.gov.co/document/searchqr?documentkey='.$uuid : null,
                'id' => 'prov-'.$uuid,
                'messages' => $status === 'rejected' ? ['Regla FAJ43b: el NIT no corresponde.'] : [],
            ]);
        };
    }

    /**
     * @return array<string, string>
     */
    protected function signedHeaders(string $body, string $secret = 'secreto-de-pruebas'): array
    {
        $timestamp = (string) time();

        return [
            'X-Timestamp' => $timestamp,
            'X-Signature' => 'sha256='.GenericApiProvider::signature($timestamp, $body, $secret),
            'Content-Type' => 'application/json',
        ];
    }

    public function test_el_modulo_pide_su_permiso_y_el_plan(): void
    {
        $cashier = $this->makeUser('cajero');

        $this->actingAs($cashier)->get(route('einvoicing.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('einvoicing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/Index')->where('profile', null)->where('planAllows', true));

        ['plan' => $plan, 'cycle' => $cycle] = $this->makePlan(['entitlements' => ['pos.*', 'sales.*']]);
        $this->putCompanyOnPlan($plan, $cycle);

        $this->actingAs($this->admin)->get(route('einvoicing.index'))->assertForbidden();
    }

    public function test_empezar_deja_la_empresa_en_preparacion_sin_cambiar_las_ventas(): void
    {
        $this->seedMunicipalities();

        $this->actingAs($this->admin)->post(route('einvoicing.start'))
            ->assertRedirect(route('einvoicing.setup', ['tab' => 'company']));

        $profile = FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame(FiscalProfile::STATUS_SETUP, $profile->status);
        $this->assertSame('900111222', $profile->tax_number);

        $this->actingAs($this->admin)->get(route('einvoicing.setup'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/Setup'));

        // En preparacion, vender no crea nada.
        $this->sell();
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());

        // Y la lista de requisitos sale en el resumen.
        $this->actingAs($this->admin)->get(route('einvoicing.index'))
            ->assertInertia(fn (Assert $page) => $page->where('profile.status', FiscalProfile::STATUS_SETUP)->has('checklist.0.key'));
    }

    public function test_los_datos_de_la_empresa_validan_el_digito_de_verificacion(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $data = [
            'person_type' => DianCatalog::PERSON_LEGAL,
            'tax_number' => '800197268',
            'check_digit' => '5',
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
            'economic_activity' => '4711',
            'municipality_code' => '05001',
            'address' => 'Carrera 43A # 1-50',
            'postal_code' => '050021',
            'email' => 'facturas@lacanasta.co',
        ];

        $this->actingAs($this->admin)->put(route('einvoicing.profile.update'), $data)->assertSessionHasErrors('check_digit');
        $this->actingAs($this->admin)->put(route('einvoicing.profile.update'), [...$data, 'check_digit' => '4', 'municipality_code' => '99999'])
            ->assertSessionHasErrors('municipality_code');
        $this->actingAs($this->admin)->put(route('einvoicing.profile.update'), [...$data, 'check_digit' => '4'])->assertSessionHasNoErrors();

        $profile = FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame('800197268', $profile->tax_number);
        $this->assertSame('4', $profile->check_digit);
        $this->assertSame('05001', $profile->municipality_code);
        $this->assertSame('8', DianCatalog::checkDigit('890903938'));
    }

    public function test_cuenta_de_prueba_solo_en_pruebas_y_su_ciclo(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.store'), [
            'provider' => FakeFiscalProvider::PROVIDER, 'environment' => FiscalProviderAccount::ENV_PRODUCTION,
            'fields' => ['behavior' => 'accept'],
        ])->assertSessionHasErrors('environment');

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.store'), [
            'provider' => 'generic', 'environment' => FiscalProviderAccount::ENV_TESTING, 'fields' => [],
        ])->assertSessionHasErrors('provider');

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.store'), [
            'provider' => FakeFiscalProvider::PROVIDER, 'environment' => FiscalProviderAccount::ENV_TESTING,
            'label' => 'Ensayos', 'fields' => ['behavior' => 'accept'],
        ])->assertSessionHasNoErrors();

        $account = FiscalProviderAccount::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $this->assertFalse((bool) $account->is_current);
        $this->assertNull($account->verified_at);

        // Sin probar no se usa.
        $this->actingAs($this->admin)->post(route('einvoicing.accounts.use', $account))->assertSessionHasErrors('account');

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.test', $account))->assertSessionHas('success');
        $this->assertNotNull($account->refresh()->verified_at);

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.use', $account))->assertSessionHasNoErrors();
        $this->assertTrue((bool) $account->refresh()->is_current);

        $token = $account->webhook_token;
        $this->actingAs($this->admin)->post(route('einvoicing.accounts.rotate', $account))->assertSessionHasNoErrors();
        $this->assertNotSame($token, $account->refresh()->webhook_token);

        // Cambiar las llaves obliga a probar otra vez.
        $this->actingAs($this->admin)->put(route('einvoicing.accounts.update', $account), ['label' => 'Ensayos', 'fields' => ['behavior' => 'reject']])
            ->assertSessionHasNoErrors();
        $this->assertNull($account->refresh()->verified_at);
        $this->assertSame('reject', $account->public_fields['behavior']);

        $this->actingAs($this->admin)->delete(route('einvoicing.accounts.destroy', $account))->assertSessionHas('success');
        $this->assertNull(FiscalProviderAccount::query()->withoutGlobalScopes()->find($account->id));
    }

    public function test_no_se_borra_una_cuenta_con_documentos_ni_la_de_produccion_en_uso(): void
    {
        $account = $this->goLive();
        $this->sell();

        $this->actingAs($this->admin)->delete(route('einvoicing.accounts.destroy', $account))->assertSessionHas('error');
        $this->assertNotNull(FiscalProviderAccount::query()->withoutGlobalScopes()->find($account->id));

        $other = $this->fiscalAccount();
        $this->actingAs($this->admin)->delete(route('einvoicing.accounts.destroy', $other))->assertSessionHas('error');
        $this->assertNotNull(FiscalProviderAccount::query()->withoutGlobalScopes()->find($other->id));
    }

    public function test_la_cuenta_de_otra_empresa_no_existe(): void
    {
        ['company' => $other] = $this->makeOtherCompany();
        $foreign = $this->fiscalAccount(company: $other, environment: FiscalProviderAccount::ENV_TESTING);
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $this->actingAs($this->admin)->post(route('einvoicing.accounts.test', $foreign))->assertNotFound();
        $this->actingAs($this->admin)->delete(route('einvoicing.accounts.destroy', $foreign))->assertNotFound();
    }

    public function test_numeracion_sin_cruces_y_lo_usado_no_cambia(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $data = [
            'environment' => FiscalProviderAccount::ENV_PRODUCTION,
            'document_type' => FiscalDocument::TYPE_POS,
            'store_id' => $this->store->id,
            'register_id' => null,
            'resolution_number' => '18764000001234',
            'resolution_date' => now()->subMonth()->toDateString(),
            'prefix' => 'POS',
            'from_number' => 1,
            'to_number' => 1000,
            'valid_from' => now()->subMonth()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'technical_key' => null,
            'is_active' => true,
        ];

        $this->actingAs($this->admin)->post(route('einvoicing.ranges.store'), $data)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('einvoicing.ranges.store'), [...$data, 'from_number' => 500, 'to_number' => 1500])
            ->assertSessionHasErrors();
        $this->actingAs($this->admin)->post(route('einvoicing.ranges.store'), [...$data, 'prefix' => 'P-S'])->assertSessionHasErrors('prefix');

        $range = \App\Models\FiscalNumberingRange::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        foreach (range(1, 3) as $ignored) {
            app(\App\Services\NumberSequenceService::class)->nextInRange($range);
        }
        $this->assertSame(3, $range->used());

        $this->actingAs($this->admin)->put(route('einvoicing.ranges.update', $range), [...$data, 'prefix' => 'CJ'])->assertSessionHasErrors();
        $this->actingAs($this->admin)->put(route('einvoicing.ranges.update', $range), [...$data, 'to_number' => 2000])->assertSessionHasNoErrors();
        $this->assertSame(2000, (int) $range->refresh()->to_number);
        $this->assertSame('POS', $range->prefix);
    }

    public function test_reglas_se_guardan_en_ajustes(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $this->actingAs($this->admin)->put(route('einvoicing.rules.update'), ['einvoicing' => [
            'pos_document' => 'invoice',
            'invoice_threshold_uvt' => 5,
            'pos_wait_seconds' => 6,
            'email_buyer' => false,
            'delivery_code' => 'DOM01',
        ]])->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $this->assertSame('invoice', $settings->get($this->company->id, 'einvoicing.pos_document'));
        $this->assertSame(5, (int) $settings->get($this->company->id, 'einvoicing.invoice_threshold_uvt'));
        $this->assertFalse((bool) $settings->get($this->company->id, 'einvoicing.email_buyer'));
    }

    public function test_activar_pide_la_lista_completa_y_con_todo_queda_activa(): void
    {
        $this->enableGeneric();
        $this->fakeFiscalApi($this->genericReply());
        $this->actingAs($this->admin)->post(route('einvoicing.start'));

        // Con la empresa recien empezada, falta casi todo.
        $this->actingAs($this->admin)->patch(route('einvoicing.status'), ['status' => FiscalProfile::STATUS_LIVE])
            ->assertSessionHasErrors('status');
        $this->assertSame(FiscalProfile::STATUS_SETUP, FiscalProfile::query()->withoutGlobalScopes()->value('status'));

        // Datos completos, cuentas del mismo proveedor en los dos ambientes, numeracion y medios DIAN.
        $this->seedMunicipalities();
        FiscalProfile::query()->withoutGlobalScopes()->update([
            'check_digit' => DianCatalog::checkDigit('900111222'), 'vat_responsible' => true, 'responsibilities' => json_encode(['O-13']),
            'municipality_code' => '11001', 'address' => 'Calle 1 # 2-3', 'email' => 'facturacion@lacanasta.co',
        ]);
        $production = $this->genericAccount();
        $testing = $this->genericAccount(environment: FiscalProviderAccount::ENV_TESTING);
        foreach (FiscalDocument::TYPES as $type) {
            $this->fiscalRange($type);
            $this->fiscalRange($type, ['environment' => FiscalProviderAccount::ENV_TESTING, 'from_number' => 990000000, 'to_number' => 995000000]);
        }
        PaymentMethod::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->update(['dian_means_code' => '10']);

        // Todavia faltan las pruebas aceptadas.
        $this->actingAs($this->admin)->patch(route('einvoicing.status'), ['status' => FiscalProfile::STATUS_LIVE])
            ->assertSessionHasErrors('status');

        foreach ([FiscalDocument::TYPE_POS, FiscalDocument::TYPE_INVOICE] as $type) {
            $this->actingAs($this->admin)->post(route('einvoicing.tests.store'), ['account_id' => $testing->id, 'document_type' => $type])
                ->assertSessionHas('success');
        }

        $invoice = FiscalDocument::query()->withoutGlobalScopes()->where('document_type', FiscalDocument::TYPE_INVOICE)->firstOrFail();
        $this->assertTrue((bool) $invoice->is_test);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $invoice->status);
        $this->assertSame(FiscalProviderAccount::ENV_TESTING, $invoice->environment);

        $this->actingAs($this->admin)->post(route('einvoicing.tests.store'), [
            'account_id' => $testing->id, 'document_type' => FiscalDocument::TYPE_CREDIT_NOTE, 'corrects_id' => $invoice->id,
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->patch(route('einvoicing.status'), ['status' => FiscalProfile::STATUS_LIVE])
            ->assertSessionHasNoErrors();

        $profile = FiscalProfile::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(FiscalProfile::STATUS_LIVE, $profile->status);
        $this->assertNotNull($profile->activated_at);

        // Las ventas de ahora salen con la cuenta de produccion.
        $sale = $this->sell();
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame($production->id, (int) $document->provider_account_id);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertFalse((bool) $document->is_test);

        // Apagar siempre se puede, y deja de emitir.
        $this->actingAs($this->admin)->patch(route('einvoicing.status'), ['status' => FiscalProfile::STATUS_OFF])->assertSessionHasNoErrors();
        app(\App\Services\Fiscal\FiscalActivation::class)->forget();
        $this->sell();
        $this->assertSame(1, FiscalDocument::query()->withoutGlobalScopes()->where('is_test', false)->count());
    }

    public function test_el_conector_de_prueba_no_activa_produccion(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);
        $this->fiscalAccount();
        foreach (FiscalDocument::TYPES as $type) {
            $this->fiscalRange($type);
        }

        $this->actingAs($this->admin)->patch(route('einvoicing.status'), ['status' => FiscalProfile::STATUS_LIVE])
            ->assertSessionHasErrors(['status' => 'Cuenta de producción del proveedor, probada y en uso: El conector de prueba no sirve para producción.']);
    }

    public function test_bandeja_detalle_descarga_y_correo(): void
    {
        $this->goLive();
        $customer = $this->fiscalCustomer();
        $sale = $this->sell($customer, invoice: true);
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);

        $this->actingAs($this->admin)->get(route('einvoicing.documents.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/Documents')->has('documents.data', 1)->where('today.accepted', 1));

        $this->actingAs($this->admin)->get(route('einvoicing.documents.index', ['status' => 'problems']))
            ->assertInertia(fn (Assert $page) => $page->has('documents.data', 0));

        $this->actingAs($this->admin)->get(route('einvoicing.documents.index', ['search' => $sale->number]))
            ->assertInertia(fn (Assert $page) => $page->has('documents.data', 1));

        $this->actingAs($this->admin)->get(route('einvoicing.documents.show', $document))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/DocumentShow')->where('document.id', $document->id)->where('rebuild', null));

        $this->actingAs($this->admin)->get(route('einvoicing.documents.download', [$document, 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->admin)->get(route('einvoicing.documents.download', [$document, 'xml']))->assertOk();

        \Illuminate\Support\Facades\Notification::fake();
        $this->actingAs($this->admin)->post(route('einvoicing.documents.resend', $document))->assertSessionHas('success');

        // El cajero no entra a la bandeja.
        $this->actingAs($this->makeUser('cajero'))->get(route('einvoicing.documents.index'))->assertForbidden();
    }

    public function test_rechazado_se_corrige_y_sale_con_el_mismo_numero(): void
    {
        $account = $this->goLive(['behavior' => FakeFiscalProvider::BEHAVIOR_REJECT]);
        $sale = $this->sell();
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame(FiscalDocument::STATUS_REJECTED, $document->status);
        $number = $document->full_number;

        $this->actingAs($this->admin)->get(route('einvoicing.documents.show', $document))
            ->assertInertia(fn (Assert $page) => $page->has('rebuild.changes')->where('document.status', FiscalDocument::STATUS_REJECTED));

        $this->actingAs($this->admin)->get(route('einvoicing.documents.index', ['status' => 'problems']))
            ->assertInertia(fn (Assert $page) => $page->has('documents.data', 1));

        // Ya corregido en el proveedor.
        $account->forceFill(['public_fields' => ['behavior' => FakeFiscalProvider::BEHAVIOR_ACCEPT]])->save();

        $this->actingAs($this->admin)->post(route('einvoicing.documents.rebuild', $document))->assertSessionHas('success');

        $document->refresh();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertSame($number, $document->full_number);
        $this->assertSame(2, (int) $document->revision);
    }

    public function test_aviso_del_proveedor(): void
    {
        $this->enableGeneric();
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);
        $account = $this->genericAccount(environment: FiscalProviderAccount::ENV_TESTING);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['environment' => FiscalProviderAccount::ENV_TESTING]);

        // El servicio recibe y responde despues.
        $this->fakeFiscalApi($this->genericReply('processing'));
        $this->actingAs($this->admin)->post(route('einvoicing.tests.store'), ['account_id' => $account->id, 'document_type' => FiscalDocument::TYPE_POS])
            ->assertSessionHas('info');
        $document = FiscalDocument::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $document->status);

        $url = fn (?string $token = null) => route('webhooks.einvoicing', ['provider' => 'generic', 'token' => $token ?? $account->webhook_token]);
        $body = json_encode(['uuid' => $document->uuid, 'status' => 'accepted']);

        // Cuenta desconocida.
        $this->call('POST', $url(str_repeat('a', 40)), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($body)), $body)->assertNotFound();

        // Firma que no es de esta cuenta.
        $this->call('POST', $url(), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($body, 'otro-secreto')), $body)->assertUnauthorized();

        // Documento que no es de esta cuenta: 200 sin hacer nada.
        $unknown = json_encode(['uuid' => (string) Str::uuid(), 'status' => 'accepted']);
        $this->call('POST', $url(), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($unknown)), $unknown)
            ->assertOk()->assertJson(['message' => 'Documento desconocido.']);

        // El proveedor no contesta la relectura: 503 para que reintente, y nada cambia.
        $this->fakeFiscalApi(fn () => throw new ConnectionException('Sin red'));
        $this->call('POST', $url(), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($body)), $body)->assertStatus(503);
        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $document->refresh()->status);

        // El aviso no cambia nada solo: se relee, y la relectura dice aceptado.
        $this->fakeFiscalApi($this->genericReply('accepted'));
        $this->call('POST', $url(), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($body)), $body)
            ->assertOk()->assertJson(['message' => 'Recibido.']);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->refresh()->status);
        $this->assertNotNull($document->cufe);

        // Repetido: idempotente.
        $before = count($this->fiscalApiRequests);
        $this->call('POST', $url(), [], [], [], $this->transformHeadersToServerVars($this->signedHeaders($body)), $body)->assertOk();
        $this->assertSame($before, count($this->fiscalApiRequests));
    }

    public function test_buscador_de_municipios(): void
    {
        $this->seedMunicipalities();

        $this->actingAs($this->admin)->getJson(route('catalogs.municipalities', ['q' => 'medel']))
            ->assertOk()
            ->assertJsonPath('data.0.value', '05001');

        $this->actingAs($this->admin)->getJson(route('catalogs.municipalities', ['code' => '11001']))
            ->assertOk()
            ->assertJsonPath('data.0.value', '11001');

        $this->actingAs($this->admin)->getJson(route('catalogs.municipalities', ['q' => 'm']))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->makeUser('cajero'))->getJson(route('catalogs.municipalities', ['q' => 'cali']))
            ->assertOk()
            ->assertJsonPath('data.0.value', '76001');
    }

    public function test_la_caja_pregunta_el_documento_de_la_venta(): void
    {
        $sale = $this->sell();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->getJson(route('pos.sales.fiscal', $sale))
            ->assertOk()
            ->assertJsonPath('document', null);

        $this->goLive();
        $sale = $this->sell();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->getJson(route('pos.sales.fiscal', $sale))
            ->assertOk()
            ->assertJsonPath('document.status', FiscalDocument::STATUS_ACCEPTED)
            ->assertJsonPath('document.document_type', FiscalDocument::TYPE_POS);
    }

    public function test_la_caja_registra_y_completa_los_datos_de_facturacion(): void
    {
        $this->seedMunicipalities();
        $cashier = $this->makeUser('cajero');

        $data = [
            'document_type' => 'NIT',
            'document_number' => '800.197.268',
            'person_type' => DianCatalog::PERSON_LEGAL,
            'name' => 'Distribuidora El Trébol S.A.S.',
            'email' => 'compras@eltrebol.co',
            'address' => 'Calle 10 # 20-30',
            'municipality_code' => '05001',
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
        ];

        $this->actingAs($cashier)->withSession($this->withActiveStore())->postJson(route('pos.customers.fiscal.store'), [...$data, 'check_digit' => '9'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('check_digit');

        $response = $this->actingAs($cashier)->withSession($this->withActiveStore())->postJson(route('pos.customers.fiscal.store'), $data)
            ->assertCreated()
            ->assertJsonPath('customer.fiscal_ready', true);

        $customer = Customer::query()->withoutGlobalScopes()->findOrFail($response->json('customer.id'));
        $this->assertSame('800197268', $customer->document_number);
        $this->assertSame('4', $customer->check_digit);
        $this->assertSame($this->company->id, (int) $customer->company_id);

        // Repetir el documento no crea otro.
        $this->actingAs($cashier)->withSession($this->withActiveStore())->postJson(route('pos.customers.fiscal.store'), $data)
            ->assertJsonValidationErrors('document_number');

        // Completar una ficha incompleta: no pisa el nombre que ya tenia.
        $partial = $this->makeCustomer(['name' => 'Tienda Don Pepe', 'document_type' => 'CC', 'document_number' => '79123456']);
        $this->actingAs($cashier)->withSession($this->withActiveStore())->putJson(route('pos.customers.fiscal.update', $partial), [
            'document_type' => 'CC',
            'document_number' => '79123456',
            'person_type' => DianCatalog::PERSON_NATURAL,
            'first_names' => 'José',
            'last_names' => 'Pérez',
            'email' => 'pepe@correo.co',
            'address' => 'Carrera 5 # 6-7',
            'municipality_code' => '76001',
            'vat_responsible' => false,
            'responsibilities' => ['R-99-PN'],
        ])->assertOk()->assertJsonPath('customer.fiscal_ready', true);

        $partial->refresh();
        $this->assertSame('Tienda Don Pepe', $partial->name);
        $this->assertSame('76001', $partial->municipality_code);

        // Sin el permiso, nada.
        $viewer = $this->makeUser('cajero');
        $viewer->revokePermissionTo('pos.sale.fiscal_buyer');
        $this->actingAs($viewer->refresh())->withSession($this->withActiveStore())->postJson(route('pos.customers.fiscal.store'), $data)->assertForbidden();
    }

    public function test_pantalla_de_plataforma(): void
    {
        $super = $this->makeSuperAdmin();

        $this->actingAs($super)->get(route('platform.einvoicing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/EInvoicing/Index')->has('providers', 2));

        $this->actingAs($super)->put(route('platform.einvoicing.update'), [
            'providers' => ['generic'],
            'uvt_value' => 52374,
            'uvt_year' => (int) now()->year,
        ])->assertSessionHasNoErrors();

        $platform = app(PlatformSettingsService::class);
        $this->assertSame(['generic'], $platform->get('einvoicing.company_providers'));
        $this->assertSame(52374, (int) $platform->get('einvoicing.uvt_value'));

        $this->actingAs($super)->put(route('platform.einvoicing.update'), ['providers' => ['otro']])->assertSessionHasErrors();

        // Una empresa no entra.
        $this->actingAs($this->admin)->get(route('platform.einvoicing.index'))->assertForbidden();
    }
}
