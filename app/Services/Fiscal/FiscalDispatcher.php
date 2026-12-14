<?php

namespace App\Services\Fiscal;

use App\Fiscal\CanonicalDocument;
use App\Fiscal\Providers\AbstractFiscalProvider;
use App\Fiscal\Providers\FiscalProvider;
use App\Fiscal\Providers\ProviderEvent;
use App\Fiscal\Providers\ProviderResult;
use App\Models\FiscalAttempt;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Notifications\FiscalDocumentIssued;
use App\Services\SettingsService;
use App\Support\TenantContext;
use App\Support\Uploads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Mueve los documentos entre estados. Es lo unico que habla con el proveedor, y nunca toca `Sale`.
 *
 * pending → sending → accepted | rejected | processing | pending (reintento) | failed
 *
 * La fila se toma bloqueada en una transaccion corta; la llamada al proveedor va por fuera. Si se
 * agoto el tiempo o la respuesta no se entiende, el documento queda `processing` y lo siguiente es
 * releer (`fetch`), nunca reenviar a ciegas.
 */
class FiscalDispatcher
{
    /** Minutos de espera entre reintentos por fallas tecnicas; despues, `failed`. */
    public const BACKOFF_MINUTES = [1, 2, 5, 10, 30, 60, 120, 240, 480];

    /** Lo que tiene tomado un envio antes de que el barrido lo de por muerto. */
    public const LOCK_MINUTES = 2;

    /** Cada cuanto se relee un documento en proceso. */
    public const FETCH_MINUTES = 1;

    /** Cuanto espera una nota a que su documento quede aceptado. */
    public const NOTE_WAIT_MINUTES = 1;

    /** Cuanto espera un documento sin numeracion antes de volver a buscarla. */
    public const NO_RANGE_WAIT_MINUTES = 5;

