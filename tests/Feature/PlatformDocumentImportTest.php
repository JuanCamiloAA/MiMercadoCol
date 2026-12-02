<?php

namespace Tests\Feature;

use App\Imports\CustomerBalanceImport;
use App\Imports\DocumentImport;
use App\Imports\OpeningStockImport;
use App\Imports\OpenPurchaseOrderImport;
use App\Imports\SaleReturnHistoryImport;
use App\Imports\SalesHistoryImport;
use App\Models\CustomerBalance;
use App\Models\PaymentMethod;
use App\Models\PlatformImportBatch;
use App\Models\ProductLot;
use App\Models\ProductStock;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StoreCreditMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MasterImportService;
use App\Services\SaleService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\TestCase;

/**
 * Carga masiva de saldos y movimientos del sistema anterior: inventario inicial, saldos de
 * clientes, ventas, devoluciones y ordenes de compra abiertas. Un documento entra entero o no
 * entra, nada se duplica al volver a subir el archivo y todo va a la empresa del formulario
 * aunque arriba este elegida otra.
 */
class PlatformDocumentImportTest extends TestCase
{
    use CreatesCompanyEnvironment, RefreshDatabase;

    protected User $super;

    protected array $other;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedEnvironment();
        $this->super = $this->makeSuperAdmin();
        $this->other = $this->makeOtherCompany();

