<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\NumberSequenceService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una numeracion autorizada por la DIAN (o la de prueba del proveedor).
 *
 * Alcance: si tiene caja, solo esa caja; si tiene sede, esa sede; si no, toda la empresa. El
 * contador vive en `document_counters` con la llave `fiscal:{id}` y lo consume
 * `NumberSequenceService::nextInRange()`. Un rango con documentos no se borra: se desactiva.
 */
class FiscalNumberingRange extends Model
{
    use BelongsToCompany;

    /** Cuando avisar que se acaba: quedan menos de este porcentaje. */
    public const LOW_PERCENT = 10;

    /** Dias antes del vencimiento de la resolucion en que se avisa. */
    public const EXPIRY_WARNING_DAYS = 30;

    protected $fillable = [
        'company_id', 'environment', 'document_type', 'store_id', 'register_id', 'resolution_number', 'resolution_date',
        'prefix', 'from_number', 'to_number', 'valid_from', 'valid_to', 'technical_key', 'provider_reference', 'is_active',
        'created_by_user_id',
    ];

    protected $hidden = ['technical_key'];

    protected function casts(): array
    {
        return [
            'from_number' => 'integer',
            'to_number' => 'integer',
            'resolution_date' => 'date',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'technical_key' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FiscalDocument::class, 'numbering_range_id');
    }

    public function counterKey(): string
    {
        return NumberSequenceService::fiscalKey($this);
    }

    /** El ultimo numero entregado, o null si todavia no se ha usado. */
    public function lastUsed(): ?int
    {
        $last = DocumentCounter::query()
            ->where('company_id', $this->company_id)
            ->where('store_id', 0)
            ->where('key', $this->counterKey())
            ->value('last_number');

        return $last === null ? null : (int) $last;
    }

    public function used(): int
    {
        $last = $this->lastUsed();

        return $last === null ? 0 : max(0, $last - $this->from_number + 1);
    }

    public function size(): int
    {
        return max(0, $this->to_number - $this->from_number + 1);
    }

    public function remaining(): int
    {
        return max(0, $this->size() - $this->used());
    }

    public function isValidOn(CarbonInterface $day): bool
    {
        $date = $day->toDateString();

        return (! $this->valid_from || $this->valid_from->toDateString() <= $date)
            && (! $this->valid_to || $this->valid_to->toDateString() >= $date);
    }

    public function isRunningLow(): bool
    {
        return $this->size() > 0 && $this->remaining() * 100 < $this->size() * self::LOW_PERCENT;
    }

    public function expiresSoon(?CarbonInterface $today = null): bool
    {
        $today ??= now();

        return $this->valid_to !== null && $this->valid_to->diffInDays($today->copy()->startOfDay(), true) <= self::EXPIRY_WARNING_DAYS
            && $this->valid_to->toDateString() >= $today->toDateString();
    }

    /**
     * «Caja C1», «Sede Centro» o «Toda la empresa». No se llama `scopeLabel`: Eloquent tomaria
     * cualquier `scope*` por un filtro de consulta.
     */
    public function reachLabel(): string
    {
        if ($this->register_id) {
            return 'Caja '.($this->register?->code ?? $this->register?->name ?? $this->register_id);
        }

        if ($this->store_id) {
            return 'Sede '.($this->store?->name ?? $this->store_id);
        }

        return 'Toda la empresa';
    }
}
