<?php

namespace App\Models;

use App\Fiscal\DianCatalog;
use App\Models\Concerns\BelongsToCompany;
use App\Services\Fiscal\FiscalActivation;
use Database\Factories\FiscalProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La empresa como emisor de facturacion electronica y el estado del modulo.
 *
 * Sin fila, la empresa no factura electronicamente. El estado solo lo mueve `FiscalActivation`.
 * Razon social, nombre comercial y NIT visible siguen en `companies` (Ajustes > Empresa): aqui no
 * se duplican.
 */
class FiscalProfile extends Model
{
    /** @use HasFactory<FiscalProfileFactory> */
    use BelongsToCompany, HasFactory;

    public const STATUS_OFF = 'off';

    public const STATUS_SETUP = 'setup';

    public const STATUS_LIVE = 'live';

    public const STATUSES = [self::STATUS_OFF, self::STATUS_SETUP, self::STATUS_LIVE];

    public const STATUS_LABELS = [
        self::STATUS_OFF => 'Apagada',
        self::STATUS_SETUP => 'En preparación',
        self::STATUS_LIVE => 'Activa',
    ];

    public const PERSON_LEGAL = DianCatalog::PERSON_LEGAL;

    public const PERSON_NATURAL = DianCatalog::PERSON_NATURAL;

    protected $fillable = [
        'company_id', 'status', 'person_type', 'tax_number', 'check_digit', 'vat_responsible', 'responsibilities',
        'economic_activity', 'commercial_registration', 'municipality_code', 'address', 'postal_code', 'email', 'phone',
        'status_changed_at', 'status_changed_by_user_id', 'activated_at', 'activated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'vat_responsible' => 'boolean',
            'responsibilities' => 'array',
            'status_changed_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // `emits()` se memoriza por peticion: un cambio de estado tiene que verse en la siguiente venta.
        static::saved(fn (FiscalProfile $profile) => app(FiscalActivation::class)->forget((int) $profile->company_id));
        static::deleted(fn (FiscalProfile $profile) => app(FiscalActivation::class)->forget((int) $profile->company_id));
    }

    protected static function newFactory(): FiscalProfileFactory
    {
        return FiscalProfileFactory::new();
    }

    public function municipality(): BelongsTo
    {
        return $this->belongsTo(DaneMunicipality::class, 'municipality_code', 'code');
    }

    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by_user_id');
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_user_id');
    }

    public function isLive(): bool
    {
        return $this->status === self::STATUS_LIVE;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** El NIT con su DV, como se imprime: `900111222-3`. */
    public function formattedTaxNumber(): ?string
    {
        if (! $this->tax_number) {
            return null;
        }

        return $this->check_digit !== null && $this->check_digit !== '' ? "{$this->tax_number}-{$this->check_digit}" : $this->tax_number;
    }
}
