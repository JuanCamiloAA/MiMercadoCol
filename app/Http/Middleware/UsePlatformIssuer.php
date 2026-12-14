<?php

namespace App\Http\Middleware;

use App\Support\PlatformIssuer;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Las pantallas de facturacion electronica de la plataforma son las mismas de una empresa, con el
 * emisor de la plataforma como empresa activa: `CompanyScope`, `TenantContext` y los controladores
 * de `Fiscal\` trabajan sobre el sin saberlo. Al salir queda la empresa que el super usuario tenia
 * elegida.
 *
 * Corre antes de `SubstituteBindings` (prioridad en `bootstrap/app.php`): asi `{account}`,
 * `{range}` y `{document}` se buscan entre los del emisor y nunca entre los de una empresa.
 */
class UsePlatformIssuer
{
    public function handle(Request $request, Closure $next): Response
    {
        return TenantContext::within(PlatformIssuer::id(), fn () => $next($request));
    }
}
