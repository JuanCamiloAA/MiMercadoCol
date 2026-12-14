<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\FiscalProfile;
use App\Models\User;
use App\Notifications\FiscalAlertsDigest;
use App\Services\Fiscal\FiscalAlerts;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Una vez al dia: a quien configura la facturacion electronica de cada empresa activa, lo que merece
 * atencion. Si el correo falla, la ronda sigue.
 */
class FiscalAlertsCommand extends Command
{
    protected $signature = 'fiscal:alerts';

    protected $description = 'Avisa por correo los rangos por agotarse, las resoluciones por vencer y los documentos con problemas';

    public function handle(FiscalAlerts $alerts): int
    {
        $companyIds = FiscalProfile::query()->withoutGlobalScopes()
            ->where('status', FiscalProfile::STATUS_LIVE)
            ->pluck('company_id');

        $sent = 0;

        foreach (Company::query()->whereIn('id', $companyIds)->get() as $company) {
            $found = TenantContext::within((int) $company->id, fn () => $alerts->for((int) $company->id));

            if ($found === []) {
                continue;
            }

            $recipients = User::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $user) => $user->can('einvoicing.setup.edit'));

            foreach ($recipients as $user) {
                try {
                    $user->notify(new FiscalAlertsDigest($company->name, $found));
                    $sent++;
                } catch (Throwable $exception) {
                    $this->warn("No se pudo enviar el aviso a {$user->email}: ".class_basename($exception));
                }
            }
        }

        $this->info("Avisos enviados: {$sent}");

        return self::SUCCESS;
    }
}
