<?php

namespace Tests\Feature;

use App\Fiscal\DianCatalog;
use App\Models\BillingCycle;
use App\Models\Company;
use App\Models\CompanyMembershipEvent;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProfile;
use App\Models\FiscalProviderAccount;
use App\Models\MembershipCharge;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\Fiscal\FiscalActivation;
use App\Support\PlatformIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * Las facturas de membresía: cada cobro genera la suya, los pagos a mano la abonan y la renovación
 * llega cuando queda en cero; la nota crédito del retiro salda lo pendiente y deja por devolver lo
 * pagado; la plataforma las emite como factura y nota crédito electrónicas con su propio emisor.
 */
class MembershipInvoicingTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $super;

    protected MembershipPlan $plan;

    protected BillingCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedEnvironment();
        $this->super = $this->makeSuperAdmin();

        ['plan' => $plan, 'cycle' => $cycle] = $this->makePlan(['name' => 'Pyme', 'slug' => 'pyme', 'monthly_price' => 119000]);
        $this->plan = $plan;
        $this->cycle = $cycle;
        $this->putCompanyOnPlan($plan, $cycle);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function pay(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->super)->post(route('platform.membership_billing.payments.store'), [
            'company_id' => $this->company->id,
            'plan_id' => $this->plan->id,
            'cycle_id' => $this->cycle->id,
            'amount' => 119000,
            'means' => '47',
            'reference' => 'TRF-001',
            'paid_on' => now()->setTimezone('America/Bogota')->toDateString(),
            ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function charge(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->super)->post(route('platform.membership_billing.store'), [
            'company_id' => $this->company->id,
            'plan_id' => $this->plan->id,
            'cycle_id' => $this->cycle->id,
            'amount' => 119000,
            ...$overrides,
        ]);
    }

    protected function invoice(): MembershipInvoice
    {
        return MembershipInvoice::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    }

    /** La plataforma emitiendo con el conector de prueba: perfil activo, cuenta y numeración propias. */
    protected function issuerLive(): Company
    {
        $issuer = PlatformIssuer::company();
        $this->fiscalProfile($issuer);
        $this->fiscalAccount($issuer);

        foreach ([FiscalDocument::TYPE_INVOICE => 'FM', FiscalDocument::TYPE_CREDIT_NOTE => 'NCM'] as $type => $prefix) {
            FiscalNumberingRange::query()->withoutGlobalScopes()->create([
                'company_id' => $issuer->id,
                'environment' => FiscalProviderAccount::ENV_PRODUCTION,
                'document_type' => $type,
                'resolution_number' => '18760000009',
                'resolution_date' => now()->subMonth()->toDateString(),
                'prefix' => $prefix,
                'from_number' => 1,
                'to_number' => 5000,
                'valid_from' => now()->subMonth()->toDateString(),
                'valid_to' => now()->addYear()->toDateString(),
                'is_active' => true,
            ]);
        }

        app(FiscalActivation::class)->forget((int) $issuer->id);

        return $issuer;
    }

    /** Los datos con que la plataforma le factura a la empresa, completos. */
    protected function completeBillingData(): void
    {
        $this->seedMunicipalities();

        $this->actingAs($this->super)->put(route('companies.billing.update', $this->company), [
            'document_type' => 'NIT',
            'document_number' => '900123456',
            'check_digit' => DianCatalog::checkDigit('900123456'),
            'person_type' => DianCatalog::PERSON_LEGAL,
            'name' => 'Supermercados La Canasta S.A.S.',
            'email' => 'contabilidad@lacanasta.co',
            'phone' => '6015551234',
            'address' => 'Carrera 7 # 72-10',
            'municipality_code' => '11001',
            'postal_code' => '110221',
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
        ])->assertSessionHasNoErrors();
    }

    public function test_un_pago_sin_factura_la_crea_pagada_y_renueva(): void
    {
        $endsBefore = $this->company->membership_ends_at->copy();

        $this->pay()->assertSessionHasNoErrors()->assertRedirect();

        $invoice = $this->invoice();
        $this->assertSame('FM-000001', $invoice->number);
        $this->assertSame(MembershipInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(MembershipInvoice::SOURCE_PLATFORM, $invoice->source);
        $this->assertSame(119000, (int) $invoice->total);
        $this->assertSame(119000, (int) $invoice->paid_total);
        // El precio incluye el IVA del 19 %: 100.000 de base y 19.000 de impuesto.
        $this->assertSame(100000, (int) $invoice->subtotal);
        $this->assertSame(19000, (int) $invoice->tax_total);
        $this->assertNotNull($invoice->renewed_at);

        $charge = MembershipCharge::query()->where('membership_invoice_id', $invoice->id)->sole();
        $this->assertSame(MembershipCharge::STATUS_APPROVED, $charge->status);
        $this->assertSame(MembershipCharge::METHOD_MANUAL, $charge->method);
        $this->assertSame('47', $charge->payment_means);
        $this->assertSame('TRF-001', $charge->external_reference);

        // El periodo que pagó empieza donde terminaba el anterior.
        $this->assertTrue($this->company->fresh()->membership_ends_at->equalTo($endsBefore->copy()->addMonthNoOverflow()));
        $this->assertTrue(CompanyMembershipEvent::query()->where('company_id', $this->company->id)->where('type', CompanyMembershipEvent::INVOICED)->exists());
        $this->assertTrue(CompanyMembershipEvent::query()->where('company_id', $this->company->id)->where('type', CompanyMembershipEvent::RENEWED)->exists());
    }

    public function test_un_valor_distinto_del_precio_pide_motivo(): void
    {
        $this->pay(['amount' => 99000])->assertSessionHasErrors('price_reason');
        $this->assertSame(0, MembershipInvoice::query()->count());
        $this->assertSame(0, MembershipCharge::query()->count());

        $this->pay(['amount' => 99000, 'price_reason' => 'Descuento por pago anticipado'])->assertSessionHasNoErrors();

        $invoice = $this->invoice();
        $this->assertSame(99000, (int) $invoice->total);
        $this->assertSame(119000, (int) $invoice->list_price);
        $this->assertSame('Descuento por pago anticipado', $invoice->price_reason);
    }

    public function test_el_soporte_del_pago_queda_en_el_disco_privado(): void
    {
        $this->pay(['receipt' => UploadedFile::fake()->create('soporte.pdf', 80, 'application/pdf')])->assertSessionHasNoErrors();

        $charge = MembershipCharge::query()->sole();
        $this->assertNotNull($charge->receipt_path);
        Storage::disk('local')->assertExists($charge->receipt_path);

        $this->actingAs($this->super)->get(route('platform.membership_billing.payments.receipt', $charge))->assertOk();
    }

    public function test_generar_cobro_la_deja_por_pagar_y_los_abonos_la_saldan(): void
    {
        $endsBefore = $this->company->membership_ends_at->copy();

        $this->charge()->assertSessionHasNoErrors();
        $invoice = $this->invoice();
        $this->assertSame(MembershipInvoice::STATUS_PENDING, $invoice->status);
        $this->assertNotNull($invoice->due_at);
        $this->assertTrue($this->company->fresh()->membership_ends_at->equalTo($endsBefore));

        // Abono parcial: la factura queda con saldo y la membresía no se mueve.
        $this->pay(['invoice_id' => $invoice->id, 'amount' => 40000, 'plan_id' => null, 'cycle_id' => null])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(MembershipInvoice::STATUS_PARTIAL, $invoice->status);
        $this->assertSame(79000, $invoice->balance());
        $this->assertTrue($this->company->fresh()->membership_ends_at->equalTo($endsBefore));
        $this->assertTrue(CompanyMembershipEvent::query()->where('type', CompanyMembershipEvent::PAYMENT_RECEIVED)->exists());

        // No se abona más de lo que se debe.
        $this->pay(['invoice_id' => $invoice->id, 'amount' => 80000, 'plan_id' => null, 'cycle_id' => null])->assertSessionHasErrors('amount');

        // El que la deja en cero renueva, una sola vez.
        $this->pay(['invoice_id' => $invoice->id, 'amount' => 79000, 'plan_id' => null, 'cycle_id' => null])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(MembershipInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(2, $invoice->charges()->count());
        $this->assertTrue($this->company->fresh()->membership_ends_at->equalTo($endsBefore->copy()->addMonthNoOverflow()));
        $this->assertSame(1, CompanyMembershipEvent::query()->where('company_id', $this->company->id)->where('type', CompanyMembershipEvent::RENEWED)->count());
    }

    public function test_con_una_factura_abierta_no_se_genera_otra_y_el_pago_suelto_la_abona(): void
    {
        $this->charge()->assertSessionHasNoErrors();
        $this->charge()->assertSessionHasErrors('invoice_id');

        // Un pago sin decir la factura, con una abierta: se pide que se le abone a esa.
        $this->pay()->assertSessionHasErrors('invoice_id');
        $this->assertSame(1, MembershipInvoice::query()->count());
    }

    public function test_nota_credito_sobre_una_factura_sin_pagar_solo_salda(): void
    {
        $this->charge()->assertSessionHasNoErrors();
        $invoice = $this->invoice();

        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $invoice), [
            'mode' => MembershipCreditNote::MODE_FULL,
            'reason' => 'La empresa desistió antes de pagar',
            'cancels_membership' => true,
        ])->assertSessionHasNoErrors();

        $note = MembershipCreditNote::query()->sole();
        $this->assertSame('NCM-000001', $note->number);
        $this->assertSame(119000, (int) $note->amount);
        $this->assertSame(119000, (int) $note->applied_to_balance);
        $this->assertSame(0, (int) $note->refund_amount);
        $this->assertSame(MembershipInvoice::STATUS_CREDITED, $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->balance());

        // La factura era del periodo siguiente: sigue activa hasta el final del que ya tenía.
        $company = $this->company->fresh();
        $this->assertSame(Company::MEMBERSHIP_ACTIVE, $company->membership_status);
        $this->assertNotNull($company->membership_withdrawn_at);
        $this->assertFalse((bool) $company->auto_renew);
    }

    public function test_nota_credito_sobre_lo_pagado_queda_por_devolver_y_se_registra_la_devolucion(): void
    {
        $this->pay()->assertSessionHasNoErrors();
        $invoice = $this->invoice();

        // Diez días dentro del periodo que pagó.
        $this->travelTo($invoice->period_starts_at->copy()->addDays(10));

        $options = app(\App\Services\Membership\MembershipInvoiceService::class)->creditOptions($invoice->fresh());
        $this->assertNotNull($options['prorated']);
        $this->assertLessThan($options['prorated']['period_days'], $options['prorated']['unused_days']);
        $this->assertGreaterThan(0, $options['prorated']['amount']);

        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $invoice), [
            'mode' => MembershipCreditNote::MODE_PRORATED,
            'reason' => 'Cierre del local',
            'cancels_membership' => true,
        ])->assertSessionHasNoErrors();

        $note = MembershipCreditNote::query()->sole();
        $this->assertSame($options['prorated']['amount'], (int) $note->amount);
        $this->assertSame(0, (int) $note->applied_to_balance);
        $this->assertSame((int) $note->amount, (int) $note->refund_amount);
        $this->assertSame($options['prorated']['unused_days'], (int) $note->unused_days);
        $this->assertSame(MembershipInvoice::STATUS_REFUND_DUE, $invoice->fresh()->status);

        // El periodo en curso: el retiro corre desde ya.
        $this->assertSame(Company::MEMBERSHIP_CANCELLED, $this->company->fresh()->membership_status);

        $this->actingAs($this->super)->post(route('platform.membership_billing.refund', $note), [
            'means' => '47',
            'reference' => 'DEV-77',
            'refunded_on' => now()->setTimezone('America/Bogota')->toDateString(),
            'receipt' => UploadedFile::fake()->create('devolucion.pdf', 60, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $note->refresh();
        $this->assertSame(0, $note->refundPending());
        $this->assertSame('DEV-77', $note->refund_reference);
        Storage::disk('local')->assertExists($note->refund_receipt_path);
        $this->assertSame(MembershipInvoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->balance());

        // No se devuelve dos veces.
        $this->actingAs($this->super)->post(route('platform.membership_billing.refund', $note), [
            'means' => '47',
            'refunded_on' => now()->setTimezone('America/Bogota')->toDateString(),
        ])->assertSessionHasErrors('means');
    }

    public function test_nota_a_criterio_no_pasa_de_lo_acreditable_y_sin_retiro_no_cancela(): void
    {
        $this->pay()->assertSessionHasNoErrors();
        $invoice = $this->invoice();

        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $invoice), [
            'mode' => MembershipCreditNote::MODE_CUSTOM,
            'amount' => 200000,
            'reason' => 'Ajuste',
            'cancels_membership' => false,
        ])->assertSessionHasErrors('amount');

        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $invoice), [
            'mode' => MembershipCreditNote::MODE_CUSTOM,
            'amount' => 19000,
            'reason' => 'Compensación por caída del servicio',
            'cancels_membership' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame(19000, (int) MembershipCreditNote::query()->sole()->refund_amount);
        $company = $this->company->fresh();
        $this->assertSame(Company::MEMBERSHIP_ACTIVE, $company->membership_status);
        $this->assertNull($company->membership_withdrawn_at);
    }

    public function test_la_empresa_que_se_retiro_termina_sin_gracia_al_vencer(): void
    {
        $this->charge()->assertSessionHasNoErrors();
        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $this->invoice()), [
            'mode' => MembershipCreditNote::MODE_FULL,
            'reason' => 'Retiro',
            'cancels_membership' => true,
        ])->assertSessionHasNoErrors();

        $this->travelTo($this->company->fresh()->membership_ends_at->copy()->addHour());
        $this->artisan('membership:process')->assertSuccessful();

        $company = $this->company->fresh();
        $this->assertSame(Company::MEMBERSHIP_CANCELLED, $company->membership_status);
        $this->assertNull($company->grace_ends_at);
    }

    public function test_la_renovacion_programada_se_factura_aunque_no_haya_pasarela(): void
    {
        $this->company->forceFill(['auto_renew' => true, 'next_charge_at' => now()->subMinute()])->save();

        $this->artisan('membership:process')->assertSuccessful();

        $invoice = $this->invoice();
        $this->assertSame(MembershipInvoice::SOURCE_RENEWAL, $invoice->source);
        $this->assertSame(MembershipInvoice::STATUS_PENDING, $invoice->status);
        $this->assertSame(119000, (int) $invoice->total);

        // La ronda siguiente no factura otra vez el mismo periodo.
        $this->artisan('membership:process')->assertSuccessful();
        $this->assertSame(1, MembershipInvoice::query()->count());
    }

    public function test_sin_emisor_activo_no_sale_documento_y_al_activarlo_se_emite_y_se_corrige(): void
    {
        $this->pay()->assertSessionHasNoErrors();
        $invoice = $this->invoice();
        $this->assertSame(0, FiscalDocument::query()->withoutGlobalScopes()->count());

        $this->issuerLive();
        $this->completeBillingData();

        $this->actingAs($this->super)->post(route('platform.membership_billing.issue', $invoice))->assertSessionHasNoErrors();

        $document = FiscalDocument::query()->withoutGlobalScopes()->where('membership_invoice_id', $invoice->id)->sole();
        $this->assertSame(PlatformIssuer::id(), (int) $document->company_id);
        // La factura guardó los datos que tenía al nacer, sin municipio: el documento nace rechazado.
        $this->assertSame(FiscalDocument::STATUS_REJECTED, $document->status);
        // Ya pagada: sale de contado, con el medio del pago.
        $this->assertSame(FiscalDocument::PAYMENT_FORM_CASH, $document->payment_form);
        $this->assertSame('47', $document->payments[0]['means'] ?? null);

        $this->actingAs($this->super)->post(route('platform.membership_billing.issue', $invoice))->assertSessionHasErrors('invoice');

        // «Corregir y reenviar» toma los datos de facturación de hoy, en la factura y en el documento.
        $this->actingAs($this->super)->post(route('platform.einvoicing.issuer.documents.rebuild', $document->id))->assertSessionHasNoErrors();
        $document->refresh();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status, (string) $document->last_error);
        $this->assertSame('11001', $invoice->fresh()->buyer['municipality']['code'] ?? null);
    }

    public function test_con_el_emisor_activo_la_factura_y_la_nota_salen_electronicas(): void
    {
        $issuer = $this->issuerLive();
        $this->completeBillingData();

        $this->charge()->assertSessionHasNoErrors();
        $invoice = $this->invoice();

        $document = FiscalDocument::query()->withoutGlobalScopes()->where('membership_invoice_id', $invoice->id)->whereNull('membership_credit_note_id')->sole();
        $this->assertSame((int) $issuer->id, (int) $document->company_id);
        $this->assertSame(FiscalDocument::TYPE_INVOICE, $document->document_type);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status, (string) $document->last_error);
        $this->assertSame('FM1', $document->full_number);
        // Nadie la ha pagado: sale a crédito.
        $this->assertSame(FiscalDocument::PAYMENT_FORM_CREDIT, $document->payment_form);
        $this->assertSame(119000, (int) $document->total);
        $this->assertSame('900123456', $document->buyer['id_number'] ?? null);

        $this->actingAs($this->super)->post(route('platform.membership_billing.credit', $invoice), [
            'mode' => MembershipCreditNote::MODE_FULL,
            'reason' => 'Retiro',
            'cancels_membership' => true,
        ])->assertSessionHasNoErrors();

        $note = FiscalDocument::query()->withoutGlobalScopes()->whereNotNull('membership_credit_note_id')->sole();
        $this->assertSame(FiscalDocument::TYPE_CREDIT_NOTE, $note->document_type);
        $this->assertSame($document->id, (int) $note->corrects_document_id);
        $this->assertSame(DianCatalog::CORRECTION_CANCEL, $note->correction_concept);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $note->status, (string) $note->last_error);
        $this->assertSame('NCM1', $note->full_number);

        // La empresa ve las dos en su bandeja de plataforma, no en la de ninguna empresa.
        $this->actingAs($this->super)->get(route('platform.einvoicing.issuer.documents.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/Documents')->has('documents.data', 2));
    }

    public function test_sin_datos_de_facturacion_completos_el_documento_nace_rechazado(): void
    {
        $this->issuerLive();

        $this->charge()->assertSessionHasNoErrors();

        $document = FiscalDocument::query()->withoutGlobalScopes()->where('membership_invoice_id', $this->invoice()->id)->sole();
        $this->assertSame(FiscalDocument::STATUS_REJECTED, $document->status);
        $this->assertNull($document->full_number);
    }

    public function test_el_emisor_de_la_plataforma_no_aparece_como_empresa(): void
    {
        $issuer = PlatformIssuer::company();

        $this->assertFalse(Company::query()->whereKey($issuer->id)->exists());
        $this->assertTrue(Company::withIssuer()->whereKey($issuer->id)->exists());
        $this->assertTrue(PlatformIssuer::is($issuer->id));

        $this->actingAs($this->super)->get(route('companies.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('companies.data', fn ($rows) => collect($rows)->doesntContain('id', $issuer->id)));

        $this->actingAs($this->super)->get(route('companies.edit', $issuer->id))->assertNotFound();
    }

    public function test_la_configuracion_del_emisor_es_la_de_la_plataforma(): void
    {
        $this->actingAs($this->super)->post(route('platform.einvoicing.issuer.start'))->assertRedirect(route('platform.einvoicing.issuer.setup', ['tab' => 'company']));

        $issuerId = PlatformIssuer::id();
        $this->assertTrue(FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $issuerId)->exists());
        // La empresa del panel no empezó nada.
        $this->assertFalse(FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->exists());

        $this->actingAs($this->super)->get(route('platform.einvoicing.issuer.setup'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('EInvoicing/Setup')->where('company.is_platform', true));

        $this->seedMunicipalities();
        $this->actingAs($this->super)->put(route('platform.einvoicing.issuer.profile.update'), [
            'legal_name' => 'Plataforma de Comercio S.A.S.',
            'trade_name' => 'VentaIO',
            'person_type' => DianCatalog::PERSON_LEGAL,
            'tax_number' => '901555666',
            'check_digit' => DianCatalog::checkDigit('901555666'),
            'vat_responsible' => true,
            'responsibilities' => ['O-13'],
            'economic_activity' => '6201',
            'municipality_code' => '11001',
            'address' => 'Calle 100 # 10-20',
            'email' => 'facturas@plataforma.co',
        ])->assertSessionHasNoErrors();

        $issuer = Company::withIssuer()->findOrFail($issuerId);
        $this->assertSame('Plataforma de Comercio S.A.S.', $issuer->legal_name);
        $this->assertSame('VentaIO', $issuer->name);
        // El NIT vive en el perfil fiscal: el de la ficha es un marcador que no choca con ninguna empresa.
        $this->assertSame(PlatformIssuer::TAX_ID_PLACEHOLDER, $issuer->tax_id);
        $this->assertSame('901555666', FiscalProfile::query()->withoutGlobalScopes()->where('company_id', $issuerId)->value('tax_number'));
    }

    public function test_la_empresa_ve_y_descarga_solo_sus_facturas(): void
    {
        $this->pay()->assertSessionHasNoErrors();
        $invoice = $this->invoice();
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->get(route('settings.index', ['pestana' => 'membresia']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('membership.invoices.0.number', 'FM-000001'));

        $this->actingAs($admin)->get(route('settings.membership.invoice', $invoice))->assertOk();

        // La de otra empresa no existe para ella.
        ['company' => $other] = $this->makeOtherCompany();
        $foreign = MembershipInvoice::query()->create([
            ...$invoice->only(['source', 'concept', 'currency', 'tax_rate', 'subtotal', 'tax_total', 'total', 'status']),
            'company_id' => $other->id,
            'number' => 'FM-000099',
            'issued_at' => now(),
        ]);
        $this->actingAs($admin)->get(route('settings.membership.invoice', $foreign))->assertNotFound();

        // Y no entra a Cobros de membresía.
        $this->actingAs($admin)->get(route('platform.membership_billing.index'))->assertForbidden();
    }

    public function test_el_listado_y_la_factura_abren_con_sus_cifras(): void
    {
        $this->charge()->assertSessionHasNoErrors();
        $invoice = $this->invoice();

        $this->actingAs($this->super)->get(route('platform.membership_billing.index', ['status' => 'open']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/MembershipBilling/Index')
                ->has('invoices.data', 1)
                ->where('summary.receivable', 119000)
                ->where('summary.open_count', 1));

        $this->actingAs($this->super)->get(route('platform.membership_billing.show', $invoice))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/MembershipBilling/Show')
                ->where('invoice.balance', 119000)
                ->where('invoice.credit_options.full.amount', 119000)
                ->where('context.open_invoice.id', $invoice->id));

        $this->actingAs($this->super)->get(route('platform.membership_billing.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->super)->get(route('companies.edit', ['company' => $this->company, 'pestana' => 'cobros']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('billing.invoices', 1)->where('billing.context.open_invoice.number', 'FM-000001'));
    }
}
