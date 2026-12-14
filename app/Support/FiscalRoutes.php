<?php

namespace App\Support;

/**
 * Las pantallas de facturacion electronica se sirven en dos lugares: en la empresa
 * (`einvoicing.*`) y en la plataforma, para su emisor (`platform.einvoicing.issuer.*`). Los
 * controladores son los mismos; lo que redirige o arma un enlace pregunta aqui a cual ir.
 * En el `.tsx` la misma regla vive en `fiscalRoute()` de `lib/einvoicing.ts`.
 */
final class FiscalRoutes
{
    public const PLATFORM_PREFIX = 'platform.einvoicing.issuer.';

    public static function isPlatform(): bool
    {
        return (bool) request()->route()?->named(self::PLATFORM_PREFIX.'*');
    }

    /** `einvoicing.setup` → `platform.einvoicing.issuer.setup` en la plataforma. */
    public static function name(string $name): string
    {
        return self::isPlatform() && str_starts_with($name, 'einvoicing.')
            ? self::PLATFORM_PREFIX.substr($name, strlen('einvoicing.'))
            : $name;
    }
}
