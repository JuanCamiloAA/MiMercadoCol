<?php

namespace Tests\Feature;

use App\Fiscal\DianCatalog;
use App\Fiscal\Providers\FakeFiscalProvider;
use App\Models\DocumentCounter;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\PlatformSettingsService;
use App\Services\RegisterSessionService;
use App\Services\SaleService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * Que documento sale de cada venta (tabla 5.2), que no sale nada con el modulo apagado, y que la
 * nota de una devolucion o una anulacion se refiere al documento original.
 */
class FiscalSaleDocumentTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->cashier = $this->makeUser('admin');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function sell(int $price = 11900, float $quantity = 1, float $tax = 19, array $extra = [], ?string $method = SalePayment::METHOD_CASH): Sale
    {
        // El codigo de barras es unico por empresa: solo el primer articulo de la prueba lo lleva.
        $barcode = \App\Models\Product::query()->withoutGlobalScopes()->where('barcode', '7702001041053')->exists() ? null : '7702001041053';
        $product = $this->makeProduct(['price' => $price, 'tax_rate' => $tax, 'barcode' => $barcode], 100);
        $session = $this->cashSession();
        $total = (int) round($price * $quantity);

        return app(SaleService::class)->create([
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
            'payments' => [['method' => $method, 'amount' => $total, 'received_amount' => $total]],
            ...$extra,
        ], $this->cashier, $this->store, $session);
    }

    public function test_sin_fila_apagada_o_en_preparacion_no_se_crea_nada(): void
    {
        $this->sell();
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());

        $profile = $this->fiscalProfile(status: FiscalProfile::STATUS_OFF);
        $this->fiscalAccount();
        $this->sell();
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());

        $profile->update(['status' => FiscalProfile::STATUS_SETUP]);
        $sale = $this->sell();
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());

        // Devolucion y anulacion tampoco.
        app(SaleService::class)->refund($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], $this->cashier, $this->store, null, SalePayment::METHOD_CASH, 'No le sirvio');
        $other = $this->sell();
        app(SaleService::class)->cancel($other, $this->cashier, 'Error de digitacion');

        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
    }

    public function test_venta_de_caja_sin_pedir_factura_sale_pos_a_consumidor_final_y_queda_aceptada(): void
    {
        $this->goLive();
        $customer = $this->fiscalCustomer();

        $sale = $this->sell(extra: ['customer_id' => $customer->id]);

        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();

        $this->assertSame(FiscalDocument::TYPE_POS, $document->document_type);
        $this->assertTrue($document->isFinalConsumer());
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertSame('POS1', $document->full_number);
        $this->assertSame(FakeFiscalProvider::fakeCufe($document->uuid, 1), $document->cufe);
        $this->assertNotNull($document->pdf_path);
        $this->assertSame(11900, $document->total);
        $this->assertSame($sale->subtotal, $document->subtotal);
        $this->assertSame($sale->tax_total, $document->tax_total);
        $this->assertSame('7702001041053', $document->lines->first()->code);
        $this->assertSame(FiscalDocument::SCHEME_GTIN, $document->lines->first()->code_scheme);
        // MySQL 8 reordena las llaves del JSON: se compara sin orden de llaves.
        $this->assertEquals([['code' => DianCatalog::TAX_VAT, 'rate' => 19, 'base' => 10000, 'amount' => 1900]], $document->taxes);
        $this->assertSame('10', $document->payments[0]['means']);
    }

    public function test_con_pos_document_invoice_la_venta_sale_como_factura(): void
    {
        $this->goLive();
        app(SettingsService::class)->set($this->company->id, 'einvoicing.pos_document', 'invoice');

        $sale = $this->sell();

        $this->assertSame(FiscalDocument::TYPE_INVOICE, $this->documentOf($sale)->document_type);
        $this->assertSame('FE1', $this->documentOf($sale)->full_number);
    }

    public function test_quien_pide_factura_la_recibe_a_su_nombre(): void
    {
        $this->goLive();
        $customer = $this->fiscalCustomer();

        $sale = $this->sell(extra: ['customer_id' => $customer->id, 'einvoice' => ['requested' => true]]);
        $document = $this->documentOf($sale);

        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertFalse($document->isFinalConsumer());
        $this->assertSame('800197268', $document->buyer['id_number']);
        $this->assertSame('4', $document->buyer['check_digit']);
        $this->assertSame('31', $document->buyer['id_type_dian']);
        $this->assertTrue($document->invoice_requested);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
    }

    public function test_a_quien_le_faltan_datos_el_documento_nace_rechazado_y_la_venta_sigue(): void
    {
        $this->goLive();
        $customer = $this->makeCustomer();

        $sale = $this->sell(extra: ['customer_id' => $customer->id, 'einvoice' => ['requested' => true]]);
        $document = $this->documentOf($sale);

        $this->assertSame(Sale::STATUS_PAID, $sale->status);
        $this->assertSame(FiscalDocument::STATUS_REJECTED, $document->status);
        $this->assertStringContainsString('Al adquirente le falta', (string) $document->last_error);
        // Nace sin numero: no gasta la numeracion.
        $this->assertNull($document->full_number);
    }

    public function test_venta_a_credito_es_factura_al_cliente(): void
    {
        $this->goLive();
        $customer = $this->fiscalCustomer(['credit_enabled' => true, 'credit_limit' => 500000, 'credit_term_days' => 30]);

        $sale = $this->sell(extra: ['customer_id' => $customer->id], method: SalePayment::METHOD_CREDIT);
        $document = $this->documentOf($sale);

        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertSame(FiscalDocument::PAYMENT_FORM_CREDIT, $document->payment_form);
        $this->assertSame($sale->due_date?->toDateString(), $document->due_date?->toDateString());
        $this->assertSame('800197268', $document->buyer['id_number']);
    }

    public function test_la_venta_que_llega_al_tope_en_uvt_sale_como_factura_a_consumidor_final(): void
    {
        $this->goLive();
        app(SettingsService::class)->set($this->company->id, 'einvoicing.invoice_threshold_uvt', 5);
        app(PlatformSettingsService::class)->set('einvoicing.uvt_value', 10000);
        app(PlatformSettingsService::class)->set('einvoicing.uvt_year', now()->year);

        $small = $this->sell(price: 49900);
        $big = $this->sell(price: 50000);

        $this->assertSame(FiscalDocument::TYPE_POS, $this->documentOf($small)->document_type);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $this->documentOf($big)->document_type);
        $this->assertTrue($this->documentOf($big)->isFinalConsumer());
    }

    public function test_el_cliente_generico_siempre_es_consumidor_final(): void
    {
        $this->goLive();
        $generic = $this->makeCustomer(['document_number' => '222222222222', 'name' => 'Pedro Pérez', 'email' => 'pedro@correo.co']);

        $sale = $this->sell(extra: ['customer_id' => $generic->id]);

        $this->assertTrue($this->documentOf($sale)->isFinalConsumer());
        $this->assertSame('222222222222', $this->documentOf($sale)->buyer['id_number']);
    }

    public function test_la_devolucion_deja_nota_de_ajuste_que_se_refiere_al_original(): void
    {
        $this->goLive();
        $product = $this->makeProduct(['price' => 10000, 'tax_rate' => 19], 50);
        $session = $this->cashSession();

        // Con descuento: la nota sale de `line_total`, nunca de cantidad por precio de lista.
        $sale = app(SaleService::class)->create([
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'discount' => 3000]],
            'payments' => [['method' => SalePayment::METHOD_CASH, 'amount' => 27000]],
        ], $this->cashier, $this->store, $session);

        $refund = app(SaleService::class)->refund($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], $this->cashier, $this->store, $session, SalePayment::METHOD_CASH, 'Venía dañado');

        $original = $this->documentOf($sale);
        $note = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $refund->id)->firstOrFail();

        $this->assertSame(FiscalDocument::TYPE_POS_ADJUSTMENT, $note->document_type);
        $this->assertSame($original->id, $note->corrects_document_id);
        $this->assertSame($original->cufe, $note->reference['cufe']);
        $this->assertSame(DianCatalog::CORRECTION_RETURN, $note->correction_concept);
        $this->assertSame(9000, $note->total);
        $this->assertSame(abs($refund->subtotal), $note->subtotal);
        $this->assertSame(9000, $note->lines->first()->line_total);
        $this->assertSame(9000, $note->lines->first()->unit_price);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $note->status);
        $this->assertSame('NA1', $note->full_number);
    }

    public function test_la_devolucion_de_una_factura_es_nota_credito(): void
    {
        $this->goLive();
        $customer = $this->fiscalCustomer();
        $sale = $this->sell(extra: ['customer_id' => $customer->id, 'einvoice' => ['requested' => true]]);

        $refund = app(SaleService::class)->refund($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], $this->cashier, $this->store, null, SalePayment::METHOD_CASH, 'No le sirvió');
        $note = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $refund->id)->firstOrFail();

        $this->assertSame(FiscalDocument::TYPE_CREDIT_NOTE, $note->document_type);
        $this->assertSame('800197268', $note->buyer['id_number']);
    }

    public function test_la_anulacion_copia_el_documento_original(): void
    {
        $this->goLive();
        $sale = $this->sell();
        $original = $this->documentOf($sale);

        app(SaleService::class)->cancel($sale, $this->cashier, 'Error de digitación');

        $note = FiscalDocument::query()->withoutGlobalScopes()->where('corrects_document_id', $original->id)->firstOrFail();

        $this->assertSame(FiscalDocument::TYPE_POS_ADJUSTMENT, $note->document_type);
        $this->assertSame(DianCatalog::CORRECTION_CANCEL, $note->correction_concept);
        $this->assertSame($original->total, $note->total);
        $this->assertEquals($original->taxes, $note->taxes);
        $this->assertSame($original->lines->count(), $note->lines->count());
        $this->assertSame('Error de digitación', $note->correction_reason);
    }

    public function test_una_venta_sin_documento_no_deja_nota_al_anularla(): void
    {
        $sale = $this->sell();
        $this->goLive();

        app(SaleService::class)->cancel($sale, $this->cashier, 'Error');
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
    }

    public function test_sin_numeracion_queda_en_espera_con_su_aviso_y_la_venta_sigue(): void
    {
        $this->goLive(ranges: false);

        $sale = $this->sell();
        $document = $this->documentOf($sale);

        $this->assertSame(Sale::STATUS_PAID, $sale->status);
        $this->assertSame(FiscalDocument::STATUS_PENDING, $document->status);
        $this->assertNull($document->full_number);
        $this->assertStringContainsString('No hay numeración vigente para pos', (string) $document->last_error);
    }

    public function test_la_numeracion_va_de_la_caja_a_la_sede_y_a_la_empresa(): void
    {
        $this->goLive(ranges: false);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['prefix' => 'EMP']);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['prefix' => 'SED', 'store_id' => $this->store->id]);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['prefix' => 'CAJ', 'register_id' => $this->register->id, 'store_id' => $this->store->id]);

        $this->assertSame('CAJ1', $this->documentOf($this->sell())->full_number);
        $this->assertSame('CAJ2', $this->documentOf($this->sell())->full_number);
    }

    public function test_un_rango_agotado_pasa_al_siguiente(): void
    {
        $this->goLive(ranges: false);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['prefix' => 'CAJ', 'register_id' => $this->register->id, 'from_number' => 1, 'to_number' => 1]);
        $this->fiscalRange(FiscalDocument::TYPE_POS, ['prefix' => 'EMP', 'from_number' => 100, 'to_number' => 200]);

        $this->assertSame('CAJ1', $this->documentOf($this->sell())->full_number);
        $this->assertSame('EMP100', $this->documentOf($this->sell())->full_number);
    }

    public function test_la_previa_de_la_pasarela_no_deja_documento_ni_toca_el_contador(): void
    {
        $this->goLive();
        $before = DocumentCounter::query()->count();
        $product = $this->makeProduct(['price' => 11900, 'tax_rate' => 19], 10);

        \Illuminate\Support\Facades\DB::beginTransaction();
        app(SaleService::class)->create([
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => SalePayment::METHOD_CASH, 'amount' => 11900]],
            'gateway_preview' => true,
        ], $this->cashier, $this->store);
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
        \Illuminate\Support\Facades\DB::rollBack();

        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
        $this->assertSame($before, DocumentCounter::query()->count());
    }

    protected ?RegisterSession $openSession = null;

    protected function cashSession(): RegisterSession
    {
        return $this->openSession ??= app(RegisterSessionService::class)->open($this->register, $this->cashier, 200000);
    }

    protected function documentOf(Sale $sale): FiscalDocument
    {
        return FiscalDocument::query()->withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->whereIn('document_type', [FiscalDocument::TYPE_POS, FiscalDocument::TYPE_INVOICE])
            ->firstOrFail();
    }
}