    /** Hasta cuantos dias atras el barrido vuelve a bajar archivos que no llegaron. */
    public const FILES_RETRY_DAYS = 7;

    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalNumbering $numbering,
        protected FiscalDocumentBuilder $builder,
        protected SettingsService $settings,
    ) {}

    /**
     * Lo que hace el trabajo de la cola con un documento: enviarlo si espera, releerlo si esta en
     * proceso. Nunca lanza: una cola sincronica correria esto dentro de la peticion de la venta.
     */
    public function process(int $documentId, ?int $userId = null): void
    {
        try {
            $companyId = FiscalDocument::query()->withoutGlobalScopes()->whereKey($documentId)->value('company_id');

            if (! $companyId) {
                return;
            }

            TenantContext::within((int) $companyId, function () use ($documentId, $userId) {
                $status = FiscalDocument::query()->withoutGlobalScopes()->whereKey($documentId)->value('status');

                if ($status === FiscalDocument::STATUS_PROCESSING) {
                    $this->refetch($documentId, $userId);

                    return;
                }

                $this->send($documentId, $userId);
            });
        } catch (Throwable $e) {
            Log::error('Facturación electrónica: falló el proceso de un documento.', ['document_id' => $documentId, 'error' => $e->getMessage()]);
        }
    }

    /** Envia un documento que espera turno. */
    public function send(int $documentId, ?int $userId = null): void
    {
        $document = DB::transaction(function () use ($documentId) {
            /** @var FiscalDocument|null $document */
            $document = FiscalDocument::query()->withoutGlobalScopes()->lockForUpdate()->find($documentId);

            if (! $document || $document->status !== FiscalDocument::STATUS_PENDING) {
                return null;
            }

            if ($document->next_attempt_at && $document->next_attempt_at->isFuture()) {
                return null;
            }

            // Una nota sale despues de su documento: el proveedor necesita su CUFE.
            if ($document->corrects_document_id) {
                $original = FiscalDocument::query()->withoutGlobalScopes()->find($document->corrects_document_id);

                if (! $original || ! $original->isAccepted()) {
                    $document->forceFill(['next_attempt_at' => now()->addMinutes(self::NOTE_WAIT_MINUTES)])->save();

                    return null;
                }

                $document->reference = $this->builder->reference($original);
            }

            if (! $this->numbering->assign($document)) {
                $document->forceFill(['next_attempt_at' => now()->addMinutes(self::NO_RANGE_WAIT_MINUTES)])->save();

                return null;
            }

            $document->forceFill([
                'status' => FiscalDocument::STATUS_SENDING,
                'locked_until' => now()->addMinutes(self::LOCK_MINUTES),
                'attempts' => (int) $document->attempts + 1,
                'next_attempt_at' => null,
            ])->save();

            return $document;
        });

        if (! $document) {
            return;
        }

        $account = $document->account;
        $connector = $account ? $this->activation->connector($account) : null;

        if (! $account || ! $connector) {
            $this->apply($document, ProviderResult::error('El conector de este documento ya no existe en el sistema.', retryable: false), FiscalAttempt::ACTION_SEND, $userId, 0);

            return;
        }

        $started = microtime(true);

        try {
            $result = $connector->send(CanonicalDocument::fromModel($document), $account);
        } catch (Throwable $e) {
            // Una excepcion a mitad de camino no dice si el proveedor lo recibio: se relee.
            $result = new ProviderResult(ProviderResult::PROCESSING, messages: [AbstractFiscalProvider::safeMessage($e->getMessage(), 'El proveedor no respondió.')]);
        }

        $this->apply($document, $result, FiscalAttempt::ACTION_SEND, $userId, $this->elapsed($started));
    }

    /**
     * Relee en el proveedor un documento en proceso. Devuelve si el proveedor respondio (el webhook
     * contesta 503 cuando no, para que el proveedor reintente).
     */
    public function refetch(int $documentId, ?int $userId = null, string $action = FiscalAttempt::ACTION_FETCH): bool
    {
        /** @var FiscalDocument|null $document */
        $document = FiscalDocument::query()->withoutGlobalScopes()->find($documentId);

        if (! $document || ! in_array($document->status, [FiscalDocument::STATUS_PROCESSING, FiscalDocument::STATUS_SENDING], true)) {
            return true;
        }

        $account = $document->account;
        $connector = $account ? $this->activation->connector($account) : null;

        if (! $account || ! $connector) {
            return true;
        }

        $started = microtime(true);

        try {
            $result = $connector->fetch($document, $account);
        } catch (Throwable $e) {
            $result = null;
        }

        // El proveedor dice que no lo tiene: se vuelve a enviar con el mismo numero. Va antes que el
        // error generico, porque `notFound()` tambien es un `ERROR`.
        if ($result !== null && $result->notFound) {
            $document->forceFill([
                'status' => FiscalDocument::STATUS_PENDING,
                'locked_until' => null,
                'next_attempt_at' => null,
            ])->save();
            $this->log($document, $action, FiscalAttempt::OUTCOME_ERROR, $result->httpStatus, 'El proveedor no tiene el documento: se vuelve a enviar con el mismo número.', $userId, $this->elapsed($started));

            return true;
        }

        // Releer que falla no autoriza a reenviar: se sigue releyendo.
        if ($result === null || $result->status === ProviderResult::ERROR) {
            $document->forceFill([
                'status' => FiscalDocument::STATUS_PROCESSING,
                'locked_until' => null,
                'next_attempt_at' => now()->addMinutes($this->fetchWait($document)),
            ])->save();
            $this->log($document, $action, FiscalAttempt::OUTCOME_PROCESSING, null, 'El proveedor todavía no tiene la respuesta.', $userId, $this->elapsed($started));

            return $result !== null;
        }

        $this->apply($document, $result, $action, $userId, $this->elapsed($started));

        return true;
    }

    public const EVENT_IGNORED = 'ignored';

    public const EVENT_UNKNOWN = 'unknown';

    public const EVENT_UPDATED = 'updated';

    public const EVENT_UNANSWERED = 'unanswered';

    /**
     * Un aviso del proveedor, ya con la firma verificada: se busca el documento y se relee en el
     * proveedor. Lo que diga el aviso no cambia el estado por si solo. Devuelve una de las
     * constantes `EVENT_*`.
     */
    public function handleEvent(FiscalProviderAccount $account, ProviderEvent $event): string
    {
        // Sin ningun identificador, la consulta anidada quedaria vacia y casaria cualquier documento.
        if ($event->ignorable || (! $event->uuid && ! $event->providerDocumentId)) {
            return self::EVENT_IGNORED;
        }

        $document = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $account->company_id)
            ->where('provider_account_id', $account->id)
            ->where(function ($query) use ($event) {
                if ($event->uuid) {
                    $query->where('uuid', $event->uuid);
                }

                if ($event->providerDocumentId) {
                    $query->orWhere('provider_document_id', $event->providerDocumentId);
                }
            })
            ->first();

        if (! $document) {
            return self::EVENT_UNKNOWN;
        }

        if (in_array($document->status, [FiscalDocument::STATUS_ACCEPTED, FiscalDocument::STATUS_PENDING], true)) {
            return self::EVENT_IGNORED;
        }

        $answered = TenantContext::within((int) $document->company_id, fn () => $this->refetch($document->id, null, FiscalAttempt::ACTION_WEBHOOK));

        return $answered ? self::EVENT_UPDATED : self::EVENT_UNANSWERED;
    }

    /**
     * El barrido de `fiscal:dispatch`: lo pendiente vencido, lo que esta en proceso, lo tomado por
     * un trabajo que murio y los archivos que no llegaron. Con tope por corrida.
     *
     * @return array{sent: int, fetched: int, recovered: int, files: int}
     */
    public function sweep(int $limit = 100): array
    {
        $now = now();
        $stats = ['sent' => 0, 'fetched' => 0, 'recovered' => 0, 'files' => 0];

        // Un trabajo que murio con el documento tomado: no se sabe si llego, se relee.
        $stale = FiscalDocument::query()->withoutGlobalScopes()
            ->where('status', FiscalDocument::STATUS_SENDING)
            ->where('locked_until', '<', $now)
            ->limit($limit)
            ->pluck('id');

        foreach ($stale as $id) {
            FiscalDocument::query()->withoutGlobalScopes()->whereKey($id)->where('status', FiscalDocument::STATUS_SENDING)
                ->update(['status' => FiscalDocument::STATUS_PROCESSING, 'locked_until' => null, 'next_attempt_at' => $now]);
            $stats['recovered']++;
        }

        $pending = FiscalDocument::query()->withoutGlobalScopes()
            ->where('status', FiscalDocument::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($pending as $id) {
            $this->process((int) $id);
            $stats['sent']++;
        }

        $processing = FiscalDocument::query()->withoutGlobalScopes()
            ->where('status', FiscalDocument::STATUS_PROCESSING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($processing as $id) {
            $this->process((int) $id);
            $stats['fetched']++;
        }

        $withoutFiles = FiscalDocument::query()->withoutGlobalScopes()
            ->where('status', FiscalDocument::STATUS_ACCEPTED)
            ->whereNull('pdf_path')
            ->where('validated_at', '>=', $now->copy()->subDays(self::FILES_RETRY_DAYS))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($withoutFiles as $document) {
            $connector = $document->account ? $this->activation->connector($document->account) : null;

            if ($connector && $connector->supportsFor($document->account, FiscalProvider::CAP_PDF)) {
                TenantContext::within((int) $document->company_id, fn () => $this->storeFiles($document));
                $stats['files']++;
            }
        }

        return $stats;
    }

    /**
     * Guarda lo que dijo el proveedor. Idempotente: un documento ya aceptado no se toca.
     */
    public function apply(FiscalDocument $document, ProviderResult $result, string $action, ?int $userId, ?int $durationMs): void
    {
        $accepted = DB::transaction(function () use ($document, $result, $action, $userId, $durationMs) {
            /** @var FiscalDocument $fresh */
            $fresh = FiscalDocument::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($document->id);

            if ($fresh->isAccepted()) {
                return false;
            }

            $messages = $result->messages;

            switch ($result->status) {
                case ProviderResult::ACCEPTED:
                    $fresh->forceFill([
                        'status' => FiscalDocument::STATUS_ACCEPTED,
                        'cufe' => $result->cufe ?? $fresh->cufe,
                        'qr_payload' => $result->qrPayload ?? $fresh->qr_payload,
                        'provider_document_id' => $result->providerDocumentId ?? $fresh->provider_document_id,
                        'validated_at' => $result->validatedAt ?? now(),
                        'provider_messages' => $messages ?: null,
                        'last_error' => null,
                        'locked_until' => null,
                        'next_attempt_at' => null,
                    ]);

                    // Con numeracion propia, el numero llega con la respuesta.
                    if (! $fresh->isNumbered() && $result->number !== null) {
                        $fresh->forceFill([
                            'prefix' => $result->prefix,
                            'number' => $result->number,
                            'full_number' => ($result->prefix ?? '').$result->number,
                        ]);
                    }

                    $fresh->save();
                    $this->log($fresh, $action, FiscalAttempt::OUTCOME_ACCEPTED, $result->httpStatus, 'Aceptado'.($fresh->full_number ? ' con el número '.$fresh->full_number : '').'.', $userId, $durationMs, $result->raw);

                    return true;

                case ProviderResult::REJECTED:
                    $message = $result->firstMessage() ?? 'El proveedor rechazó el documento.';
                    $fresh->forceFill([
                        'status' => FiscalDocument::STATUS_REJECTED,
                        'last_error' => mb_substr($message, 0, 500),
                        'provider_messages' => $messages ?: null,
                        'locked_until' => null,
                        'next_attempt_at' => null,
                    ])->save();
                    $this->log($fresh, $action, FiscalAttempt::OUTCOME_REJECTED, $result->httpStatus, $message, $userId, $durationMs, $result->raw);

                    return false;

                case ProviderResult::PROCESSING:
                    $fresh->forceFill([
                        'status' => FiscalDocument::STATUS_PROCESSING,
                        'provider_document_id' => $result->providerDocumentId ?? $fresh->provider_document_id,
                        'locked_until' => null,
                        'next_attempt_at' => now()->addMinutes($this->fetchWait($fresh)),
                    ])->save();
                    $this->log($fresh, $action, FiscalAttempt::OUTCOME_PROCESSING, $result->httpStatus, $result->firstMessage() ?? 'En proceso en el proveedor.', $userId, $durationMs, $result->raw);

                    return false;

                default:
                    $message = $result->firstMessage() ?? 'El proveedor no respondió.';
                    $attempts = max(1, (int) $fresh->attempts);
                    $exhausted = $attempts > count(self::BACKOFF_MINUTES);

                    if ($result->retryable && ! $exhausted) {
                        $fresh->forceFill([
                            'status' => FiscalDocument::STATUS_PENDING,
                            'last_error' => mb_substr($message, 0, 500),
                            'locked_until' => null,
                            'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES[$attempts - 1]),
                        ])->save();
                    } else {
                        $fresh->forceFill([
                            'status' => FiscalDocument::STATUS_FAILED,
                            'last_error' => mb_substr($message, 0, 500),
                            'locked_until' => null,
                            'next_attempt_at' => null,
                        ])->save();
                    }

                    $this->log($fresh, $action, FiscalAttempt::OUTCOME_ERROR, $result->httpStatus, $message, $userId, $durationMs, $result->raw);

                    return false;
            }
        });

        if ($accepted) {
            $document = $document->refresh();
            $this->storeFiles($document);
            $this->emailBuyer($document);
        }
    }

    /**
     * Baja el PDF y el XML al disco privado (`fiscal/{empresa}/{año}/{numero}.pdf|xml`). Si falla, el
     * documento sigue aceptado y el barrido vuelve a intentar.
     */
    public function storeFiles(FiscalDocument $document, ?int $userId = null): void
    {
        $account = $document->account;
        $connector = $account ? $this->activation->connector($account) : null;

        if (! $account || ! $connector || ! $document->isAccepted()) {
            return;
        }

        foreach (['pdf' => FiscalProvider::CAP_PDF, 'xml' => FiscalProvider::CAP_XML] as $format => $capability) {
            $column = $format.'_path';

            if ($document->{$column} !== null || ! $connector->supportsFor($account, $capability)) {
                continue;
            }

            $started = microtime(true);

            try {
                $content = $connector->download($document, $account, $format);

                if ($content === null || $content === '') {
                    $this->log($document, FiscalAttempt::ACTION_DOWNLOAD, FiscalAttempt::OUTCOME_ERROR, null, 'El proveedor todavía no entrega el '.strtoupper($format).'.', $userId, $this->elapsed($started));

                    continue;
                }

                $path = $this->filePath($document, $format);
                Uploads::privateDisk()->put($path, $content);
                $document->forceFill([$column => $path])->save();
                $this->log($document, FiscalAttempt::ACTION_DOWNLOAD, FiscalAttempt::OUTCOME_ACCEPTED, null, strtoupper($format).' guardado.', $userId, $this->elapsed($started));
            } catch (Throwable $e) {
                $this->log($document, FiscalAttempt::ACTION_DOWNLOAD, FiscalAttempt::OUTCOME_ERROR, null, AbstractFiscalProvider::safeMessage($e->getMessage(), 'No se pudo bajar el '.strtoupper($format).'.'), $userId, $this->elapsed($started));
            }
        }
    }

    public function filePath(FiscalDocument $document, string $format): string
    {
        $year = ($document->issued_at ?? now())->copy()->setTimezone('America/Bogota')->format('Y');
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($document->full_number ?: $document->uuid));

        return "fiscal/{$document->company_id}/{$year}/{$name}.{$format}";
    }

    /**
     * El correo al adquirente: nunca al consumidor final ni en las pruebas. Con `email()` si el
     * conector lo declara; si no, la notificacion con el PDF y el XML. Un correo que falla no
     * cambia el estado del documento.
     */
    public function emailBuyer(FiscalDocument $document, ?int $userId = null, bool $force = false): bool
    {
        $to = (string) ($document->buyer['email'] ?? '');

        if ($document->is_test || $document->isFinalConsumer() || ! filter_var($to, FILTER_VALIDATE_EMAIL) || ! $document->isAccepted()) {
            return false;
        }

        if (! $force && ($document->emailed_at !== null || ! $this->settings->get((int) $document->company_id, 'einvoicing.email_buyer'))) {
            return false;
        }

        $account = $document->account;
        $connector = $account ? $this->activation->connector($account) : null;
        $started = microtime(true);

        try {
            if ($account && $connector && $connector->supportsFor($account, FiscalProvider::CAP_EMAIL)) {
                $sent = $connector->email($document, $account, $to);
            } else {
                Notification::route('mail', $to)->notify(new FiscalDocumentIssued($document));
                $sent = true;
            }
        } catch (Throwable $e) {
            $this->log($document, FiscalAttempt::ACTION_EMAIL, FiscalAttempt::OUTCOME_ERROR, null, AbstractFiscalProvider::safeMessage($e->getMessage(), 'No se pudo enviar el correo.'), $userId, $this->elapsed($started));

            return false;
        }

        if ($sent) {
            $document->forceFill(['emailed_at' => now()])->save();
        }

        $this->log($document, FiscalAttempt::ACTION_EMAIL, $sent ? FiscalAttempt::OUTCOME_ACCEPTED : FiscalAttempt::OUTCOME_ERROR, null,
            $sent ? 'Correo enviado al adquirente.' : 'El proveedor no envió el correo.', $userId, $this->elapsed($started));

        return $sent;
    }

    /** Releer cada minuto al principio y cada vez mas espaciado despues. */
    protected function fetchWait(FiscalDocument $document): int
    {
        $fetches = FiscalAttempt::query()
            ->where('fiscal_document_id', $document->id)
            ->whereIn('action', [FiscalAttempt::ACTION_FETCH, FiscalAttempt::ACTION_SEND])
            ->where('outcome', FiscalAttempt::OUTCOME_PROCESSING)
            ->count();

        return self::BACKOFF_MINUTES[min($fetches, count(self::BACKOFF_MINUTES) - 1)] ?? self::FETCH_MINUTES;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function log(FiscalDocument $document, string $action, string $outcome, ?int $httpStatus, ?string $message, ?int $userId, ?int $durationMs, array $payload = []): void
    {
        FiscalAttempt::query()->create([
            'fiscal_document_id' => $document->id,
            'action' => $action,
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'payload' => $payload === [] ? null : AbstractFiscalProvider::sanitize($payload),
            'user_id' => $userId,
            'duration_ms' => $durationMs,
        ]);
    }

    protected function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