        // Arriba esta elegida la otra empresa: la carga va a La Canasta de todas formas.
        $this->actingAs($this->super);
        session([TenantContext::SESSION_KEY => $this->other['company']->id]);
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    protected function import(DocumentImport $import, array $lines, bool $dryRun = false): array
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, implode("\n", $lines));

        return app(MasterImportService::class)->run($import, $path, $this->company->id, $dryRun);
    }

    public function test_inventario_inicial_por_la_pantalla_suma_lotes_fija_el_costo_y_no_se_repite(): void
    {
        $oil = $this->makeProduct(['sku' => 'ACE-900', 'name' => 'Aceite 900 ml', 'cost' => 9000, 'track_lots' => true], stock: 0);
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'barcode' => '7702001000123', 'cost' => 3600], stock: 0);

        $lines = [
            'sku;codigo_barras;cantidad;costo;sede;bodega;lote;vencimiento',
            'ACE-900;;30;9800;CEN;;L-1;30/06/2027',
            'ACE-900;;18;9800;CEN;;L-2;31/07/2027',
            ';7702001000123;40,5;;;;;',
            'NO-EXISTE;;5;;;;;',
        ];

        $this->post(route('platform.imports.preview'), [
            'type' => 'opening_stock',
            'company_id' => $this->company->id,
            'file' => UploadedFile::fake()->createWithContent('inventario.csv', implode("\n", $lines)),
        ])->assertRedirect(route('platform.imports.index'));

        $preview = session('platform_import_preview');
        $this->assertSame(3, $preview['documents']);
        $this->assertSame(2, $preview['created']);
        $this->assertSame(1, $preview['skipped']);
        $this->assertSame(0, StockMovement::query()->withoutGlobalScopes()->count(), 'la vista previa no guarda nada');

        $batch = PlatformImportBatch::query()->sole();
        $this->post(route('platform.imports.process', $batch))->assertSessionHas('warning');

        $batch->refresh();
        $this->assertSame(PlatformImportBatch::STATUS_PARTIAL, $batch->status);
        $this->assertSame(4, $batch->rows_total);
        $this->assertSame(3, $batch->rows_success, 'se cuentan filas, no documentos');
        $this->assertSame(1, $batch->rows_failed);
        $this->assertSame('2 documentos nuevos, 1 omitidos.', $batch->message);

        $warehouse = $this->warehouse();
        $this->assertEqualsWithDelta(48.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $oil->id)->where('warehouse_id', $warehouse->id)->value('quantity'), 0.001);
        $this->assertEqualsWithDelta(40.5, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $rice->id)->value('quantity'), 0.001);
        $this->assertSame(['L-1', 'L-2'], ProductLot::query()->withoutGlobalScopes()->where('product_id', $oil->id)->orderBy('code')->pluck('code')->all());
        $this->assertSame(9800, $oil->refresh()->cost, 'con costo es la valoracion de apertura');
        $this->assertSame(3600, $rice->refresh()->cost, 'sin costo se queda el del articulo');
        $this->assertSame(['Inventario inicial (carga masiva)'], StockMovement::query()->withoutGlobalScopes()->distinct()->pluck('note')->all());

        // Nada quedo en la empresa elegida arriba.
        $this->assertSame(0, ProductStock::query()->withoutGlobalScopes()->where('company_id', $this->other['company']->id)->count());

        // Volver a subirlo no suma otra vez.
        $again = $this->import(new OpeningStockImport, array_slice($lines, 0, 3));
        $this->assertSame(0, $again['created']);
        $this->assertStringContainsString('ya tiene movimientos', $again['failures'][0]['reason']);
        $this->assertEqualsWithDelta(48.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $oil->id)->value('quantity'), 0.001);
    }

    public function test_ventas_historicas_no_mueven_inventario_ni_se_duplican(): void
    {
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'price' => 5100, 'cost' => 3600, 'tax_rate' => 0], stock: 10);
        $soda = $this->makeProduct(['sku' => 'GAS-1', 'name' => 'Gaseosa 1,5 L', 'price' => 4200, 'cost' => 2800, 'tax_rate' => 19], stock: 10);
        $customer = $this->makeCustomer(['document_number' => '1020304050', 'credit_term_days' => 30]);

        PaymentMethod::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'name' => 'Nequi', 'kind' => PaymentMethod::KIND_TRANSFER, 'is_active' => true, 'sort_order' => 35,
        ]);

        $result = $this->import(new SalesHistoryImport, [
            'numero;fecha;sku;cantidad;precio;descuento;sede;cliente;medio_pago;saldo_pendiente;vencimiento;nota',
            'FV-1;15/10/2026 10:42;ARR-1;2;;;CEN;;nequi;;;',
            'FV-1;;GAS-1;1;4000;200;;;;;;',
            'FV-2;20/10/2026;ARR-1;3;5000;;;1020304050;crédito;9000;20/11/2026;Fiado',
            'FV-3;21/10/2026;NO-EXISTE;1;;;;;;;;',
            'FV-3;;ARR-1;1;;;;;;;;',
            'FV-4;21/10/2026;ARR-1;1;;;;;;;;',
            'FV-4;22/10/2026;ARR-1;1;;;;;;;;',
        ]);

        $this->assertSame(4, $result['documents']);
        $this->assertSame(2, $result['created'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $result['skipped']);
        // El documento que falla manda todas sus filas al reporte.
        $this->assertSame([5, 6, 7, 8], array_column($result['failures'], 'line'));
        $this->assertStringContainsString('no encuentro el artículo con SKU «NO-EXISTE»', $result['failures'][0]['reason']);
        $this->assertSame('la fila 8 no coincide con la fila 7 en fecha (22/10/2026 y 21/10/2026)', $result['failures'][2]['reason']);

        $cash = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-1')->with(['items', 'payments'])->sole();
        $this->assertSame('IMP-000001', $cash->number);
        $this->assertSame($this->company->id, $cash->company_id);
        $this->assertNull($cash->register_session_id);
        $this->assertSame('2026-10-15 10:42', $cash->sold_at->format('Y-m-d H:i'));
        $this->assertSame(2 * 5100 + 4000 - 200, $cash->total);
        $this->assertSame(Sale::STATUS_PAID, $cash->status);
        $this->assertSame(200, $cash->discount_total);
        $this->assertSame(3800 - (int) round(3800 / 1.19), $cash->tax_total);
        $this->assertSame([3600, 2800], $cash->items->pluck('unit_cost')->all());
        $this->assertSame('Nequi', PaymentMethod::query()->withoutGlobalScopes()->find($cash->payments->sole()->payment_method_id)->name);
        $this->assertSame(PaymentMethod::KIND_TRANSFER, $cash->payments->sole()->method);

        $credit = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-2')->sole();
        $this->assertSame(Sale::STATUS_CREDIT, $credit->status);
        $this->assertSame(15000, $credit->total);
        $this->assertSame(9000, $credit->due_total);
        $this->assertSame(6000, $credit->paid_total);
        $this->assertSame('2026-11-20', $credit->due_date->toDateString());
        $this->assertSame(9000, (int) CustomerBalance::query()->where('customer_id', $customer->id)->value('balance'));

        // Historia: no toca el inventario.
        $this->assertSame(0, StockMovement::query()->withoutGlobalScopes()->count());
        $this->assertEqualsWithDelta(10.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $rice->id)->value('quantity'), 0.001);
        $this->assertEqualsWithDelta(10.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $soda->id)->value('quantity'), 0.001);

        // Subirlo otra vez no duplica nada.
        $again = $this->import(new SalesHistoryImport, [
            'numero;fecha;sku;cantidad',
            'FV-1;15/10/2026;ARR-1;2',
        ]);
        $this->assertSame(0, $again['created']);
        $this->assertSame('la venta FV-1 ya se importó (IMP-000001)', $again['failures'][0]['reason']);
        $this->assertSame(2, Sale::query()->withoutGlobalScopes()->count());
    }

    public function test_una_venta_a_credito_necesita_cliente_y_el_saldo_solo_va_a_credito(): void
    {
        $this->makeProduct(['sku' => 'ARR-1'], stock: 0);

        $result = $this->import(new SalesHistoryImport, [
            'numero;fecha;sku;cantidad;medio_pago;saldo_pendiente;cliente',
            'FV-1;15/10/2026;ARR-1;1;crédito;;',
            'FV-2;15/10/2026;ARR-1;1;efectivo;1000;',
            'FV-3;15/10/2026;ARR-1;1;saldo a favor;;',
            'FV-4;15/10/2099;ARR-1;1;;;',
            // La fecha es de la venta: basta en una fila, pero en ninguna no sirve.
            'FV-5;;ARR-1;1;;;',
            'FV-5;;ARR-1;2;;;',
            // Y el renglon si va en cada fila.
            'FV-6;15/10/2026;ARR-1;1;;;',
            'FV-6;;;2;;;',
        ]);

        $this->assertSame(0, $result['created']);
        $this->assertSame([
            'una venta a crédito necesita el documento del cliente',
            'solo una venta a crédito queda con saldo pendiente',
            'el medio «Saldo a favor» no se puede importar: usa efectivo, datáfono, transferencia, crédito u otro',
            'la fecha de la venta (15/10/2099) todavía no ha llegado',
            'falta fecha',
            'falta fecha',
            'la fila 9 no trae sku o codigo_barras',
            'la fila 9 no trae sku o codigo_barras',
        ], array_column($result['failures'], 'reason'));
    }

    public function test_el_articulo_se_busca_por_sku_o_por_codigo_de_barras(): void
    {
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'barcode' => '7702001000123', 'price' => 5100], stock: 0);
        $soup = $this->makeProduct(['sku' => 'SOP-1', 'name' => 'Sopa de pollo', 'barcode' => '0036000291452', 'price' => 3000], stock: 0);

        $result = $this->import(new SalesHistoryImport, [
            // «Codigo de barras» con espacios y tilde tambien es la columna.
            'numero;fecha;sku;Código de barras;cantidad',
            'FV-1;15/10/2026;;7702001000123;1',
            // Excel se comio los ceros de la izquierda: sigue siendo el mismo codigo.
            'FV-1;;;36000291452;2',
            // Los dos, del mismo articulo (el UPC de doce es el EAN-13 con un cero): vale.
            'FV-2;15/10/2026;SOP-1;036000291452;1',
            'FV-3;15/10/2026;ARR-1;0036000291452;1',
            'FV-4;15/10/2026;;7,70200E+12;1',
            'FV-5;15/10/2026;;7702001000999;1',
        ]);

        $this->assertSame(2, $result['created'], json_encode($result['failures'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([
            'el SKU «ARR-1» es de Arroz blanco 1 kg y el código de barras «0036000291452» es de Sopa de pollo',
            'el código de barras «7,70200E+12» llegó en notación científica: en Excel formatea esa columna como texto',
            'no encuentro el artículo con código de barras «7702001000999»: impórtalo primero en Artículos',
        ], array_column($result['failures'], 'reason'));

        $sale = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-1')->with('items')->sole();
        $this->assertSame([$rice->id, $soup->id], $sale->items->pluck('product_id')->all());
        $this->assertSame(5100 + 2 * 3000, $sale->total);

        // Un archivo sin ninguna de las dos columnas no se lee.
        try {
            $this->import(new OpenPurchaseOrderImport, ['numero;proveedor;cantidad', 'OC-1;900123456-7;5']);
            $this->fail('Sin sku ni codigo_barras el archivo no debia leerse.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame('Al archivo le falta la columna sku o codigo_barras.', $exception->errors()['file'][0]);
        }
    }

    public function test_devoluciones_historicas_quedan_atadas_a_la_venta_y_no_se_pasan_de_lo_vendido(): void
    {
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'price' => 5100], stock: 10);

        $this->import(new SalesHistoryImport, [
            'numero;fecha;sku;cantidad;descuento',
            'FV-1;15/10/2026;ARR-1;3;300',
        ]);
        $sale = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-1')->sole();

        $result = $this->import(new SaleReturnHistoryImport, [
            'numero;venta;fecha;sku;cantidad;medio;motivo',
            'NC-1;FV-1;16/10/2026;ARR-1;1;;Empaque roto',
            'NC-2;FV-1;17/10/2026;ARR-1;5;;',
            'NC-3;FV-1;14/10/2026;ARR-1;1;;',
            'NC-4;FV-99;17/10/2026;ARR-1;1;;',
        ]);

        $this->assertSame(1, $result['created'], json_encode($result['failures'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('no tiene tanto', $result['failures'][0]['reason']);
        $this->assertStringContainsString('antes de la venta', $result['failures'][1]['reason']);
        $this->assertStringContainsString('no encuentro la venta FV-99', $result['failures'][2]['reason']);

        $refund = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'NC-1')->with(['items', 'payments'])->sole();
        $this->assertSame(Sale::STATUS_REFUNDED, $refund->status);
        $this->assertSame('IMP-000002', $refund->number);
        $this->assertSame('2026-10-16', $refund->sold_at->toDateString());
        // Un tercio de la linea, con su descuento: (3 x 5100 - 300) / 3.
        $this->assertSame(-5000, $refund->total);
        $this->assertSame($sale->items->first()->id, $refund->items->sole()->refunded_from_sale_item_id);
        $this->assertSame(-5000, $refund->payments->sole()->amount);
        $this->assertSame(PaymentMethod::KIND_CASH, $refund->payments->sole()->method);

        $this->assertSame([$sale->items->first()->id => 1.0], app(SaleService::class)->refundedQuantities($sale));
        $this->assertSame(0, StockMovement::query()->withoutGlobalScopes()->count(), 'historia: no mueve inventario');
        $this->assertEqualsWithDelta(10.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $rice->id)->value('quantity'), 0.001);
    }

    public function test_saldos_iniciales_de_clientes_cartera_y_saldo_a_favor(): void
    {
        $this->makeProduct(['sku' => 'ARR-1'], stock: 0);
        $debtor = $this->makeCustomer(['document_number' => '1020304050', 'credit_term_days' => 15]);
        $favored = $this->makeCustomer(['document_number' => '43555666', 'name' => 'Rosa Elena']);

        // Una factura que ya entro con el historico de ventas no se cobra dos veces.
        $this->import(new SalesHistoryImport, [
            'numero;fecha;sku;cantidad;precio;cliente;medio_pago',
            'FV-7;01/10/2026;ARR-1;1;20000;1020304050;crédito',
        ]);

        $result = $this->import(new CustomerBalanceImport, [
            'cliente;tipo;valor;documento;fecha;vencimiento;sede;nota',
            '1020304050;debe;185.000;FV-10234;15/10/2026;;;',
            '1020304050;debe;20000;FV-7;01/10/2026;;;',
            '43555666;a_favor;30000;NC-9;;;;',
            '43555666;a favor;12.500;NC-12;;31/12/2027;;',
            '99999999;debe;1000;FV-1;;;;',
            '1020304050;debe;1000;;;;;',
        ]);

        $this->assertSame(2, $result['created'], json_encode($result['failures'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([
            'la factura FV-7 ya se importó (venta IMP-000001)',
            'no encuentro el cliente con documento 99999999: impórtalo primero en Clientes',
            'una factura que se debe necesita su número en documento',
        ], array_column($result['failures'], 'reason'));

        $opening = Sale::query()->withoutGlobalScopes()->where('legacy_number', 'FV-10234')->with('items')->sole();
        $this->assertSame(Sale::STATUS_CREDIT, $opening->status);
        $this->assertSame(185000, $opening->total);
        $this->assertSame(185000, $opening->due_total);
        $this->assertSame(0, $opening->tax_total, 'el IVA ya se declaro en el sistema anterior');
        $this->assertSame('2026-10-30', $opening->due_date->toDateString(), 'sin vencimiento, el plazo del cliente');
        $this->assertNull($opening->items->sole()->product_id);
        $this->assertSame(185000 + 20000, (int) CustomerBalance::query()->where('customer_id', $debtor->id)->value('balance'));

        $credit = StoreCreditMovement::query()->withoutGlobalScopes()->where('customer_id', $favored->id)->sole();
        $this->assertSame(StoreCreditMovement::TYPE_OPENING, $credit->type);
        $this->assertSame(42500, $credit->amount);
        $this->assertSame('2027-12-31', $credit->expires_at->toDateString());
        $this->assertSame(42500, (int) $favored->refresh()->store_credit_balance);

        // El saldo a favor inicial es uno por cliente.
        $again = $this->import(new CustomerBalanceImport, [
            'cliente;tipo;valor',
            '43555666;a_favor;5000',
        ]);
        $this->assertSame('Rosa Elena ya tiene su saldo inicial a favor', $again['failures'][0]['reason']);
        $this->assertSame(42500, (int) $favored->refresh()->store_credit_balance);
    }

    public function test_ordenes_de_compra_abiertas_quedan_enviadas_o_en_parte_sin_mover_inventario(): void
    {
        $supplier = Supplier::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'name' => 'Distribuidora El Trigal', 'tax_id' => '900123456-7', 'is_active' => true,
        ]);
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'cost' => 3600], stock: 4);
        $oil = $this->makeProduct(['sku' => 'ACE-900', 'cost' => 9000, 'tax_rate' => 19], stock: 0);

        $result = $this->import(new OpenPurchaseOrderImport, [
            'numero;proveedor;sku;cantidad;costo;recibido;fecha;fecha_esperada;sede;bodega;plazo;nota',
            'OC-1;900.123.456-7;ARR-1;50;3500;20;20/11/2026;05/12/2026;CEN;;;',
            'OC-1;;ACE-900;24;;;;;;;;',
            'OC-2;Distribuidora el trigal;ARR-1;10;;;;;;;;',
            'OC-3;900123456-7;ARR-1;10;;10;;;;;;',
            'OC-4;900123456-7;ARR-1;10;;;;;;;;',
            'OC-4;900123456-7;ARR-1;5;;;;;;;;',
        ]);

        $this->assertSame(2, $result['created'], json_encode($result['failures'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('la orden OC-3 ya llegó completa: no está abierta', $result['failures'][0]['reason']);
        $this->assertStringContainsString('va dos veces en la orden', $result['failures'][1]['reason']);

        $order = PurchaseOrder::query()->withoutGlobalScopes()->where('legacy_number', 'OC-1')->with('items')->sole();
        $this->assertSame('EM-0001', $order->code);
        $this->assertSame(PurchaseOrder::STATUS_PARTIAL, $order->status);
        $this->assertSame($supplier->id, $order->supplier_id);
        $this->assertSame('2026-11-20', $order->created_at->toDateString());
        $this->assertSame('2026-12-05', $order->expected_at->toDateString());
        $this->assertSame(50 * 3500 + 24 * 9000, $order->total);
        $this->assertEqualsWithDelta(30.0, $order->items->firstWhere('product_id', $rice->id)->pendingQuantity(), 0.001);
        $this->assertSame(9000, $order->items->firstWhere('product_id', $oil->id)->unit_cost);

        $this->assertSame(PurchaseOrder::STATUS_SENT, PurchaseOrder::query()->withoutGlobalScopes()->where('legacy_number', 'OC-2')->value('status'));
        $this->assertSame(0, StockMovement::query()->withoutGlobalScopes()->count(), 'lo recibido ya esta en el inventario inicial');
        $this->assertSame(0, PurchaseOrder::query()->withoutGlobalScopes()->where('company_id', $this->other['company']->id)->count());
    }

    public function test_una_orden_importada_se_termina_de_recibir_por_compras(): void
    {
        Supplier::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'name' => 'Distribuidora El Trigal', 'tax_id' => '900123456-7', 'is_active' => true,
        ]);
        $rice = $this->makeProduct(['sku' => 'ARR-1', 'cost' => 3600], stock: 20);

        $this->import(new OpenPurchaseOrderImport, [
            'numero;proveedor;sku;cantidad;costo;recibido',
            'OC-1;900123456-7;ARR-1;50;3600;20',
        ]);

        $order = PurchaseOrder::query()->withoutGlobalScopes()->with('items')->sole();
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)
            ->withSession($this->withActiveStore())
            ->post(route('purchases.receive', $order), ['items' => [['id' => $order->items->sole()->id, 'received_quantity' => 30, 'unit_cost' => 3600]]])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $order->status);
        $this->assertEqualsWithDelta(50.0, (float) $order->items()->sole()->received_quantity, 0.001);
        // Solo lo que llego ahora entra al inventario: las 20 de antes estaban en el inicial.
        $this->assertEqualsWithDelta(50.0, (float) ProductStock::query()->withoutGlobalScopes()->where('product_id', $rice->id)->sum('quantity'), 0.001);
    }

    public function test_la_vista_previa_no_deja_nada_ni_gasta_consecutivos(): void
    {
        $this->makeProduct(['sku' => 'ARR-1'], stock: 0);

        $preview = $this->import(new SalesHistoryImport, ['numero;fecha;sku;cantidad', 'FV-1;15/10/2026;ARR-1;1'], dryRun: true);
        $this->assertSame(1, $preview['created']);
        $this->assertSame(0, Sale::query()->withoutGlobalScopes()->count());

        $this->import(new SalesHistoryImport, ['numero;fecha;sku;cantidad', 'FV-1;15/10/2026;ARR-1;1']);
        $this->assertSame('IMP-000001', Sale::query()->withoutGlobalScopes()->value('number'));

        // Y la empresa elegida arriba sigue elegida despues de la carga.
        $this->assertSame($this->other['company']->id, TenantContext::superAdminSelectedCompanyId());
    }
}
