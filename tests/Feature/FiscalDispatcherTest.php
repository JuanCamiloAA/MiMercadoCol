<?php

namespace Tests\Feature;

use App\Fiscal\Providers\GenericApiProvider;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Realtime\Topics;
use App\Services\Fiscal\FiscalDispatcher;
use App\Services\RegisterSessionService;
use App\Services\SaleService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesCompanyEnvironment;
use Tests\Concerns\CreatesFiscalSetup;
use Tests\TestCase;

/**
 * El despachador contra el conector generico (el contrato del Anexo B): firma, llave de
 * idempotencia, 4xx contra 5xx, reintentos con su espera, `processing` que se relee, el proveedor
 * que no tiene el documento, el envio que murio a medias y la nota que espera a su original.
 * Reintentar nunca renumera.
 */
class FiscalDispatcherTest extends TestCase
{
    use CreatesCompanyEnvironment, CreatesFiscalSetup, RefreshDatabase;

    protected User $admin;

    protected RegisterSession $session;

    protected FiscalProviderAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEnvironment();
        Storage::fake('local');
        $this->admin = $this->makeUser('admin');
        $this->session = app(RegisterSessionService::class)->open($this->register, $this->admin, 200000);

        $this->fiscalProfile();
        $this->account = $this->genericAccount();

        foreach (FiscalDocument::TYPES as $type) {
            $this->fiscalRange($type);
        }

