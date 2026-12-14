<?php

namespace App\Services\Fiscal;

use App\Fiscal\DianCatalog;
use App\Models\FiscalMapping;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Register;
use App\Models\Store;
use App\Models\User;

/**
 * La lista del sistema que se empareja con los IDs del proveedor, por tipo de equivalencia: los
 * medios de pago, las tarifas de IVA, las sedes, las cajas, los usuarios, los tipos de documento
 * y las unidades. La pestaña «Equivalencias» y la lista de requisitos leen de aqui.
 */
class FiscalMappingCatalog
{
    public const TYPE_LABELS = [
        FiscalMapping::TYPE_PAYMENT_METHOD => 'Medios de pago',
        FiscalMapping::TYPE_TAX => 'Impuestos',
        FiscalMapping::TYPE_STORE => 'Sedes',
        FiscalMapping::TYPE_REGISTER => 'Cajas',
        FiscalMapping::TYPE_USER => 'Usuarios',
        FiscalMapping::TYPE_DOCUMENT_TYPE => 'Tipos de documento',
        FiscalMapping::TYPE_UNIT => 'Unidades',
    ];

    /**
     * Clave local (como texto) => lo que se lee.
     *
     * @return array<string, string>
     */
    public function localItems(int $companyId, string $type): array
    {
        return match ($type) {
            FiscalMapping::TYPE_PAYMENT_METHOD => PaymentMethod::query()->withoutGlobalScopes()->where('company_id', $companyId)
                ->where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => (string) $name])->all(),
            FiscalMapping::TYPE_TAX => collect(Product::TAX_RATES)->mapWithKeys(fn ($rate) => [
                'iva-'.$rate => $rate > 0 ? "IVA {$rate} %" : 'IVA 0 % (exento)',
            ])->put('excluded', 'Excluido de IVA')->all(),
            FiscalMapping::TYPE_STORE => Store::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
                ->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => (string) $name])->all(),
            FiscalMapping::TYPE_REGISTER => Register::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
                ->orderBy('code')->get(['id', 'code', 'name'])->mapWithKeys(fn (Register $register) => [(string) $register->id => trim($register->code.' · '.$register->name)])->all(),
            FiscalMapping::TYPE_USER => User::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'last_name'])->mapWithKeys(fn (User $user) => [(string) $user->id => trim($user->name.' '.$user->last_name)])->all(),
            FiscalMapping::TYPE_DOCUMENT_TYPE => collect(DianCatalog::ID_TYPES)->mapWithKeys(fn ($code, $key) => [$key => $key])->all(),
            FiscalMapping::TYPE_UNIT => collect(Product::UNIT_LABELS)->all(),
            default => [],
        };
    }
}
