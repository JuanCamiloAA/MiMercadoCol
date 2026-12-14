<?php

namespace App\Models;

use App\Fiscal\DianCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * La nota credito de una factura de membresia, casi siempre porque la empresa desistio del plan.
 *
 * Primero salda lo que faltaba por pagar (`applied_to_balance`); lo que pase de ahi ya estaba
 * pagado y queda por devolver (`refund_amount`) hasta que el super usuario registre la devolucion.
 */
class MembershipCreditNote extends Model
{
    public const NUMBER_PREFIX = 'NCM-';

    /** Los dias que faltan del periodo. */
    public const MODE_PRORATED = 'prorated';

    /** El periodo completo. */
    public const MODE_FULL = 'full';

    /** Un valor que decide el super usuario. */
    public const MODE_CUSTOM = 'custom';

    public const MODES = [self::MODE_PRORATED, self::MODE_FULL, self::MODE_CUSTOM];

    public const MODE_LABELS = [
        self::MODE_PRORATED => 'Días sin usar',
        self::MODE_FULL => 'Periodo completo',
        self::MODE_CUSTOM => 'Valor a criterio',
    ];

    protected $fillable = [
        'company_id', 'membership_invoice_id', 'number', 'mode', 'reason', 'unused_days', 'period_days', 'subtotal', 'tax_total',
        'amount', 'applied_to_balance', 'refund_amount', 'refunded_amount', 'refund_means', 'refund_reference', 'refund_note',
        'refund_receipt_path', 'refunded_at', 'refunded_by_user_id', 'cancels_membership', 'issued_at', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'unused_days' => 'integer',
            'period_days' => 'integer',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'amount' => 'integer',
            'applied_to_balance' => 'integer',
            'refund_amount' => 'integer',
            'refunded_amount' => 'integer',
            'refunded_at' => 'datetime',
            'cancels_membership' => 'boolean',
            'issued_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(MembershipInvoice::class, 'membership_invoice_id');
    }

    public function fiscalDocument(): HasOne
    {
        return $this->hasOne(FiscalDocument::class)->withoutGlobalScopes()->where('is_test', false);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by_user_id');
    }

    /** Lo que falta devolver de esta nota. */
    public function refundPending(): int
    {
        return max(0, (int) $this->refund_amount - (int) $this->refunded_amount);
    }

    public function modeLabel(): string
    {
        return self::MODE_LABELS[$this->mode] ?? $this->mode;
    }

    public function refundMeansLabel(): ?string
    {
        return $this->refund_means ? (DianCatalog::PAYMENT_MEANS[$this->refund_means] ?? $this->refund_means) : null;
    }
}
