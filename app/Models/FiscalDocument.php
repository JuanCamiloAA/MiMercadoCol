<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Un documento electronico: la foto, armada una sola vez, de lo que se le entrega al proveedor
 * tecnologico. No se recalcula desde la venta ni desde el maestro; «Corregir y reenviar» solo
 * rehace emisor, adquirente y codigos, con el mismo numero y `revision + 1`.
 *
 * El numero fiscal (`full_number`) no es `sales.number`, y una vez puesto no cambia nunca.
 * Solo la cola lo mueve de estado (`FiscalDispatcher`), y la cola nunca toca `Sale`.
 */
class FiscalDocument extends Model
{
    use BelongsToCompany;

    /** Documento equivalente electronico POS. */
    public const TYPE_POS = 'pos';

    /** Factura electronica de venta. */
    public const TYPE_INVOICE = 'invoice';

    public const TYPE_CREDIT_NOTE = 'credit_note';

    /** Nota de ajuste del documento equivalente POS. */
    public const TYPE_POS_ADJUSTMENT = 'pos_adjustment';

    public const TYPE_SUPPORT = 'support';

    public const TYPE_SUPPORT_ADJUSTMENT = 'support_adjustment';

    /** Los que se emiten en esta entrega (el documento soporte es la fase 8). */
    public const TYPES = [self::TYPE_POS, self::TYPE_INVOICE, self::TYPE_CREDIT_NOTE, self::TYPE_POS_ADJUSTMENT];

    public const TYPE_LABELS = [
        self::TYPE_POS => 'Documento equivalente electrónico POS',
        self::TYPE_INVOICE => 'Factura electrónica de venta',
        self::TYPE_CREDIT_NOTE => 'Nota crédito',
        self::TYPE_POS_ADJUSTMENT => 'Nota de ajuste del documento equivalente POS',
        self::TYPE_SUPPORT => 'Documento soporte',
        self::TYPE_SUPPORT_ADJUSTMENT => 'Nota de ajuste del documento soporte',
    ];

    /** Para las tablas, donde no cabe el nombre largo. */
    public const TYPE_SHORT_LABELS = [
        self::TYPE_POS => 'POS',
        self::TYPE_INVOICE => 'Factura',
        self::TYPE_CREDIT_NOTE => 'Nota crédito',
        self::TYPE_POS_ADJUSTMENT => 'Nota de ajuste',
        self::TYPE_SUPPORT => 'Soporte',
        self::TYPE_SUPPORT_ADJUSTMENT => 'Ajuste soporte',
    ];

