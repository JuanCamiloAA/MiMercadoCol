<?php

namespace Tests\Feature;

use App\Models\FiscalDocument;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Service;
use App\Models\User;
use App\Services\PromotionService;
use App\Services\RegisterSessionService;
use App\Services\SaleService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\Concerns\SellsServices;
use Tests\TestCase;

/**
 * El documento cuadra al peso con la venta: subtotal, IVA y total, con cada cosa que mueve un
 * total en la caja. Si no cuadrara, el constructor lo dejaria rechazado con su aviso; aqui se
 * mide que eso no pase y que el IVA por tarifa sume lo de las lineas.
 */
class FiscalTotalsTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase, SellsServices;

    protected User $admin;

    protected RegisterSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->admin = $this->makeUser('admin');
        $this->session = app(RegisterSessionService::class)->open($this->register, $this->admin, 500000);
        $this->goLive();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     */
    protected function sell(array $items, array $extra = [], string $method = SalePayment::METHOD_CASH): Sale
    {
        app(PromotionService::class)->forget();

        // Con efectivo de sobra el servidor calcula el cobro, el redondeo y el cambio.
        $payment = $method === SalePayment::METHOD_CASH
            ? ['method' => SalePayment::METHOD_CASH, 'amount' => 1000000, 'received_amount' => 1000000]
            : ['method' => $method, 'amount' => $extra['amount'] ?? 0];
        unset($extra['amount']);

        return app(SaleService::class)->create([
            'items' => $items,
            'payments' => [$payment],
            ...$extra,
        ], $this->admin, $this->store, $this->session)->refresh();
    }

    protected function assertMirrors(Sale $sale): FiscalDocument
    {
        $document = FiscalDocument::query()->withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->whereIn('document_type', [FiscalDocument::TYPE_POS, FiscalDocument::TYPE_INVOICE])
            ->firstOrFail();

        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status, (string) $document->last_error);
        $this->assertSame((int) $sale->subtotal, (int) $document->subtotal, 'Subtotal');
        $this->assertSame((int) $sale->tax_total, (int) $document->tax_total, 'IVA');
        $this->assertSame((int) $sale->rounding_total, (int) $document->rounding_total, 'Redondeo');
        $this->assertSame((int) $sale->total, (int) $document->total, 'Total');

        // El IVA por tarifa suma lo de las lineas, y las lineas suman el total sin el redondeo.
        $lines = $document->lines()->get();
        $this->assertSame((int) $document->tax_total, array_sum(array_column($document->taxes ?? [], 'amount')));
        $this->assertSame((int) $document->tax_total, (int) $lines->sum('tax_total'));
        $this->assertSame((int) $document->subtotal, (int) $lines->sum('base'));
        $this->assertSame((int) $document->total - (int) $document->rounding_total, (int) $lines->sum('line_total'));

        return $document;
    }

    public function test_articulo_al_peso(): void
    {
        $queso = $this->makeProduct(['name' => 'Queso campesino', 'unit' => 'kg', 'price' => 28900, 'tax_rate' => 5], 20);
        $arroz = $this->makeProduct(['name' => 'Arroz', 'price' => 4300, 'tax_rate' => 19], 20);

        $sale = $this->sell([
            ['product_id' => $queso->id, 'quantity' => 0.735],
            ['product_id' => $arroz->id, 'quantity' => 2],
        ]);

        $document = $this->assertMirrors($sale);

        // Dos tarifas, cada una con lo suyo.
        $this->assertEqualsCanonicalizing([5, 19], array_column($document->taxes, 'rate'));
        $this->assertEqualsWithDelta(0.735, (float) $document->lines()->where('product_id', $queso->id)->value('quantity'), 0.0001);
    }

    public function test_descuento_manual_y_cupon_repartido(): void
    {
        $aceite = $this->makeProduct(['name' => 'Aceite', 'price' => 11900, 'tax_rate' => 19], 20);
        $panela = $this->makeProduct(['name' => 'Panela', 'price' => 3500, 'tax_rate' => 0], 20);
        $leche = $this->makeProduct(['name' => 'Leche', 'price' => 4200, 'tax_rate' => 5], 20);

        $sale = $this->sell([
            ['product_id' => $aceite->id, 'quantity' => 2, 'discount' => 700],
            ['product_id' => $panela->id, 'quantity' => 3],
            ['product_id' => $leche->id, 'quantity' => 1],
        ], ['coupon_discount' => 2500]);

        $this->assertGreaterThan(0, (int) $sale->discount_total);
        $document = $this->assertMirrors($sale);
        $this->assertSame((int) $document->discount_total, (int) $document->lines()->sum('discount'));
    }

    public function test_lleva_tres_paga_dos(): void
    {
        $jabon = $this->makeProduct(['name' => 'Jabón', 'price' => 5900, 'tax_rate' => 19], 30);
        $promotion = Promotion::query()->withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'name' => '3x2 en jabón', 'type' => Promotion::TYPE_N_FOR_M,
            'applies_online' => true, 'applies_pos' => true, 'is_active' => true, 'config' => ['buy' => 3, 'pay' => 2],
        ]);
        $promotion->targets()->create(['target_type' => PromotionTarget::TYPE_PRODUCT, 'target_id' => $jabon->id]);

        $sale = $this->sell([['product_id' => $jabon->id, 'quantity' => 3, 'unit_price' => 5900]]);

        // La promocion regalo uno: el documento lo dice como descuento de la linea.
        $this->assertSame(11800, (int) $sale->total - (int) $sale->rounding_total);
        $document = $this->assertMirrors($sale);
        $this->assertSame(5900, (int) $document->lines()->value('discount'));
    }

    public function test_servicio_cerrado_y_servicio_desglosado(): void
    {
        $flor = $this->makeProduct(['name' => 'Rosa', 'price' => 2500, 'tax_rate' => 19], 50);
        $cinta = $this->makeProduct(['name' => 'Cinta', 'price' => 900, 'tax_rate' => 19], 50);

        $ramo = $this->makeService('Ramo armado', 25000, [[$flor, 6], [$cinta, 1]], Service::PRICING_BUNDLED, ['tax_rate' => 19]);
        $arreglo = $this->makeService('Arreglo a la medida', 4000, [[$flor, 3], [$cinta, 2]], Service::PRICING_ITEMIZED, ['tax_rate' => 19]);

        $bundled = $this->sell([['service_id' => $ramo->id, 'quantity' => 1]]);
        $this->assertMirrors($bundled);

        $itemized = $this->sell([['service_id' => $arreglo->id, 'quantity' => 1]]);
        $this->assertMirrors($itemized);
    }

    public function test_domicilio_sin_articulo(): void
    {
        $arroz = $this->makeProduct(['name' => 'Arroz', 'price' => 4300, 'tax_rate' => 19], 20);

        $sale = $this->sell([
            ['product_id' => $arroz->id, 'quantity' => 1],
            ['description' => 'Domicilio', 'quantity' => 1, 'unit_price' => 5000, 'tax_rate' => 0],
        ]);

        $document = $this->assertMirrors($sale);
        $this->assertSame(5000, (int) $document->lines()->whereNull('product_id')->whereNull('service_id')->value('line_total'));
    }

    public function test_redondeo_hacia_arriba_y_hacia_abajo(): void
    {
        app(SettingsService::class)->set($this->company->id, 'pos.cash_rounding', 100);

        // 4.270 sube a 4.300; 4.230 baja a 4.200.
        $up = $this->makeProduct(['name' => 'Galletas', 'price' => 4270, 'tax_rate' => 19], 20);
        $down = $this->makeProduct(['name' => 'Chocolatina', 'price' => 4230, 'tax_rate' => 19], 20);

        $rounded = $this->sell([['product_id' => $up->id, 'quantity' => 1]]);
        $this->assertSame(30, (int) $rounded->rounding_total);
        $this->assertSame(30, (int) $this->assertMirrors($rounded)->rounding_total);

        $rounded = $this->sell([['product_id' => $down->id, 'quantity' => 1]]);
        $this->assertSame(-30, (int) $rounded->rounding_total);
        $this->assertSame(-30, (int) $this->assertMirrors($rounded)->rounding_total);

        // Con tarjeta no se redondea.
        $card = $this->sell([['product_id' => $up->id, 'quantity' => 1]], ['amount' => 4270], SalePayment::METHOD_CARD);
        $this->assertSame(0, (int) $this->assertMirrors($card)->rounding_total);
    }
}
