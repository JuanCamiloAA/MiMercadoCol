<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * La fila del emisor de la plataforma (`companies.is_platform_issuer`) no es una empresa cliente:
 * no sale en listados, selector, landing, membresias ni conteos. Se esconde aqui y no en cada
 * consulta para que lo nuevo quede cerrado por defecto; quien la necesita (la facturacion de la
 * plataforma) la pide con `Company::withIssuer()` o `PlatformIssuer`.
 */
class HidePlatformIssuerScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->getTable().'.is_platform_issuer', false);
    }
}
