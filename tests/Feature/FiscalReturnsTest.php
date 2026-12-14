<?php

namespace Tests\Feature;

use App\Imports\SaleReturnHistoryImport;
use App\Imports\SalesHistoryImport;
use App\Imports\DocumentImport;
use App\Models\CustomerReturn;
use App\Models\FiscalDocument;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\MasterImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\Concerns\ReturnsSales;
use Tests\TestCase;

/**
 * Devoluciones y cambios con la facturacion encendida: la nota referencia al original y sale de
 * `line_total`, la devolucion parcial es parcial, el documento original nunca cambia, y el cambio
 * deja la nota y el documento nuevo con el pago `exchange`. Lo que llega del sistema anterior no
 * emite nada.
 */
class FiscalReturnsTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase, ReturnsSales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->seedReturnScenario();
        $this->goLive();
    }

    protected function documentOf(Sale|int $sale): FiscalDocument
    {
        return FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', is_int($sale) ? $sale : $sale->id)->firstOrFail();
    }

    public function test_la_devolucion_parcial_deja_una_nota_por_lo_devuelto_y_el_original_no_cambia(): void
    {
        $sale = $this->saleOf([[$this->leche, 3], [$this->huevos, 2]]);
        $original = $this->documentOf($sale);
        $snapshot = $original->only(['total', 'subtotal', 'tax_total', 'revision', 'full_number', 'cufe', 'status']);

        $this->returnAtPos($sale, [['sale_item_id' => $this->lineOf($sale, $this->leche), 'quantity' => 1, 'reason' => 'other']])->assertSessionHasNoErrors();

        $return = CustomerReturn::query()->withoutGlobalScopes()->firstOrFail();
        $note = $this->documentOf((int) $return->refund_sale_id);

        $this->assertSame(FiscalDocument::TYPE_POS_ADJUSTMENT, $note->document_type);
        $this->assertSame($original->id, $note->corrects_document_id);
        $this->assertSame(4000, $note->total);
        $this->assertCount(1, $note->lines);
        $this->assertEqualsWithDelta(1, (float) $note->lines->first()->quantity, 0.001);
        $this->assertSame($snapshot, $original->refresh()->only(array_keys($snapshot)));
    }

    public function test_la_devolucion_de_una_venta_a_credito_no_toca_la_factura(): void
    {
        $this->cashier->givePermissionTo('pos.sale.credit');
        $customer = $this->fiscalCustomer(['credit_enabled' => true, 'credit_limit' => 1000000, 'credit_term_days' => 30]);
        $sale = $this->saleOf([[$this->leche, 2]], [
            'customer_id' => $customer->id,
            'payments' => [['method' => SalePayment::METHOD_CREDIT, 'amount' => 8000]],
        ]);

        $original = $this->documentOf($sale);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $original->document_type);
        $snapshot = $original->only(['total', 'revision', 'full_number', 'cufe', 'status', 'payment_form']);

        // A credito lo devuelto se descuenta de lo que se debe; no sale plata de la caja.
        $this->returnAtPos($sale, [['sale_item_id' => $this->lineOf($sale, $this->leche), 'quantity' => 1, 'reason' => 'other']])->assertSessionHasNoErrors();

        $return = CustomerReturn::query()->withoutGlobalScopes()->firstOrFail();
        $note = $this->documentOf((int) $return->refund_sale_id);

        $this->assertSame(FiscalDocument::TYPE_CREDIT_NOTE, $note->document_type);
        $this->assertSame('800197268', $note->buyer['id_number']);
        $this->assertSame($snapshot, $original->refresh()->only(array_keys($snapshot)));
    }

    public function test_el_cambio_deja_la_nota_y_el_documento_nuevo_con_el_pago_de_cambio(): void
    {
        $sale = $this->saleOf([[$this->leche, 2]]);

        $this->actingAs($this->cashier)->withSession($this->withActiveStore())->post(route('pos.sales.exchange', $sale), [
            'items' => [['product_id' => $this->huevos->id, 'quantity' => 1]],
            'payments' => [
                ['method' => SalePayment::METHOD_EXCHANGE, 'amount' => 8000],
                ['method' => SalePayment::METHOD_CARD, 'amount' => 1000],
            ],
            'customer_id' => $this->customer->id,
            'register_session_id' => $this->session->id,
            'return' => [
                'items' => [['sale_item_id' => $this->lineOf($sale, $this->leche), 'quantity' => 2, 'reason' => 'wrong_item']],
                'reason' => 'Quería huevos',
            ],
        ])->assertSessionHasNoErrors();

        $return = CustomerReturn::query()->withoutGlobalScopes()->firstOrFail();
        $note = $this->documentOf((int) $return->refund_sale_id);
        $fresh = $this->documentOf((int) $return->exchange_sale_id);

        $this->assertSame(FiscalDocument::TYPE_POS_ADJUSTMENT, $note->document_type);
        $this->assertSame(8000, $note->total);
        $this->assertSame(FiscalDocument::TYPE_POS, $fresh->document_type);
        $this->assertSame(9000, $fresh->total);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $fresh->status);

        $exchange = collect($fresh->payments)->firstWhere('kind', SalePayment::METHOD_EXCHANGE);
        $this->assertNotNull($exchange);
        $this->assertSame(8000, $exchange['amount']);
        $this->assertSame('ZZZ', $exchange['means'], 'El cambio sale con el medio DIAN que la empresa le dio (acuerdo mutuo).');
    }

    public function test_lo_que_llega_del_sistema_anterior_no_emite(): void
    {
        Storage::fake('local');
        $this->actingAs($this->cashier);
        $this->leche->forceFill(['sku' => 'LAC-001'])->save();

        $before = FiscalDocument::query()->withoutGlobalScopes()->count();

        $this->documentImport(new SalesHistoryImport, ['numero;fecha;sku;cantidad', 'FV-1;15/10/2026;LAC-001;3']);
        $this->documentImport(new SaleReturnHistoryImport, ['numero;venta;fecha;sku;cantidad;medio;motivo', 'NC-1;FV-1;16/10/2026;LAC-001;1;;Empaque roto']);

        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-1')->count());
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->where('legacy_number', 'NC-1')->count());
        $this->assertSame($before, FiscalDocument::query()->withoutGlobalScopes()->count());
    }

    /**
     * @param  list<string>  $lines
     */
    protected function documentImport(DocumentImport $import, array $lines): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fis');
        file_put_contents($path, implode("\n", $lines));

        $result = app(MasterImportService::class)->run($import, $path, $this->company->id);
        $this->assertSame([], $result['failures'], json_encode($result['failures'], JSON_UNESCAPED_UNICODE));
    }
}
