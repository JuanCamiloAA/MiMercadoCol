<?php

namespace Tests\Feature;

use App\Fiscal\DianCatalog;
use App\Models\Cart;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * La factura electronica de los pedidos: la casilla del checkout y del pedido de mostrador, la
 * foto `orders.invoice_data` y la venta de la entrega facturada a ese nombre. El cliente baja el
 * PDF desde «Mis pedidos», y solo el suyo.
 */
class FiscalOrdersTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $admin;

    protected Customer $customer;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        $this->shopAt();
        $this->admin = $this->makeUser('admin');
        $this->customer = $this->makeCustomer([
            'name' => 'Luz Marina Restrepo',
            'email' => 'luz@correo.co',
            'is_online_user' => true,
            'password' => Hash::make('Cliente123*'),
            'address' => 'Calle 30 # 65-12',
        ]);
        $this->product = $this->makeProduct(['price' => 11900, 'online_price' => 11900, 'tax_rate' => 19, 'is_online_visible' => true], 40);
    }

    /** Los datos de una empresa a cuyo nombre se pide la factura. */
    protected function companyInvoice(array $overrides = []): array
    {
        return [
            'document_type' => 'NIT',
            'document_number' => '800.197.268',
            'check_digit' => DianCatalog::checkDigit('800197268'),
            'person_type' => DianCatalog::PERSON_LEGAL,
            'name' => 'Distribuidora El Trébol S.A.S.',
            'email' => 'compras@eltrebol.co',
            'address' => 'Calle 10 # 20-30',
            'municipality_code' => '05001',
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
            ...$overrides,
        ];
    }

    protected function checkout(array $extra = [])
    {
        $this->actingAs($this->customer, 'customer');

        $this->post(route('storefront.cart.store'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->assertGreaterThan(0, app(CartService::class)->summary(Cart::query()->withoutGlobalScopes()->latest('id')->firstOrFail(), $this->store)['count']);

        return $this->from(route('storefront.checkout.create'))->post(route('storefront.checkout.store'), [
            'delivery_address' => 'Calle 30 # 65-12',
            'payment_method' => Order::PAYMENT_CASH_ON_DELIVERY,
            ...$extra,
        ]);
    }

    protected function deliver(Order $order): Order
    {
        foreach ([Order::STATUS_PICKING, Order::STATUS_READY, Order::STATUS_ON_ROUTE, Order::STATUS_DELIVERED] as $status) {
            app(OrderService::class)->changeStatus($order->refresh(), $status, $this->admin);
        }

        return $order->refresh();
    }

    public function test_con_el_modulo_apagado_la_casilla_no_existe_ni_estorba(): void
    {
        $this->actingAs($this->customer, 'customer');
        $this->post(route('storefront.cart.store'), ['product_id' => $this->product->id, 'quantity' => 1]);

        $this->get(route('storefront.checkout.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Storefront/Checkout')->where('einvoice', null));

        // Un navegador viejo con la casilla puesta: sin modulo no se valida ni se guarda.
        $this->checkout(['invoice_requested' => true, 'invoice' => ['document_type' => 'NIT']])->assertSessionHasNoErrors();

        $order = Order::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertNull($order->invoice_data);

        $this->deliver($order);
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());
    }

    public function test_el_checkout_prellena_la_factura_con_la_cuenta_del_cliente(): void
    {
        $this->goLive();
        $this->customer->forceFill(['document_type' => 'CC', 'document_number' => '43123456', 'municipality_code' => '05001', 'person_type' => DianCatalog::PERSON_NATURAL])->save();

        $this->actingAs($this->customer, 'customer');
        $this->post(route('storefront.cart.store'), ['product_id' => $this->product->id, 'quantity' => 1]);

        $this->get(route('storefront.checkout.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('einvoice.data.document_number', '43123456')
                ->where('einvoice.data.email', 'luz@correo.co')
                ->where('einvoice.data.municipality_code', '05001')
                ->where('einvoice.municipality_label', 'Medellín, Antioquia')
                ->has('einvoice.document_types', count(Customer::DOCUMENT_TYPES))
                ->has('einvoice.person_types', 2)
                ->has('einvoice.responsibilities'));
    }

    public function test_pedir_factura_exige_los_datos_completos_y_con_mensajes_claros(): void
    {
        $this->goLive();

        $response = $this->checkout([
            'invoice_requested' => true,
            'invoice' => $this->companyInvoice(['email' => 'no-es-correo', 'municipality_code' => '', 'check_digit' => '1', 'responsibilities' => []]),
        ]);

        $response->assertSessionHasErrors(['invoice.email', 'invoice.municipality_code', 'invoice.check_digit', 'invoice.responsibilities']);
        $errors = session('errors');
        $this->assertSame('Ese correo no es válido.', $errors->first('invoice.email'));
        $this->assertSame('Elige el municipio.', $errors->first('invoice.municipality_code'));
        $this->assertSame('El dígito de verificación no corresponde al NIT.', $errors->first('invoice.check_digit'));
        $this->assertSame(0, Order::query()->withoutGlobalScopes()->count());
    }

    public function test_el_pedido_guarda_la_foto_y_la_entrega_sale_facturada_a_ese_nombre(): void
    {
        $this->goLive();

        $this->checkout(['invoice_requested' => true, 'invoice' => $this->companyInvoice()])->assertSessionHasNoErrors();

        $order = Order::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('800197268', $order->invoice_data['document_number']);
        $this->assertSame(DianCatalog::checkDigit('800197268'), $order->invoice_data['check_digit']);
        $this->assertSame('Distribuidora El Trébol S.A.S.', $order->invoice_data['name']);
        $this->assertSame(['O-13'], $order->invoice_data['responsibilities']);

        // La foto es del pedido: la ficha del cliente no cambia.
        $this->assertNull($this->customer->fresh()->municipality_code);
        $this->assertSame('luz@correo.co', $this->customer->fresh()->email);

        // Antes de entregar no hay venta ni factura que bajar.
        $this->get(route('storefront.orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page->where('order.invoice_url', null));

        $order = $this->deliver($order);
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $order->sale_id)->firstOrFail();

        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertTrue((bool) $document->invoice_requested);
        $this->assertSame('800197268', $document->buyer['id_number']);
        $this->assertSame('compras@eltrebol.co', $document->buyer['email']);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertNotNull($document->pdf_path);

        $url = route('storefront.orders.invoice', $order);

        $this->actingAs($this->customer, 'customer');
        $this->get(route('storefront.orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page->where('order.invoice_url', $url));
        $this->get(route('storefront.orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data.0.invoice_url', $url));

        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');

        // Otro cliente no la baja.
        $other = $this->makeCustomer(['email' => 'otro@correo.co', 'is_online_user' => true, 'password' => Hash::make('Cliente123*')]);
        $this->actingAs($other, 'customer')->get($url)->assertForbidden();

        // Sin sesion de cliente, a ingresar.
        auth('customer')->logout();
        $this->get($url)->assertRedirect();
    }

    public function test_sin_la_casilla_el_pedido_sale_a_consumidor_final(): void
    {
        $this->goLive();

        $this->checkout()->assertSessionHasNoErrors();
        $order = $this->deliver(Order::query()->withoutGlobalScopes()->firstOrFail());

        $this->assertNull($order->invoice_data);
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $order->sale_id)->firstOrFail();
        $this->assertTrue($document->isFinalConsumer());
        $this->assertFalse((bool) $document->invoice_requested);
    }

    public function test_el_pedido_de_mostrador_ofrece_la_misma_opcion(): void
    {
        $this->goLive();
        $client = $this->fiscalCustomer();

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('einvoice.document_types')
                ->where('customers', fn ($customers) => collect($customers)->firstWhere('value', $client->id)['fiscal']['document_number'] === '800197268'));

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->post(route('orders.store'), [
            'customer_id' => $client->id,
            'delivery_address' => 'Calle 10 # 20-30',
            'payment_method' => Order::PAYMENT_CASH_ON_DELIVERY,
            'delivery_fee' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
            'invoice_requested' => true,
            'invoice' => $this->companyInvoice(['name' => 'Otra razón social S.A.S.']),
        ])->assertSessionHasNoErrors();

        $order = Order::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('Otra razón social S.A.S.', $order->invoice_data['name']);

        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.invoice.name', 'Otra razón social S.A.S.')
                ->where('order.invoice.document', 'NIT 800197268-'.DianCatalog::checkDigit('800197268')));

        $order = $this->deliver($order);
        $document = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $order->sale_id)->firstOrFail();
        $this->assertSame('Otra razón social S.A.S.', $document->buyer['name']);
    }

    public function test_el_pedido_de_mostrador_sin_modulo_no_cambia(): void
    {
        $this->actingAs($this->admin)->withSession($this->withActiveStore())->get(route('orders.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('einvoice', null)
                ->where('customers.0.fiscal', null));
    }

    public function test_el_buscador_de_municipios_de_la_tienda_pide_sesion_de_cliente(): void
    {
        $this->seedMunicipalities();

        // `customer.auth` manda a ingresar, tambien a quien pide JSON.
        $this->getJson(route('storefront.municipalities', ['q' => 'medel']))->assertRedirect();

        $this->actingAs($this->customer, 'customer')
            ->getJson(route('storefront.municipalities', ['q' => 'medel']))
            ->assertOk()
            ->assertJsonPath('data.0.value', '05001');

        $this->assertContains('municipios', Company::RESERVED_SLUGS);
    }
}
