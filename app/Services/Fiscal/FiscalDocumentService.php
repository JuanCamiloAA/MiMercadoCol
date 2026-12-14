<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Jobs\SendFiscalDocument;
use App\Models\FiscalAttempt;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\Sale;
use App\Models\User;
use App\Support\PlatformIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * El unico punto de entrada para crear documentos electronicos.
 *
 * `forSale`, `forRefund` y `forCancellation` devuelven null de inmediato si la empresa no emite.
 * Crean la fila dentro de la transaccion de quien los llama (un `rollBack` se la lleva) y despachan
 * el envio despues de confirmar. Nunca lanzan por un dato que falte: el documento nace rechazado y
 * la venta sigue.
 */
class FiscalDocumentService
{
    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalDocumentPolicy $policy,
        protected FiscalDocumentBuilder $builder,
        protected FiscalNumbering $numbering,
        protected FiscalBuyerRules $buyers,
    ) {}

    /**
     * @param  array{requested?: bool, buyer?: array<string, mixed>|null, skip?: bool}  $context
     */
    public function forSale(Sale $sale, array $context = []): ?FiscalDocument
    {
        if (! empty($context['skip']) || ! $this->activation->emits((int) $sale->company_id)) {
            return null;
        }

        $decision = $this->policy->forSale($sale, $context);

        if ($decision === null) {
            return null;
        }

        $existing = $this->documentFor($sale);

        if ($existing) {
            return $existing;
        }

        $account = $this->productionAccount((int) $sale->company_id);

        if (! $account) {
            return null;
        }

        return $this->persist($this->builder->fromSale($sale, $decision, $account), $account, $sale->user_id);
    }

    /** La nota de una devolucion (la venta en negativo), si la venta original tiene documento. */
    public function forRefund(Sale $refund, Sale $original): ?FiscalDocument
    {
        if (! $this->activation->emits((int) $refund->company_id)) {
            return null;
        }

        $source = $this->documentFor($original);

        if (! $source || ! isset(FiscalDocument::NOTE_FOR[$source->document_type])) {
            return null;
        }

        $refund->loadMissing('items');

        if (! $refund->items->contains(fn ($item) => (int) $item->line_total !== 0)) {
            return null;
        }

        $existing = FiscalDocument::query()->withoutGlobalScopes()->where('sale_id', $refund->id)->where('is_test', false)->first();

        if ($existing) {
            return $existing;
        }

        $account = $this->productionAccount((int) $refund->company_id) ?? $source->account;

        if (! $account) {
            return null;
        }

        $decision = [
            'type' => FiscalDocument::NOTE_FOR[$source->document_type],
            'buyer' => $source->buyer ?? FiscalBuyerRules::finalConsumer(),
            'buyer_missing' => [],
            'requested' => (bool) $source->invoice_requested,
        ];

        $built = $this->builder->fromSale($refund, $decision, $account, $source);
        $built['attributes']['correction_concept'] = DianCatalog::CORRECTION_RETURN;
        $built['attributes']['correction_reason'] = mb_substr((string) ($refund->note ?: 'Devolución de la venta '.$original->number), 0, 255);
        // La nota sigue al documento que corrige, no a la sede de quien la tramita.
        $built['attributes']['issuer'] = $source->issuer ?? $built['attributes']['issuer'];

        return $this->persist($built, $account, $refund->user_id);
    }

    /**
     * La nota de anulacion. Copia lineas, impuestos y totales del documento original, no de la
     * venta: un documento validado no se anula, se corrige con una nota.
     */
    public function forCancellation(Sale $sale, string $reason, User $user): ?FiscalDocument
    {
        if (! $this->activation->emits((int) $sale->company_id)) {
            return null;
        }

        $source = $this->documentFor($sale);

        if (! $source || ! isset(FiscalDocument::NOTE_FOR[$source->document_type])) {
            return null;
        }

        $existing = FiscalDocument::query()->withoutGlobalScopes()
            ->where('corrects_document_id', $source->id)
            ->where('correction_concept', DianCatalog::CORRECTION_CANCEL)
            ->first();

        if ($existing) {
            return $existing;
        }

        $account = $this->productionAccount((int) $sale->company_id) ?? $source->account;

        if (! $account) {
            return null;
        }

        return $this->persist($this->noteCopying($source, $account, DianCatalog::CORRECTION_CANCEL, $reason, $sale->id), $account, $user->id);
    }

    /**
     * La factura electronica de una factura de membresia, emitida por la plataforma. Null si la
     * plataforma no emite (sin configurar o fuera de `live`): la factura queda sin documento y se
     * puede emitir despues. Idempotente: una factura tiene un solo documento.
     */
    public function forMembershipInvoice(MembershipInvoice $invoice, ?int $userId = null): ?FiscalDocument
    {
        $issuerId = PlatformIssuer::existingId();

        if ($issuerId === null || ! $this->activation->emits($issuerId)) {
            return null;
        }

        $existing = $this->membershipInvoiceDocument($invoice);

        if ($existing) {
            return $existing;
        }

        $account = $this->productionAccount($issuerId);

        if (! $account) {
            return null;
        }

        return $this->persist($this->builder->fromMembershipInvoice($invoice, $account), $account, $userId);
    }

    /** La nota credito electronica, si la factura tiene documento. */
    public function forMembershipCreditNote(MembershipCreditNote $note, ?int $userId = null): ?FiscalDocument
    {
        $issuerId = PlatformIssuer::existingId();

        if ($issuerId === null || ! $this->activation->emits($issuerId)) {
            return null;
        }

        $note->loadMissing('invoice');
        $source = $this->membershipInvoiceDocument($note->invoice);

        if (! $source) {
            return null;
        }

        $existing = FiscalDocument::query()->withoutGlobalScopes()
            ->where('membership_credit_note_id', $note->id)
            ->where('is_test', false)
            ->first();

        if ($existing) {
            return $existing;
        }

        $account = $this->productionAccount($issuerId) ?? $source->account;

        if (! $account) {
            return null;
        }

        return $this->persist($this->builder->fromMembershipCreditNote($note, $source, $account), $account, $userId);
    }

    public function membershipInvoiceDocument(MembershipInvoice $invoice): ?FiscalDocument
    {
        return FiscalDocument::query()->withoutGlobalScopes()
            ->where('membership_invoice_id', $invoice->id)
            ->whereNull('membership_credit_note_id')
            ->where('document_type', FiscalDocument::TYPE_INVOICE)
            ->where('is_test', false)
            ->first();
    }

    /**
     * Un documento de prueba con una cuenta de pruebas: de una venta real si hay (sin tocarla), o
     * de una venta de muestra. Una nota de prueba corrige un documento de prueba aceptado.
     */
    public function sendTest(FiscalProviderAccount $account, string $documentType, ?Sale $source, ?FiscalDocument $corrects, User $user): FiscalDocument
    {
        if (! $account->isTesting()) {
            throw ValidationException::withMessages(['account' => ['Las pruebas se envían con una cuenta del ambiente de pruebas.']]);
        }

        if (! in_array($documentType, FiscalDocument::TYPES, true)) {
            throw ValidationException::withMessages(['document_type' => ['Ese tipo de documento no existe.']]);
        }

        return DB::transaction(function () use ($account, $documentType, $source, $corrects, $user) {
            $isNote = in_array($documentType, [FiscalDocument::TYPE_CREDIT_NOTE, FiscalDocument::TYPE_POS_ADJUSTMENT], true);

            if ($isNote) {
                $expected = array_search($documentType, FiscalDocument::NOTE_FOR, true);

                if (! $corrects || ! $corrects->is_test || ! $corrects->isAccepted() || $corrects->document_type !== $expected) {
                    throw ValidationException::withMessages(['corrects' => ['Elige un documento de prueba aceptado del tipo que corrige esta nota.']]);
                }

                $built = $this->noteCopying($corrects, $account, DianCatalog::CORRECTION_RETURN, 'Nota de prueba', null);
                $built['attributes']['sale_id'] = null;
            } else {
                $built = $this->testDocument($account, $documentType, $source);
            }

            $built['attributes']['is_test'] = true;
            $built['attributes']['meta'] = [...($built['attributes']['meta'] ?? []), 'test' => true];

            return $this->persist($built, $account, $user->id);
        });
    }

    /**
     * «Corregir y reenviar»: rehace emisor, adquirente y codigos con el mismo numero y `revision + 1`.
     * Devuelve el documento; si todavia falta algo, sigue rechazado con el motivo nuevo.
     */
    public function rebuild(FiscalDocument $document, User $user): FiscalDocument
    {
        if (! in_array($document->status, [FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_FAILED], true)) {
            throw ValidationException::withMessages(['document' => ['Solo se corrige un documento rechazado o con fallas.']]);
        }

        $document = DB::transaction(function () use ($document, $user) {
            /** @var FiscalDocument $document */
            $document = FiscalDocument::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($document->id);
            $built = $this->builder->refresh($document, $this->policy, $this->buyers);

            $document->fill($built['attributes']);

            // La factura de membresia guarda la misma foto del adquirente que su documento.
            if ($document->membership_invoice_id && ! $document->isNote()) {
                $document->membershipInvoice?->forceFill(['buyer' => $document->buyer])->save();
            }

            foreach ($document->lines as $line) {
                $fresh = collect($built['lines'])->firstWhere('line_number', $line->line_number);

                if ($fresh) {
                    $line->fill(['code' => $fresh['code'], 'code_scheme' => $fresh['code_scheme'], 'unit_code' => $fresh['unit_code']])->save();
                }
            }

            if ($built['problems'] !== []) {
                $document->last_error = mb_substr(implode(' ', $built['problems']), 0, 500);
                $document->status = FiscalDocument::STATUS_REJECTED;
                $document->save();
                $this->attempt($document, FiscalAttempt::ACTION_REBUILD, FiscalAttempt::OUTCOME_REJECTED, $document->last_error, $user->id);

                return $document;
            }

            $document->fill([
                'revision' => (int) $document->revision + 1,
                'status' => FiscalDocument::STATUS_PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
                'locked_until' => null,
                'last_error' => null,
                'provider_messages' => null,
            ]);

            $this->numbering->assign($document);
            $document->save();
            $this->attempt($document, FiscalAttempt::ACTION_REBUILD, FiscalAttempt::OUTCOME_PROCESSING, 'Se rehízo la foto y queda para enviar (revisión '.$document->revision.').', $user->id);
            $this->dispatch($document);

            return $document;
        });

        return $document->refresh();
    }

    /** «Reintentar» un documento con fallas tecnicas: vuelve a la cola con los intentos en cero. */
    public function retry(FiscalDocument $document, User $user): FiscalDocument
    {
        if ($document->status !== FiscalDocument::STATUS_FAILED) {
            throw ValidationException::withMessages(['document' => ['Solo se reintenta un documento con fallas.']]);
        }

        DB::transaction(function () use ($document, $user) {
            $document->forceFill([
                'status' => FiscalDocument::STATUS_PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
                'locked_until' => null,
            ])->save();

            $this->attempt($document, FiscalAttempt::ACTION_SEND, FiscalAttempt::OUTCOME_PROCESSING, 'Reintento pedido a mano.', $user->id);
            $this->dispatch($document);
        });

        return $document->refresh();
    }

    /**
     * «Enviar ahora»: lo que espera turno (o esta en proceso) se mueve en esta misma peticion, sin
     * esperar al barrido.
     */
    public function sendNow(FiscalDocument $document, User $user): FiscalDocument
    {
        if (! in_array($document->status, [FiscalDocument::STATUS_PENDING, FiscalDocument::STATUS_PROCESSING], true)) {
            throw ValidationException::withMessages(['document' => ['Ese documento no está esperando envío.']]);
        }

        $document->forceFill(['next_attempt_at' => null])->save();
        app(FiscalDispatcher::class)->process($document->id, $user->id);

        return $document->refresh();
    }

    /**
     * Lo que cambiaria «Corregir y reenviar», sin guardar nada: `{changes: [{label, from, to}], problems}`.
     * Nunca toca montos ni pagos; solo la foto del emisor, del adquirente y los codigos.
     *
     * @return array{changes: list<array{label: string, from: ?string, to: ?string}>, problems: list<string>}
     */
    public function rebuildPreview(FiscalDocument $document): array
    {
        $built = $this->builder->refresh($document, $this->policy, $this->buyers);
        $changes = [];
        $compare = function (string $label, mixed $from, mixed $to) use (&$changes) {
            $from = $from === null || $from === '' ? null : (string) $from;
            $to = $to === null || $to === '' ? null : (string) $to;

            if ($from !== $to) {
                $changes[] = ['label' => $label, 'from' => $from, 'to' => $to];
            }
        };

        $oldIssuer = $document->issuer ?? [];
        $newIssuer = $built['attributes']['issuer'] ?? [];

        foreach (['legal_name' => 'Razón social del emisor', 'tax_number' => 'NIT del emisor', 'address' => 'Dirección del emisor', 'email' => 'Correo del emisor'] as $key => $label) {
            $compare($label, $oldIssuer[$key] ?? null, $newIssuer[$key] ?? null);
        }

        $compare('Municipio del emisor', $oldIssuer['municipality']['label'] ?? null, $newIssuer['municipality']['label'] ?? null);

        $oldBuyer = $document->buyer ?? [];
        $newBuyer = $built['attributes']['buyer'] ?? [];

        foreach (['name' => 'Nombre del adquirente', 'id_number' => 'Documento del adquirente', 'email' => 'Correo del adquirente', 'address' => 'Dirección del adquirente'] as $key => $label) {
            $compare($label, $oldBuyer[$key] ?? null, $newBuyer[$key] ?? null);
        }

        $compare('Municipio del adquirente', $oldBuyer['municipality']['code'] ?? null, $newBuyer['municipality']['code'] ?? null);

        foreach ($document->lines as $line) {
            $fresh = collect($built['lines'])->firstWhere('line_number', $line->line_number);

            if ($fresh) {
                $compare("Código de la línea {$line->line_number}", $line->code, $fresh['code']);
                $compare("Unidad de la línea {$line->line_number}", $line->unit_code, $fresh['unit_code']);
            }
        }

        foreach (array_map(null, $document->payments ?? [], $built['attributes']['payments'] ?? []) as $index => [$old, $new]) {
            $compare('Medio DIAN de «'.($new['name'] ?? $old['name'] ?? ($index + 1)).'»', $old['means'] ?? null, $new['means'] ?? null);
        }

        return ['changes' => $changes, 'problems' => array_values($built['problems'])];
    }

    /** El documento principal (POS o factura) de una venta, sin contar las pruebas. */
    public function documentFor(Sale $sale): ?FiscalDocument
    {
        return FiscalDocument::query()->withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->whereIn('document_type', [FiscalDocument::TYPE_POS, FiscalDocument::TYPE_INVOICE])
            ->where('is_test', false)
            ->first();
    }

    public function dispatch(FiscalDocument $document): void
    {
        SendFiscalDocument::dispatch((int) $document->id)->onQueue(SendFiscalDocument::QUEUE)->afterCommit();
    }

    protected function productionAccount(int $companyId): ?FiscalProviderAccount
    {
        $account = $this->activation->currentAccount($companyId, FiscalProviderAccount::ENV_PRODUCTION);

        // No pasa si la empresa activo por la lista de requisitos; si pasa, que quede rastro.
        if (! $account) {
            Log::warning('Facturación electrónica activa sin cuenta de producción en uso.', ['company_id' => $companyId]);
        }

        return $account;
    }

    /**
     * Una nota que copia el documento que corrige (anulacion, o la nota de prueba).
     *
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    protected function noteCopying(FiscalDocument $source, FiscalProviderAccount $account, string $concept, string $reason, ?int $saleId): array
    {
        $source->loadMissing('lines');

        return [
            'attributes' => [
                'company_id' => $source->company_id,
                'store_id' => $source->store_id,
                'register_id' => $source->register_id,
                'sale_id' => $saleId,
                'corrects_document_id' => $source->id,
                'provider_account_id' => $account->id,
                'provider' => $account->provider,
                'environment' => $account->environment,
                'document_type' => FiscalDocument::NOTE_FOR[$source->document_type],
                'is_test' => $account->isTesting(),
                'invoice_requested' => (bool) $source->invoice_requested,
                'correction_concept' => $concept,
                'correction_reason' => mb_substr($reason, 0, 255),
                'issued_at' => now(),
                'payment_form' => $source->payment_form,
                'due_date' => $source->due_date,
                'currency' => $source->currency,
                'subtotal' => $source->subtotal,
                'discount_total' => $source->discount_total,
                'tax_total' => $source->tax_total,
                'rounding_total' => $source->rounding_total,
                'total' => $source->total,
                'taxes' => $source->taxes ?? [],
                'payments' => $source->payments ?? [],
                'issuer' => $source->issuer ?? [],
                'buyer' => $source->buyer ?? FiscalBuyerRules::finalConsumer(),
                'pos' => $source->pos,
                'reference' => $this->builder->reference($source),
                'meta' => ['sale_number' => $source->meta['sale_number'] ?? null, 'cancels' => $concept === DianCatalog::CORRECTION_CANCEL],
            ],
            'lines' => $this->builder->copyLines($source),
            'problems' => [],
        ];
    }

    /**
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}
     */
    protected function testDocument(FiscalProviderAccount $account, string $type, ?Sale $source): array
    {
        $decision = ['type' => $type, 'buyer' => FiscalBuyerRules::finalConsumer(), 'buyer_missing' => [], 'requested' => false];

        if ($source && (int) $source->total > 0) {
            // La factura de prueba va a nombre del cliente si su ficha alcanza; si no, consumidor final.
            if ($type === FiscalDocument::TYPE_INVOICE && $source->customer && $this->buyers->isReady($source->customer)) {
                $decision['buyer'] = $this->buyers->snapshot($source->customer);
            }

            $built = $this->builder->fromSale($source, $decision, $account);
            $built['attributes']['sale_id'] = null;
            $built['attributes']['meta'] = [...$built['attributes']['meta'], 'source_sale_id' => $source->id];

            // En una prueba no se exige el medio DIAN: se prueba el proveedor, no la configuracion.
            $built['problems'] = array_values(array_filter($built['problems'], fn (string $problem) => ! str_starts_with($problem, 'Sin medio de pago DIAN')));

            return $built;
        }

        $lines = $this->builder->sampleLines();
        $totals = FiscalTotals::summarize($lines, 0);
        [$issuer, $missing] = $this->builder->issuer((int) $account->company_id, null, $account);

        return [
            'attributes' => [
                'company_id' => $account->company_id,
                'provider_account_id' => $account->id,
                'provider' => $account->provider,
                'environment' => $account->environment,
                'document_type' => $type,
                'is_test' => true,
                'issued_at' => now(),
                'payment_form' => FiscalDocument::PAYMENT_FORM_CASH,
                'currency' => 'COP',
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'tax_total' => $totals['tax_total'],
                'rounding_total' => 0,
                'total' => $totals['total'],
                'taxes' => $totals['taxes'],
                'payments' => [['means' => '10', 'name' => 'Efectivo', 'kind' => 'cash', 'amount' => $totals['total'], 'payment_method_id' => null]],
                'issuer' => $issuer,
                'buyer' => $decision['buyer'],
                'pos' => null,
                'meta' => ['sample' => true],
            ],
            'lines' => $lines,
            'problems' => $missing === [] ? [] : ['A los datos fiscales de la empresa les falta: '.implode(', ', $missing).'. Complétalos en Facturación electrónica › Configuración › Empresa.'],
        ];
    }

    /**
     * Guarda la foto. Con problemas nace rechazado y sin numero (no gasta la numeracion); si no,
     * en espera, numerado si hay rango, y se despacha despues de confirmar.
     *
     * @param  array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, problems: list<string>}  $built
     */
    protected function persist(array $built, FiscalProviderAccount $account, ?int $userId): FiscalDocument
    {
        $problems = $built['problems'];

        $document = new FiscalDocument;
        $document->fill([
            ...$built['attributes'],
            'status' => $problems === [] ? FiscalDocument::STATUS_PENDING : FiscalDocument::STATUS_REJECTED,
            'last_error' => $problems === [] ? null : mb_substr(implode(' ', $problems), 0, 500),
            'created_by_user_id' => $userId,
        ]);
        $document->setRelation('account', $account);

        if ($problems === []) {
            $this->numbering->assign($document, $account);
        }

        $document->save();
        $document->lines()->createMany($built['lines']);

        if ($problems === []) {
            $this->dispatch($document);
        }

        return $document;
    }

    protected function attempt(FiscalDocument $document, string $action, string $outcome, ?string $message, ?int $userId): void
    {
        FiscalAttempt::query()->create([
            'fiscal_document_id' => $document->id,
            'action' => $action,
            'outcome' => $outcome,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'user_id' => $userId,
        ]);
    }
}
