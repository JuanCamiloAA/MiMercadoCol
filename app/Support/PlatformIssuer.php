<?php

namespace App\Support;

use App\Models\Company;
use App\Services\PlatformSettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La plataforma como emisor de sus facturas de membresia.
 *
 * Es una fila de `companies` con `is_platform_issuer`, escondida de todo lo demas por
 * `HidePlatformIssuerScope`. Asi la facturacion electronica (perfil, cuentas del proveedor,
 * numeracion, documentos, cola) sirve sin una copia para la plataforma: todo va por `company_id`.
 * Nace la primera vez que se la pide. No tiene sedes, cajas, usuarios, plan ni medios de pago.
 */
final class PlatformIssuer
{
    protected const MEMO_KEY = 'platform.issuer_id';

    public const TAX_ID_PLACEHOLDER = 'EMISOR-PLATAFORMA';

    /** El id del emisor; lo crea si todavia no existe. */
    public static function id(): int
    {
        $memo = request()->attributes->get(self::MEMO_KEY);

        if (is_int($memo) && Company::withIssuer()->whereKey($memo)->exists()) {
            return $memo;
        }

        $id = self::existingId() ?? self::create();
        request()->attributes->set(self::MEMO_KEY, $id);

        return $id;
    }

    /** El id del emisor si ya existe, sin crearlo. */
    public static function existingId(): ?int
    {
        $id = Company::withIssuer()->where('is_platform_issuer', true)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public static function company(): Company
    {
        return Company::withIssuer()->findOrFail(self::id());
    }

    public static function is(?int $companyId): bool
    {
        return $companyId !== null && $companyId === self::existingId();
    }

    /**
     * Crea la fila con el nombre de la plataforma. El bloqueo evita que dos peticiones a la vez
     * creen dos emisores; dentro se vuelve a mirar.
     */
    protected static function create(): int
    {
        return Cache::lock('platform-issuer:create', 10)->block(5, function () {
            return DB::transaction(function () {
                $existing = self::existingId();

                if ($existing !== null) {
                    return $existing;
                }

                $name = app(PlatformSettingsService::class)->name();
                $company = new Company;
                $company->forceFill([
                    'name' => $name,
                    'legal_name' => $name,
                    // `tax_id` es unico y obligatorio, y el NIT de la plataforma puede ser el de una
                    // empresa cliente (la duena tambien vende con el sistema). El NIT con que se
                    // factura vive en el perfil fiscal del emisor, no aqui.
                    'tax_id' => self::TAX_ID_PLACEHOLDER,
                    'is_active' => true,
                    'is_platform_issuer' => true,
                    'show_on_landing' => false,
                    'auto_renew' => false,
                    'currency' => 'COP',
                ])->save();

                return (int) $company->id;
            });
        });
    }
}
