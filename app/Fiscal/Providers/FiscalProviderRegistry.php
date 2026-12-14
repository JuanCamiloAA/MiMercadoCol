<?php

namespace App\Fiscal\Providers;

use App\Services\PlatformSettingsService;
use InvalidArgumentException;

/**
 * Los conectores de facturacion electronica que existen y cuales deja usar la plataforma
 * (Plataforma > Facturacion electronica). Igual que `GatewayRegistry`.
 *
 * Un conector nuevo: una clase en `app/Fiscal/Providers` que implemente `FiscalProvider`, una
 * linea aqui y su contrato verificado en `config/<proveedor>.php`.
 */
class FiscalProviderRegistry
{
    public const DRIVERS = [
        FakeFiscalProvider::PROVIDER => FakeFiscalProvider::class,
        GenericApiProvider::PROVIDER => GenericApiProvider::class,
    ];

    /** @var array<string, FiscalProvider> */
    protected array $instances = [];

    public function __construct(protected PlatformSettingsService $platform) {}

    public function for(string $provider): FiscalProvider
    {
        $class = self::DRIVERS[$provider] ?? null;

        if ($class === null) {
            throw new InvalidArgumentException("Conector de facturación desconocido: {$provider}");
        }

        return $this->instances[$provider] ??= app($class);
    }

    public function exists(string $provider): bool
    {
        return isset(self::DRIVERS[$provider]);
    }

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys(self::DRIVERS);
    }

    /** Si la plataforma deja que las empresas elijan este conector hoy. */
    public function isEnabled(string $provider): bool
    {
        return $this->exists($provider) && in_array($provider, $this->enabled(), true);
    }

    /**
     * @return list<string>
     */
    public function enabled(): array
    {
        $stored = $this->platform->get('einvoicing.company_providers');

        return array_values(array_intersect($this->providers(), is_array($stored) ? $stored : []));
    }

    /**
     * Lo que las pantallas necesitan de cada conector: nombre, descripcion, llaves, capacidades,
     * equivalencias e instrucciones del webhook.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogue(bool $onlyEnabled = true): array
    {
        $rows = [];

        foreach ($this->providers() as $provider) {
            if ($onlyEnabled && ! $this->isEnabled($provider)) {
                continue;
            }

            $connector = $this->for($provider);
            $rows[] = [
                'provider' => $provider,
                'label' => $connector->label(),
                'description' => $connector->description(),
                'fields' => $connector->fields(),
                'capabilities' => $connector->capabilities(),
                'mappings' => $connector->mappings(),
                'webhook_instructions' => $connector->webhookInstructions(),
                'enabled' => $this->isEnabled($provider),
                'testing_only' => $provider === FakeFiscalProvider::PROVIDER,
            ];
        }

        return $rows;
    }
}
