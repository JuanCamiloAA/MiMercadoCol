<?php

namespace Tests\Feature;

use App\Models\CustomerReturn;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\HeldSale;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\Fiscal\FiscalDocumentService;
use App\Services\RegisterSessionService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * La caja con la factura electronica: el interruptor «Factura electrónica» viaja como
 * `einvoice_requested`, exige un cliente que se pueda facturar y la venta sale como factura a su
 * nombre. Con el modulo apagado la marca no significa nada y la caja vende como siempre.
 */
class FiscalPosTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $admin;

    protected RegisterSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->admin = $this->makeUser('admin');
        $this->session = app(RegisterSessionService::class)->open($this->register, $this->admin, 100000);
    }

    /** @return array<string, mixed> */
    protected function ticket(array $overrides = []): array
    {
        $product = $this->makeProduct(['price' => 11900, 'tax_rate' => 19], 50);

        return [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => SalePayment::METHOD_CASH, 'amount' => 11900, 'received_amount' => 11900]],
            'register_session_id' => $this->session->id,
            ...$overrides,
        ];
    }

    protected function sell(array $payload)
    {
        return $this->actingAs($this->admin)->withSession($this->withActiveStore())->post(route('pos.sales.store'), $payload);
    }

    public function test_con_el_modulo_apagado_la_caja_no_pinta_nada_y_la_marca_no_estorba(): void
    {
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Pos/Sale')->where('einvoicePos', null));

        // Un navegador viejo o la marca puesta de mas: sin modulo, la venta sale igual.
        $this->sell($this->ticket(['einvoice_requested' => true]))->assertSessionHasNoErrors();
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
    }

    public function test_la_caja_recibe_lo_que_necesita_para_facturar(): void
    {
        $this->goLive();
        app(SettingsService::class)->set($this->company->id, 'einvoicing.invoice_threshold_uvt', 5);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('einvoicePos.can_edit_buyer', true)
                ->where('einvoicePos.wait_seconds', 4)
                ->has('einvoicePos.person_types')
                ->has('einvoicePos.responsibilities')
                ->has('einvoicePos.document_types')
                ->where('einvoicePos.threshold', fn ($threshold) => $threshold === null || $threshold > 0));
    }

    public function test_pedir_factura_exige_cliente_con_sus_datos(): void
    {
        $this->goLive();

        $this->sell($this->ticket(['einvoice_requested' => true]))->assertSessionHasErrors('customer_id');
        $this->assertStringContainsString('elige el cliente', mb_strtolower((string) session('errors')->first('customer_id')));

        $incomplete = $this->makeCustomer(['document_type' => 'CC', 'document_number' => '43112233', 'name' => 'Luz Marina']);
        $this->sell($this->ticket(['einvoice_requested' => true, 'customer_id' => $incomplete->id]))->assertSessionHasErrors('customer_id');
        $this->assertStringContainsString('Municipio', (string) session('errors')->first('customer_id'));
        $this->assertSame(0, Sale::query()->withoutGlobalScopes()->count());

        $buyer = $this->fiscalCustomer();
        $this->sell($this->ticket(['einvoice_requested' => true, 'customer_id' => $buyer->id]))->assertSessionHasNoErrors();

        $sale = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $document = app(FiscalDocumentService::class)->documentFor($sale);
        $this->assertNotNull($document);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertSame('800197268', $document->buyer['id_number']);
    }

    public function test_a_credito_sale_factura_a_nombre_del_cliente(): void
    {
        $this->goLive();
        $buyer = $this->fiscalCustomer(['credit_enabled' => true, 'credit_limit' => 500000, 'credit_term_days' => 15]);

        // Asi lo manda la caja: a credito la marca va encendida aunque el cajero no la toque.
        $this->sell($this->ticket([
            'customer_id' => $buyer->id,
            'einvoice_requested' => true,
            'payments' => [['method' => SalePayment::METHOD_CREDIT, 'amount' => 11900]],
        ]))->assertSessionHasNoErrors();

        $sale = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame(Sale::STATUS_CREDIT, $sale->status);
        $document = app(FiscalDocumentService::class)->documentFor($sale);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertFalse($document->isFinalConsumer());
    }

    public function test_sin_pedir_factura_sale_el_documento_pos_a_consumidor_final(): void
    {
        $this->goLive();
        $buyer = $this->fiscalCustomer();

        $this->sell($this->ticket(['customer_id' => $buyer->id, 'einvoice_requested' => false]))->assertSessionHasNoErrors();

        $document = app(FiscalDocumentService::class)->documentFor(Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail());
        $this->assertSame(FiscalDocument::TYPE_POS, $document->document_type);
        $this->assertTrue($document->isFinalConsumer());
    }

    public function test_el_tiquete_suspendido_guarda_la_marca(): void
    {
        $this->goLive();
        $buyer = $this->fiscalCustomer();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->postJson(route('pos.hold.store'), [
            'label' => 'Mesa 4',
            'total' => 11900,
            'customer_id' => $buyer->id,
            'payload' => ['items' => [['product_id' => 1, 'quantity' => 1]], 'customer_id' => $buyer->id, 'einvoice_requested' => true],
        ])->assertSuccessful();

        $held = HeldSale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertTrue($held->payload['einvoice_requested']);
    }

    public function test_la_caja_pregunta_el_estado_sin_escribir(): void
    {
        $this->goLive();
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $sale = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $before = FiscalDocument::query()->withoutGlobalScopes()->value('updated_at');

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->getJson(route('pos.sales.fiscal', $sale))
            ->assertOk()
            ->assertJsonPath('document.type_short', fn ($value) => is_string($value) && $value !== '')
            ->assertJsonStructure(['document' => ['status', 'status_label', 'full_number', 'settled', 'is_test']]);

        $this->assertEquals($before, FiscalDocument::query()->withoutGlobalScopes()->value('updated_at'));
    }

    public function test_el_tiquete_sin_documento_sale_como_siempre(): void
    {
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $sale = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        $html = $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.print', $sale))->assertOk()->getContent();

        $this->assertStringNotContainsString('Documento equivalente', $html);
        $this->assertStringNotContainsString('CUDE', $html);
        $this->assertStringNotContainsString('Forma de pago', $html);
        $this->assertStringContainsString('<td>IVA</td>', $html);

        // El PDF tambien.
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.receipt', $sale))->assertOk();
    }

    public function test_el_tiquete_es_la_representacion_impresa_del_documento(): void
    {
        $this->goLive();
        $buyer = $this->fiscalCustomer();

        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $pos = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $document = app(FiscalDocumentService::class)->documentFor($pos)->fresh();
        $this->assertTrue($document->isAccepted(), 'El conector de prueba acepta en la cola sincronica.');

        $html = $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.print', $pos))->assertOk()->getContent();
        $this->assertStringContainsString('Documento equivalente electrónico POS', $html);
        $this->assertStringContainsString((string) $document->full_number, $html);
        $this->assertStringContainsString('CUDE', $html);
        $this->assertStringContainsString((string) $document->cufe, $html);
        $this->assertStringContainsString('Resolución DIAN 18760000001', $html);
        $this->assertStringContainsString('IVA 19 %', $html);
        $this->assertStringContainsString('Forma de pago', $html);
        $this->assertStringNotContainsString('en proceso', $html);

        $this->sell($this->ticket(['einvoice_requested' => true, 'customer_id' => $buyer->id]))->assertSessionHasNoErrors();
        $invoice = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        $html = $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.print', $invoice))->assertOk()->getContent();
        $this->assertStringContainsString('Factura electrónica de venta', $html);
        $this->assertStringContainsString('CUFE', $html);
        $this->assertStringContainsString('Adquirente', $html);
        $this->assertStringContainsString('800197268-4', $html);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.receipt', $invoice))->assertOk();
    }

    public function test_mientras_no_se_acepta_sale_en_proceso_y_sin_qr(): void
    {
        $this->goLive();
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $sale = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        app(FiscalDocumentService::class)->documentFor($sale)->forceFill(['status' => FiscalDocument::STATUS_PROCESSING, 'cufe' => null])->save();

        $html = $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.sales.print', $sale))->assertOk()->getContent();
        $this->assertStringContainsString('Documento electrónico en proceso', $html);
        $this->assertStringNotContainsString('CUDE', $html);
    }

    public function test_la_vista_previa_de_ajustes_muestra_el_bloque_con_el_modulo_encendido(): void
    {
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('settings.index', ['tab' => 'receipt']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('receiptSample.fiscal', null));

        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('settings.index', ['tab' => 'receipt']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('receiptSample.fiscal.is_example', true)
                ->where('receiptSample.fiscal.code_label', 'CUDE'));
    }

    public function test_ventas_en_el_panel_muestran_el_documento_y_filtran_por_su_estado(): void
    {
        // Una venta de antes de activar: sin documento.
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $before = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('sales.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('fiscalFilters', [])->where('sales.data.0.fiscal', null));
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('sales.show', $before))
            ->assertInertia(fn (Assert $page) => $page->where('fiscal', null));

        $this->goLive();
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $after = Sale::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('sales.index', ['fiscal' => 'accepted']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('fiscalFilters', 5)
                ->where('sales.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$after->id])
                ->where('sales.data.0.fiscal.status', 'accepted'));

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('sales.index', ['fiscal' => 'none']))
            ->assertInertia(fn (Assert $page) => $page->where('sales.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$before->id]));

        // Anular la venta saca su nota, y la tarjeta la muestra.
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->post(route('pos.sales.cancel', $after), ['reason' => 'Error de digitación'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('sales.show', $after))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('fiscal.document.status', 'accepted')
                ->has('fiscal.notes', 1)
                ->where('fiscal.notes.0.document_type', FiscalDocument::TYPE_POS_ADJUSTMENT));
    }

    public function test_la_devolucion_muestra_su_nota_en_el_comprobante_y_en_el_panel(): void
    {
        $this->goLive();
        $this->sell($this->ticket())->assertSessionHasNoErrors();
        $sale = Sale::query()->withoutGlobalScopes()->with('items')->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())
            ->post(route('pos.sales.refund', $sale), [
                'items' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'reason' => 'other']],
                'resolution' => 'refund',
                'method' => 'cash',
                'reason' => 'No le sirvió',
            ])
            ->assertSessionHasNoErrors();

        $return = CustomerReturn::query()->withoutGlobalScopes()->firstOrFail();
        $note = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $return->refund_sale_id)->firstOrFail();
        $this->assertSame(FiscalDocument::TYPE_POS_ADJUSTMENT, $note->document_type);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.returns.print', $return))
            ->assertOk()
            ->assertSee('Nota de ajuste del documento equivalente POS')
            ->assertSee($note->full_number)
            ->assertSee($note->cufe);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('customer_returns.document', $return))
            ->assertOk();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('customer_returns.show', $return))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customerReturn.fiscal_note.id', $note->id)
                ->where('customerReturn.fiscal_note.document_type', FiscalDocument::TYPE_POS_ADJUSTMENT)
                ->where('customerReturn.fiscal_note.status', FiscalDocument::STATUS_ACCEPTED));

        // Apagado el modulo, la nota deja de pintarse en el panel aunque exista.
        FiscalProfile::query()->withoutGlobalScopes()->update(['status' => FiscalProfile::STATUS_OFF]);
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('customer_returns.show', $return))
            ->assertInertia(fn (Assert $page) => $page->where('customerReturn.fiscal_note', null));
    }

    public function test_un_perfil_en_preparacion_no_cambia_la_caja(): void
    {
        $this->fiscalProfile(status: FiscalProfile::STATUS_SETUP);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('pos.index'))
            ->assertInertia(fn (Assert $page) => $page->where('einvoicePos', null));
        $this->sell($this->ticket(['einvoice_requested' => true]))->assertSessionHasNoErrors();
    }
}