    /** La nota que corrige cada tipo. */
    public const NOTE_FOR = [
        self::TYPE_POS => self::TYPE_POS_ADJUSTMENT,
        self::TYPE_INVOICE => self::TYPE_CREDIT_NOTE,
        self::TYPE_SUPPORT => self::TYPE_SUPPORT_ADJUSTMENT,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING, self::STATUS_SENDING, self::STATUS_PROCESSING, self::STATUS_ACCEPTED, self::STATUS_REJECTED, self::STATUS_FAILED,
    ];

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'En espera',
        self::STATUS_SENDING => 'Enviando',
        self::STATUS_PROCESSING => 'En proceso',
        self::STATUS_ACCEPTED => 'Aceptado',
        self::STATUS_REJECTED => 'Rechazado',
        self::STATUS_FAILED => 'Con fallas',
    ];

    /** «Con problemas» en la bandeja. */
    public const PROBLEM_STATUSES = [self::STATUS_REJECTED, self::STATUS_FAILED];

    /** «En proceso» en la bandeja. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_SENDING, self::STATUS_PROCESSING];

    public const PAYMENT_FORM_CASH = 'cash';

    public const PAYMENT_FORM_CREDIT = 'credit';

    public const SCHEME_GTIN = 'gtin';

    public const SCHEME_INTERNAL = 'internal';

    protected $fillable = [
        'uuid', 'revision', 'company_id', 'store_id', 'register_id', 'sale_id', 'purchase_order_id', 'membership_invoice_id',
        'membership_credit_note_id', 'corrects_document_id',
        'provider_account_id', 'provider', 'environment', 'document_type', 'is_test', 'invoice_requested',
        'correction_concept', 'correction_reason', 'numbering_range_id', 'prefix', 'number', 'full_number', 'status',
        'attempts', 'next_attempt_at', 'locked_until', 'last_error', 'issued_at', 'payment_form', 'due_date', 'currency',
        'subtotal', 'discount_total', 'tax_total', 'rounding_total', 'total', 'taxes', 'payments', 'issuer', 'buyer', 'pos',
        'reference', 'meta', 'cufe', 'qr_payload', 'provider_document_id', 'validated_at', 'xml_path', 'pdf_path',
        'provider_messages', 'emailed_at', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'is_test' => 'boolean',
            'invoice_requested' => 'boolean',
            'number' => 'integer',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'locked_until' => 'datetime',
            'issued_at' => 'datetime',
            'due_date' => 'date',
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'tax_total' => 'integer',
            'rounding_total' => 'integer',
            'total' => 'integer',
            'taxes' => 'array',
            'payments' => 'array',
            'issuer' => 'array',
            'buyer' => 'array',
            'pos' => 'array',
            'reference' => 'array',
            'meta' => 'array',
            'provider_messages' => 'array',
            'validated_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (FiscalDocument $document) {
            if (empty($document->uuid)) {
                $document->uuid = (string) Str::uuid();
            }
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(FiscalDocumentLine::class)->orderBy('line_number');
    }

    public function attemptsLog(): HasMany
    {
        return $this->hasMany(FiscalAttempt::class)->latest('id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** En los documentos de la plataforma: la factura de membresia que respalda. */
    public function membershipInvoice(): BelongsTo
    {
        return $this->belongsTo(MembershipInvoice::class);
    }

    public function membershipCreditNote(): BelongsTo
    {
        return $this->belongsTo(MembershipCreditNote::class);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FiscalProviderAccount::class, 'provider_account_id')->withoutGlobalScopes();
    }

    public function range(): BelongsTo
    {
        return $this->belongsTo(FiscalNumberingRange::class, 'numbering_range_id')->withoutGlobalScopes();
    }

    /** En una nota: el documento que corrige. */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_document_id')->withoutGlobalScopes();
    }

    /** Las notas que lo corrigen. */
    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_document_id')->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isNote(): bool
    {
        return in_array($this->document_type, [self::TYPE_CREDIT_NOTE, self::TYPE_POS_ADJUSTMENT, self::TYPE_SUPPORT_ADJUSTMENT], true);
    }

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_ACCEPTED;
    }

    public function isNumbered(): bool
    {
        return $this->full_number !== null && $this->full_number !== '';
    }

    /** Lo que dice el documento cuando el adquirente no se identifico. */
    public function isFinalConsumer(): bool
    {
        return (bool) ($this->buyer['final_consumer'] ?? false);
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->document_type] ?? $this->document_type;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** La llave con que el proveedor reconoce un envio repetido. */
    public function idempotencyKey(): string
    {
        return $this->uuid.'-'.$this->revision;
    }

    /** Documentos de produccion (las pruebas van aparte en la bandeja). */
    public function scopeProduction(Builder $query): Builder
    {
        return $query->where('environment', FiscalProviderAccount::ENV_PRODUCTION);
    }

    /**
     * Lo que se pinta en las tablas de ventas y en el detalle.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'document_type' => $this->document_type,
            'type_label' => $this->typeLabel(),
            'type_short' => self::TYPE_SHORT_LABELS[$this->document_type] ?? $this->document_type,
            'full_number' => $this->full_number,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'cufe' => $this->cufe,
            'is_test' => $this->is_test,
            'environment' => $this->environment,
            'has_pdf' => $this->pdf_path !== null,
            'has_xml' => $this->xml_path !== null,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'last_error' => $this->last_error,
        ];
    }
}