        PaymentMethod::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->whereNull('dian_means_code')->update(['dian_means_code' => 'ZZZ']);
    }

    protected function sell(): Sale
    {
        $product = $this->makeProduct(['price' => 11900, 'tax_rate' => 19], 100);

        return app(SaleService::class)->create([
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['method' => SalePayment::METHOD_CARD, 'amount' => 23800]],
        ], $this->admin, $this->store, $this->session)->load('items');
    }

    protected function documentOf(Sale $sale): FiscalDocument
    {
        return FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();
    }

    /**
     * La respuesta estandar del contrato para lo que se pida.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function reply(string $status, int $http = 200, array $extra = []): callable
    {
        return function (ClientRequest $request) use ($status, $http, $extra) {
            $uuid = $request->method() === 'POST' ? ($request->data()['uuid'] ?? null) : Str::afterLast($request->url(), '/');

            return Http::response([
                'status' => $status,
                'cufe' => $status === 'accepted' ? hash('sha384', (string) $uuid) : null,
                'qr' => $status === 'accepted' ? 'https://catalogo-vpfe.dian.gov.co/document/searchqr?documentkey='.$uuid : null,
                'id' => 'prov-'.$uuid,
                'messages' => [],
                ...$extra,
            ], $http);
        };
    }

    /** @return list<ClientRequest> */
    protected function posts(): array
    {
        return array_values(array_filter($this->fiscalApiRequests, fn (ClientRequest $request) => $request->method() === 'POST'));
    }

    protected function passMinutes(int $minutes): void
    {
        $this->travel($minutes)->minutes();
    }

    public function test_el_envio_va_firmado_con_su_llave_de_idempotencia_y_se_lee_la_respuesta(): void
    {
        $this->fakeFiscalApi($this->reply('accepted'));

        $document = $this->documentOf($this->sell());

        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertSame(hash('sha384', $document->uuid), $document->cufe);
        $this->assertSame('prov-'.$document->uuid, $document->provider_document_id);
        $this->assertSame('POS1', $document->full_number);

        [$post] = $this->posts();
        $this->assertSame($this->fiscalApiBase.'/documents', $post->url());
        $this->assertSame($document->uuid.'-'.$document->revision, $post->header('Idempotency-Key')[0]);

        $timestamp = $post->header('X-Timestamp')[0];
        $this->assertSame('sha256='.GenericApiProvider::signature($timestamp, $post->body(), 'secreto-de-pruebas'), $post->header('X-Signature')[0]);

        $body = json_decode($post->body(), true);
        $this->assertSame($document->uuid, $body['uuid']);
        $this->assertSame('secreto-de-pruebas', $this->account->secretField('secret'));
        $this->assertStringNotContainsString('secreto-de-pruebas', $post->body());
    }

    public function test_un_4xx_rechaza_sin_reintentar(): void
    {
        $this->fakeFiscalApi(fn () => Http::response(['messages' => ['Regla FAJ43b: el NIT no corresponde.']], 422));

        $document = $this->documentOf($this->sell());

        $this->assertSame(FiscalDocument::STATUS_REJECTED, $document->status);
        $this->assertSame('Regla FAJ43b: el NIT no corresponde.', $document->last_error);
        $this->assertNull($document->next_attempt_at);
        $this->assertCount(1, $this->posts());
    }

    public function test_un_5xx_reintenta_con_espera_y_al_agotarse_queda_fallido_sin_renumerar(): void
    {
        $this->fakeFiscalApi(fn () => Http::response(['message' => 'Servicio en mantenimiento'], 503));

        $document = $this->documentOf($this->sell());
        $number = $document->full_number;

        $this->assertSame(FiscalDocument::STATUS_PENDING, $document->status);
        $this->assertSame('Servicio en mantenimiento', $document->last_error);
        $this->assertSame(1, $document->attempts);
        $this->assertEqualsWithDelta(now()->addMinutes(FiscalDispatcher::BACKOFF_MINUTES[0])->timestamp, $document->next_attempt_at->timestamp, 5);

        // Antes de la espera, el barrido no lo vuelve a mandar.
        app(FiscalDispatcher::class)->sweep();
        $this->assertCount(1, $this->posts());

        foreach (FiscalDispatcher::BACKOFF_MINUTES as $minutes) {
            $this->passMinutes($minutes + 1);
            app(FiscalDispatcher::class)->sweep();
        }

        $document->refresh();
        $this->assertSame(FiscalDocument::STATUS_FAILED, $document->status);
        $this->assertSame(count(FiscalDispatcher::BACKOFF_MINUTES) + 1, $document->attempts);
        $this->assertCount(count(FiscalDispatcher::BACKOFF_MINUTES) + 1, $this->posts());

        // Todos los intentos con el mismo numero y la misma llave.
        $this->assertSame($number, $document->full_number);
        $this->assertCount(1, array_unique(array_map(fn (ClientRequest $request) => $request->header('Idempotency-Key')[0], $this->posts())));
    }

    public function test_en_proceso_se_relee_y_queda_aceptado(): void
    {
        $this->fakeFiscalApi($this->reply('processing', 202));

        $document = $this->documentOf($this->sell());
        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $document->status);

        $this->fakeFiscalApi($this->reply('accepted'));
        $this->passMinutes(FiscalDispatcher::FETCH_MINUTES + 1);
        app(FiscalDispatcher::class)->sweep();

        $document->refresh();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertNotNull($document->cufe);

        // Se releyo con un GET: el documento no se volvio a mandar.
        $this->assertCount(1, $this->posts());
        $last = end($this->fiscalApiRequests);
        $this->assertSame('GET', $last->method());
        $this->assertSame($this->fiscalApiBase.'/documents/'.$document->uuid, $last->url());
    }

    public function test_si_el_proveedor_no_lo_tiene_se_reenvia_con_el_mismo_numero(): void
    {
        $this->fakeFiscalApi($this->reply('processing', 202));
        $document = $this->documentOf($this->sell());
        $number = $document->full_number;

        // La relectura dice 404: vuelve a la fila y sale otra vez, con el mismo numero.
        $accepted = $this->reply('accepted');
        $this->fakeFiscalApi(fn (ClientRequest $request) => $request->method() === 'GET' ? Http::response(['message' => 'No existe'], 404) : $accepted($request));

        $this->passMinutes(FiscalDispatcher::FETCH_MINUTES + 1);
        app(FiscalDispatcher::class)->sweep();

        $this->assertSame(FiscalDocument::STATUS_PENDING, $document->refresh()->status);
        $this->assertSame($number, $document->full_number);

        app(FiscalDispatcher::class)->sweep();

        $document->refresh();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertSame($number, $document->full_number);
        $this->assertCount(2, $this->posts());
        $this->assertSame($this->posts()[0]->header('Idempotency-Key'), $this->posts()[1]->header('Idempotency-Key'));
    }

    public function test_sin_respuesta_no_se_reenvia_a_ciegas(): void
    {
        $this->fakeFiscalApi(fn () => throw new ConnectionException('Tiempo agotado'));

        $document = $this->documentOf($this->sell());

        // No se sabe si llego: se relee, nunca se reenvia.
        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $document->status);

        $this->passMinutes(FiscalDispatcher::FETCH_MINUTES + 1);
        app(FiscalDispatcher::class)->sweep();

        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $document->refresh()->status);
        $this->assertCount(1, $this->posts());
    }

    public function test_un_envio_que_murio_a_medias_se_recupera_releyendo(): void
    {
        $this->fakeFiscalApi($this->reply('processing', 202));
        $document = $this->documentOf($this->sell());

        // El trabajo murio con el documento tomado.
        $document->forceFill(['status' => FiscalDocument::STATUS_SENDING, 'locked_until' => now()->subMinutes(5)])->save();

        $this->fakeFiscalApi($this->reply('accepted'));
        $stats = app(FiscalDispatcher::class)->sweep();

        $this->assertSame(1, $stats['recovered']);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->refresh()->status);
        $this->assertCount(1, $this->posts());
    }

    public function test_la_nota_espera_a_que_su_original_quede_aceptado(): void
    {
        $this->fakeFiscalApi($this->reply('processing', 202));
        $sale = $this->sell();
        $original = $this->documentOf($sale);

        $refund = app(SaleService::class)->refund($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], $this->admin, $this->store, $this->session, SalePayment::METHOD_CASH, 'No le sirvió');
        $note = $this->documentOf($refund);

        // El original sigue en proceso: la nota no sale.
        $this->assertSame(FiscalDocument::STATUS_PENDING, $note->status);
        $this->assertNotNull($note->next_attempt_at);
        $this->assertCount(1, $this->posts());

        $this->fakeFiscalApi($this->reply('accepted'));

        // Primer barrido: el original queda aceptado; el segundo manda la nota con su CUFE.
        $this->passMinutes(2);
        app(FiscalDispatcher::class)->sweep();
        $this->passMinutes(2);
        app(FiscalDispatcher::class)->sweep();

        $original->refresh();
        $note->refresh();
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $original->status);
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $note->status);
        $this->assertSame($original->cufe, $note->reference['cufe']);
        $posts = $this->posts();
        $this->assertStringContainsString((string) $original->cufe, end($posts)->body());
    }

    public function test_el_trabajo_sale_despues_del_commit(): void
    {
        $this->fakeFiscalApi($this->reply('accepted'));

        $sale = DB::transaction(function () {
            $sale = $this->sell();

            // Dentro de la transaccion todavia no se habla con el proveedor.
            $this->assertSame([], $this->fiscalApiRequests);
            $this->assertSame(FiscalDocument::STATUS_PENDING, $this->documentOf($sale)->status);

            return $sale;
        });

        $this->assertCount(1, $this->posts());
        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $this->documentOf($sale)->status);
    }

    public function test_con_numeracion_del_proveedor_el_numero_llega_con_la_respuesta(): void
    {
        $this->account->forceFill(['public_fields' => [...$this->account->public_fields, 'own_numbering' => '1']])->save();
        $this->fakeFiscalApi($this->reply('accepted', 200, ['prefix' => 'SETP', 'number' => 990000123]));

        $document = $this->documentOf($this->sell());

        $this->assertSame(FiscalDocument::STATUS_ACCEPTED, $document->status);
        $this->assertNull($document->numbering_range_id);
        $this->assertSame('SETP990000123', $document->full_number);
    }

    public function test_una_respuesta_que_no_se_entiende_se_relee(): void
    {
        $this->fakeFiscalApi(fn () => Http::response(['resultado' => 'ok'], 200));

        $this->assertSame(FiscalDocument::STATUS_PROCESSING, $this->documentOf($this->sell())->status);
    }

    public function test_la_url_del_servicio_no_puede_ser_interna(): void
    {
        $this->assertNull(GenericApiProvider::urlProblem('https://fe.example.co/api'));

        foreach (['http://fe.example.co/api', 'https://localhost/api', 'https://10.0.0.5/api', 'https://192.168.1.10', 'https://servicio.internal', 'ftp://fe.example.co'] as $url) {
            $this->assertNotNull(GenericApiProvider::urlProblem($url), $url);
        }
    }

    public function test_el_documento_avisa_por_su_tema_y_la_caja_no_lo_escucha(): void
    {
        $this->assertSame('einvoicing', Topics::forModel(new FiscalDocument));
        $this->assertContains('einvoicing', Topics::forRoute('sales.index'));
        $this->assertContains('einvoicing', Topics::forRoute('einvoicing.documents.index'));
        $this->assertNotContains('einvoicing', Topics::forRoute('pos.index'));
    }
}
