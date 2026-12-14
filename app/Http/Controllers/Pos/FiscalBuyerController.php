<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Concerns\AuthorizesCompanyRecords;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\StorePosFiscalBuyerRequest;
use App\Http\Requests\Pos\UpdatePosFiscalBuyerRequest;
use App\Models\Customer;
use App\Models\CustomerBalance;
use App\Services\PosCustomerPresenter;
use App\Support\StoreContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * «Datos de facturación» desde la caja: crear el adquirente o completar lo que le falta a uno que
 * ya existe. Solo datos fiscales: el cupo y los plazos se manejan en Clientes.
 */
class FiscalBuyerController extends Controller
{
    use AuthorizesCompanyRecords;

    public function __construct(protected PosCustomerPresenter $presenter) {}

    public function store(StorePosFiscalBuyerRequest $request): JsonResponse
    {
        $customer = DB::transaction(function () use ($request) {
            $customer = Customer::query()->create($request->fiscalAttributes() + [
                'company_id' => TenantContext::requireCompanyId(),
                'preferred_store_id' => StoreContext::activeStoreId(),
                'is_active' => true,
            ]);

            CustomerBalance::query()->firstOrCreate(['customer_id' => $customer->id], ['balance' => 0, 'overdue_balance' => 0]);

            return $customer;
        });

        return response()->json(['customer' => $this->present($customer)], 201);
    }

    public function update(UpdatePosFiscalBuyerRequest $request, Customer $customer): JsonResponse
    {
        $this->authorizeCompany($customer);

        // Al consumidor final generico no se le escribe: es de todos.
        abort_if($customer->isGenericConsumer(), 422, 'Al consumidor final no se le ponen datos de facturación: crea el cliente.');

        $customer->fill($request->fiscalAttributes($customer))->save();

        return response()->json(['customer' => $this->present($customer->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Customer $customer): array
    {
        return $this->presenter->present(collect([$customer]))->first();
    }
}
