<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Lo que la plataforma le factura a una empresa por un periodo de membresia.
 *
 * Los montos son el libro: `balance() = total − paid_total − credited_total + refunded_total`.
 * Positivo, la empresa debe; cero, quedo saldada; negativo, hay plata por devolverle. Solo
 * `MembershipInvoiceService` mueve esas columnas y el estado sale de ellas (`deriveStatus()`).
 */
class MembershipInvoice extends Model
{
    public const NUMBER_PREFIX = 'FM-';

    /** La renovacion programada (`membership:process`). */
    public const SOURCE_RENEWAL = 'renewal';

    /** Nacio de un pago aprobado que no tenia factura (tarjeta o pago en linea). */
    public const SOURCE_PAYMENT = 'payment';

    /** «Generar cobro» o «Registrar pago» del super usuario. */
    public const SOURCE_PLATFORM = 'platform';

    /** La contratacion en linea. */
    public const SOURCE_SIGNUP = 'signup';

    public const SOURCE_LABELS = [
        self::SOURCE_RENEWAL => 'Renovación',
        self::SOURCE_PAYMENT => 'Pago de la empresa',
        self::SOURCE_PLATFORM => 'Plataforma',
        self::SOURCE_SIGNUP => 'Contratación en línea',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    /** Una nota credito la dejo en cero sin plata de por medio. */
    public const STATUS_CREDITED = 'credited';

    /** La nota paso de lo que faltaba: hay plata por devolver. */
    public const STATUS_REFUND_DUE = 'refund_due';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PARTIAL, self::STATUS_PAID, self::STATUS_CREDITED, self::STATUS_REFUND_DUE];

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Por pagar',
        self::STATUS_PARTIAL => 'Abonada',
        self::STATUS_PAID => 'Pagada',
        self::STATUS_CREDITED => 'Anulada con nota',
        self::STATUS_REFUND_DUE => 'Por devolver',
    ];

    /** Las que tienen saldo a cargo de la empresa. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_PARTIAL];

    protected $fillable = [
        'company_id', 'number', 'source', 'membership_plan_id', 'billing_cycle_id', 'concept', 'period_starts_at', 'period_ends_at',
        'currency', 'list_price', 'price_reason', 'tax_rate', 'subtotal', 'tax_total', 'total', 'paid_total', 'credited_total',
        'refunded_total', 'status', 'issued_at', 'due_at', 'paid_at', 'renewed_at', 'buyer', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
            'list_price' => 'integer',
            'tax_rate' => 'float',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'total' => 'integer',
            'paid_total' => 'integer',
            'credited_total' => 'integer',
            'refunded_total' => 'integer',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'renewed_at' => 'datetime',
            'buyer' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class, 'billing_cycle_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(MembershipCharge::class)->orderBy('id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(MembershipCreditNote::class)->orderBy('id');
    }

    /** La factura electronica (sin contar las pruebas). */
    public function fiscalDocument(): HasOne
    {
        return $this->hasOne(FiscalDocument::class)->withoutGlobalScopes()->whereNull('membership_credit_note_id')->where('is_test', false);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function balance(): int
    {
        return (int) $this->total - (int) $this->paid_total - (int) $this->credited_total + (int) $this->refunded_total;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** El estado que dicen los montos. */
    public function deriveStatus(): string
    {
        $balance = $this->balance();

        return match (true) {
            $balance < 0 => self::STATUS_REFUND_DUE,
            $balance > 0 => (int) $this->paid_total > 0 ? self::STATUS_PARTIAL : self::STATUS_PENDING,
            (int) $this->credited_total >= (int) $this->total && (int) $this->paid_total <= (int) $this->refunded_total => self::STATUS_CREDITED,
            default => self::STATUS_PAID,
        };
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? $this->source;
    }
}
