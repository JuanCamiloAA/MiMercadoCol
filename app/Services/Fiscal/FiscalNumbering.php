<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProviderAccount;
use App\Services\NumberSequenceService;
use Illuminate\Support\Collection;

/**
 * El numero fiscal de un documento. Sale de un rango autorizado y vigente, buscando de lo mas
 * puntual a lo mas amplio: caja → sede → empresa. Un documento numerado nunca pide otro numero: ni
 * al reintentar, ni al corregir, ni al cambiar de cuenta.
 */
class FiscalNumbering
{
    public const NO_RANGE_PREFIX = 'No hay numeración vigente para';

    public function __construct(
        protected NumberSequenceService $numbers,
        protected FiscalActivation $activation,
    ) {}

    /**
     * Los rangos que le sirven, del mas puntual al mas amplio.
     *
     * @return Collection<int, FiscalNumberingRange>
     */
    public function candidates(FiscalDocument $document): Collection
    {
        $today = now();

        return FiscalNumberingRange::query()->withoutGlobalScopes()
            ->where('company_id', $document->company_id)
            ->where('environment', $document->environment)
            ->where('document_type', $document->document_type)
            ->where('is_active', true)
            ->where(function ($query) use ($document) {
                $query->where(fn ($q) => $q->whereNull('register_id')->whereNull('store_id'));

                if ($document->store_id) {
                    $query->orWhere(fn ($q) => $q->whereNull('register_id')->where('store_id', $document->store_id));
                }

                if ($document->register_id) {
                    $query->orWhere('register_id', $document->register_id);
                }
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (FiscalNumberingRange $range) => $range->isValidOn($today))
            ->sortBy(fn (FiscalNumberingRange $range) => [$range->register_id ? 0 : ($range->store_id ? 1 : 2), $range->id])
            ->values();
    }

    public function resolveRange(FiscalDocument $document): ?FiscalNumberingRange
    {
        return $this->candidates($document)->first(fn (FiscalNumberingRange $range) => $range->remaining() > 0);
    }

    /**
     * Le pone numero si le falta. Devuelve false si no hay rango (el documento queda en espera con
     * el aviso). Se llama dentro de la transaccion de quien crea el documento.
     */
    public function assign(FiscalDocument $document, ?FiscalProviderAccount $account = null): bool
    {
        if ($document->isNumbered()) {
            return true;
        }

        $account ??= $document->account;
        $connector = $account ? $this->activation->connector($account) : null;

        // El proveedor numera: el numero llega con la respuesta.
        if ($account && $connector && $connector->numbersFor($account)) {
            return true;
        }

        foreach ($this->candidates($document) as $range) {
            try {
                $number = $this->numbers->nextInRange($range);
            } catch (RangeExhausted) {
                continue;
            }

            $document->fill([
                'numbering_range_id' => $range->id,
                'prefix' => $range->prefix,
                'number' => $number,
                'full_number' => $range->prefix.$number,
            ]);

            if ($document->last_error !== null && str_starts_with($document->last_error, self::NO_RANGE_PREFIX)) {
                $document->last_error = null;
            }

            if ($document->exists) {
                $document->save();
            }

            return true;
        }

        $document->last_error = $this->noRangeMessage($document);

        if ($document->exists) {
            $document->save();
        }

        return false;
    }

    public function noRangeMessage(FiscalDocument $document): string
    {
        $type = mb_strtolower(FiscalDocument::TYPE_SHORT_LABELS[$document->document_type] ?? $document->document_type);
        $environment = mb_strtolower(FiscalProviderAccount::ENVIRONMENT_LABELS[$document->environment] ?? $document->environment);

        return self::NO_RANGE_PREFIX." {$type} en {$environment}. Agrégala en Facturación electrónica › Configuración › Numeración.";
    }
}
