<?php

namespace App\Services\Fiscal;

use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Models\FiscalDocument;
use App\Models\FiscalNumberingRange;
use App\Models\FiscalProviderAccount;
use App\Support\FiscalRoutes;

/**
 * Lo que merece aviso de una empresa: rango por agotarse, resolucion por vencer, documentos con
 * problemas o con mas de dos horas en proceso, y el conector apagado por la plataforma. Lo pinta el
 * resumen y lo escribe `fiscal:alerts`.
 */
class FiscalAlerts
{
    /** Horas en proceso a partir de las cuales un documento merece aviso. */
    public const STUCK_HOURS = 2;

    public function __construct(
        protected FiscalActivation $activation,
        protected FiscalProviderRegistry $providers,
    ) {}

    /**
     * @return list<array{key: string, tone: string, message: string, link: ?string}>
     */
    public function for(int $companyId): array
    {
        $alerts = [];

        $ranges = FiscalNumberingRange::query()->withoutGlobalScopes()
            ->with(['store' => fn ($q) => $q->withoutGlobalScopes(), 'register' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->where('environment', FiscalProviderAccount::ENV_PRODUCTION)
            ->where('is_active', true)
            ->get();

        foreach ($ranges as $range) {
            $label = (FiscalDocument::TYPE_SHORT_LABELS[$range->document_type] ?? $range->document_type).' '.$range->prefix.' ('.$range->reachLabel().')';

            if ($range->remaining() === 0) {
                $alerts[] = $this->alert('range_exhausted_'.$range->id, 'danger', "La numeración {$label} se agotó.", 'numbering');
            } elseif ($range->isRunningLow()) {
                $alerts[] = $this->alert('range_low_'.$range->id, 'warn', "A la numeración {$label} le quedan {$range->remaining()} números.", 'numbering');
            }

            if ($range->valid_to && $range->valid_to->toDateString() < now()->toDateString()) {
                $alerts[] = $this->alert('range_expired_'.$range->id, 'danger', "La resolución de {$label} venció el {$range->valid_to->format('d/m/Y')}.", 'numbering');
            } elseif ($range->expiresSoon()) {
                $alerts[] = $this->alert('range_expiring_'.$range->id, 'warn', "La resolución de {$label} vence el {$range->valid_to->format('d/m/Y')}.", 'numbering');
            }
        }

        $problems = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_test', false)
            ->whereIn('status', FiscalDocument::PROBLEM_STATUSES)
            ->count();

        if ($problems > 0) {
            $alerts[] = [
                'key' => 'documents_problems',
                'tone' => 'danger',
                'message' => $problems === 1 ? 'Hay 1 documento con problemas.' : "Hay {$problems} documentos con problemas.",
                'link' => $this->link('einvoicing.documents.index', ['status' => 'problems']),
            ];
        }

        $stuck = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_test', false)
            ->whereIn('status', FiscalDocument::OPEN_STATUSES)
            ->where('issued_at', '<', now()->subHours(self::STUCK_HOURS))
            ->count();

        if ($stuck > 0) {
            $alerts[] = [
                'key' => 'documents_stuck',
                'tone' => 'warn',
                'message' => $stuck === 1 ? 'Hay 1 documento con más de dos horas en proceso.' : "Hay {$stuck} documentos con más de dos horas en proceso.",
                'link' => $this->link('einvoicing.documents.index', ['status' => 'open']),
            ];
        }

        $account = $this->activation->currentAccount($companyId, FiscalProviderAccount::ENV_PRODUCTION);

        if ($account && ! $this->providers->isEnabled($account->provider)) {
            $alerts[] = $this->alert('provider_disabled', 'danger', 'La plataforma apagó el conector de tu cuenta de producción: las ventas nuevas no se pueden enviar con él.', 'provider');
        }

        return $alerts;
    }

    /**
     * @return array{key: string, tone: string, message: string, link: ?string}
     */
    protected function alert(string $key, string $tone, string $message, string $tab): array
    {
        return ['key' => $key, 'tone' => $tone, 'message' => $message, 'link' => $this->link('einvoicing.setup', ['tab' => $tab])];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function link(string $name, array $parameters = []): ?string
    {
        $name = FiscalRoutes::name($name);

        return app('router')->has($name) ? route($name, $parameters, false) : null;
    }
}
