<?php

namespace App\Http\Controllers\Fiscal;

use App\Fiscal\Providers\FiscalProvider;
use App\Http\Controllers\Concerns\AuthorizesCompanyRecords;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\StoreFiscalRangeRequest;
use App\Http\Requests\Fiscal\UpdateFiscalRangeRequest;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProviderAccount;
use App\Services\Fiscal\FiscalActivation;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Pestaña «Numeración»: las resoluciones de la DIAN. Una numeracion usada no se borra ni cambia
 * su inicio: se desactiva (lo cuida `SaveFiscalRangeRequest`).
 */
class RangeController extends Controller
{
    use AuthorizesCompanyRecords;

    public function __construct(protected FiscalActivation $activation) {}

    public function store(StoreFiscalRangeRequest $request): RedirectResponse
    {
        FiscalNumberingRange::query()->create($request->attributesToSave() + [
            'company_id' => TenantContext::requireCompanyId(),
            'created_by_user_id' => $request->user()->id,
        ]);

        return back()->with('success', 'La numeración quedó guardada.');
    }

    public function update(UpdateFiscalRangeRequest $request, FiscalNumberingRange $range): RedirectResponse
    {
        $this->authorizeCompany($range);

        $range->fill($request->attributesToSave())->save();

        return back()->with('success', 'La numeración quedó guardada.');
    }

    /**
     * «Traer del proveedor»: solo si el conector declara `numbering_sync`. Se casan por
     * `provider_reference`; lo que el proveedor ya no trae no se borra (puede tener documentos).
     */
    public function sync(Request $request): RedirectResponse
    {
        $companyId = TenantContext::requireCompanyId();
        $environment = $request->input('environment') === FiscalProviderAccount::ENV_TESTING
            ? FiscalProviderAccount::ENV_TESTING
            : FiscalProviderAccount::ENV_PRODUCTION;

        $account = $this->activation->currentAccount($companyId, $environment);
        $connector = $account ? $this->activation->connector($account) : null;

        if (! $account || ! $connector || ! $connector->supportsFor($account, FiscalProvider::CAP_NUMBERING_SYNC)) {
            return back()->with('error', 'El proveedor en uso no entrega las numeraciones: agrégalas a mano.');
        }

        try {
            $remote = $connector->numberingRanges($account);
        } catch (Throwable) {
            return back()->with('error', 'El proveedor no respondió. Intenta de nuevo en un momento.');
        }

        $count = 0;

        foreach ($remote as $item) {
            $reference = (string) ($item['provider_reference'] ?? '');
            $type = (string) ($item['document_type'] ?? '');

            if ($reference === '' || ! in_array($type, FiscalDocument::TYPES, true)) {
                continue;
            }

            $range = FiscalNumberingRange::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('environment', $environment)
                ->where('provider_reference', $reference)
                ->first() ?? new FiscalNumberingRange([
                    'company_id' => $companyId,
                    'environment' => $environment,
                    'provider_reference' => $reference,
                    'is_active' => true,
                    'created_by_user_id' => $request->user()->id,
                ]);

            $range->fill([
                'document_type' => $type,
                'prefix' => strtoupper((string) ($item['prefix'] ?? '')),
                'from_number' => (int) ($item['from_number'] ?? 1),
                'to_number' => (int) ($item['to_number'] ?? 1),
                'resolution_number' => $item['resolution_number'] ?? null,
                'resolution_date' => $item['resolution_date'] ?? null,
                'valid_from' => $item['valid_from'] ?? null,
                'valid_to' => $item['valid_to'] ?? null,
            ]);

            // Lo usado no cambia de inicio, aunque el proveedor diga otra cosa.
            if ($range->exists && $range->lastUsed() !== null) {
                $range->from_number = (int) $range->getOriginal('from_number');
            }

            $range->save();
            $count++;
        }

        return back()->with('success', $count === 0
            ? 'El proveedor no devolvió numeraciones.'
            : ($count === 1 ? 'Se trajo 1 numeración del proveedor.' : "Se trajeron {$count} numeraciones del proveedor."));
    }
}
