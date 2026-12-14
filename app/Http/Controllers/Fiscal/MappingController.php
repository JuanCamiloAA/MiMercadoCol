<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\UpdateFiscalMappingsRequest;
use App\Models\FiscalMapping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/** Pestaña «Equivalencias»: lo propio de la empresa contra los codigos del proveedor. */
class MappingController extends Controller
{
    public function update(UpdateFiscalMappingsRequest $request): RedirectResponse
    {
        $account = $request->account();
        abort_if(! $account, 404);

        DB::transaction(function () use ($request, $account) {
            foreach ((array) $request->validated('mappings', []) as $type => $items) {
                foreach ((array) $items as $localKey => $remote) {
                    $remote = trim((string) $remote);
                    $where = [
                        'company_id' => $account->company_id,
                        'provider_account_id' => $account->id,
                        'type' => (string) $type,
                        'local_key' => (string) $localKey,
                    ];

                    if ($remote === '') {
                        FiscalMapping::query()->withoutGlobalScopes()->where($where)->delete();

                        continue;
                    }

                    FiscalMapping::query()->withoutGlobalScopes()->updateOrCreate($where, ['remote_value' => $remote]);
                }
            }
        });

        return back()->with('success', 'Las equivalencias quedaron guardadas.');
    }
}
