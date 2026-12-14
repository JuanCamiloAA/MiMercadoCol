<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Empresa activa de la peticion.
 *
 * Un usuario de empresa siempre trabaja sobre la suya. El super administrador puede elegir
 * una en la barra superior: mientras no elija ninguna ve el consolidado.
 */
final class TenantContext
{
    public const SESSION_KEY = 'super_admin_active_company_id';

    public static function superAdminSelectedCompanyId(): ?int
    {
        $user = Auth::guard('web')->user();

        if (! $user?->isSuperAdmin()) {
            return null;
        }

        $raw = session(self::SESSION_KEY);

        return ($raw === null || $raw === '') ? null : (int) $raw;
    }

    public static function isConsolidatedSuperAdmin(?User $user = null): bool
    {
        $user = $user ?? Auth::guard('web')->user();

        return (bool) $user?->isSuperAdmin() && self::superAdminSelectedCompanyId() === null;
    }

    public static function activeCompanyId(?User $user = null): ?int
    {
        $user = $user ?? Auth::guard('web')->user();

        if (! $user) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            return self::superAdminSelectedCompanyId();
        }

        return $user->company_id ? (int) $user->company_id : null;
    }

    /**
     * La empresa activa como modelo, o null en consolidado.
     *
     * Se lee siempre de aqui y nunca de `$user->company`: el super usuario no tiene empresa
     * propia, la elige en el selector. Se guarda en los atributos de la peticion, que es su
     * vida util: la siguiente peticion vuelve a leerla.
     */
    public static function company(?User $user = null): ?Company
    {
        $id = self::activeCompanyId($user);

        if ($id === null) {
            return null;
        }

        $request = request();
        $cached = $request->attributes->get('tenant.company');

        if ($cached instanceof Company && $cached->id === $id) {
            return $cached;
        }

        // Con el emisor: las pantallas de facturacion de la plataforma corren `within()` de el.
        // El selector no deja elegirlo, porque lo valida contra `Company::query()`.
        $company = Company::withIssuer()->find($id);
        $request->attributes->set('tenant.company', $company);

        return $company;
    }

    /**
     * El super usuario pasa a trabajar en esa empresa. La sede elegida era de la anterior: se olvida.
     */
    public static function enter(int $companyId): void
    {
        session([self::SESSION_KEY => $companyId]);
        session()->forget(StoreContext::SESSION_KEY);
        self::forgetCompany();
    }

    /**
     * Corre `$callback` con esa empresa como activa y despues deja la que habia.
     *
     * Para la carga masiva de plataforma: importa para la empresa del formulario, no para la de la
     * barra superior, y los servicios que mueven inventario o plata consultan con `CompanyScope`.
     * Sin esto, un super usuario con otra empresa elegida no encontraria las existencias de la
     * destino y crearia filas repetidas. Un usuario de empresa ya trabaja siempre sobre la suya.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function within(int $companyId, \Closure $callback): mixed
    {
        $user = Auth::guard('web')->user();

        if (! $user?->isSuperAdmin()) {
            return $callback();
        }

        $had = session()->has(self::SESSION_KEY);
        $previous = session(self::SESSION_KEY);

        session([self::SESSION_KEY => $companyId]);
        self::forgetCompany();

        try {
            return $callback();
        } finally {
            $had ? session([self::SESSION_KEY => $previous]) : session()->forget(self::SESSION_KEY);
            self::forgetCompany();
        }
    }

    /**
     * Olvida la empresa guardada en la peticion (despues de editarla).
     */
    public static function forgetCompany(): void
    {
        request()->attributes->remove('tenant.company');
    }

    /**
     * company_id obligatorio para altas y modificaciones, que nunca pueden ser globales.
     *
     * @throws ValidationException
     */
    public static function requireCompanyId(?User $user = null): int
    {
        $user = $user ?? Auth::guard('web')->user();
        $id = self::activeCompanyId($user);

        if ($id !== null) {
            return $id;
        }

        throw ValidationException::withMessages([
            'company_id' => ['Selecciona una empresa en la parte superior para registrar datos.'],
        ]);
    }
}
