<?php

namespace App\Http\Requests;

use App\Http\Controllers\Pos\AuthorizationController;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\SalePayment;
use App\Services\Fiscal\FiscalActivation;
use App\Services\Fiscal\FiscalBuyerRules;
use App\Services\SaleService;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePosSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('pos.sale.create') ?? false;
    }

    public function rules(): array
    {
        $companyId = TenantContext::activeCompanyId();

        return [
            'items' => ['required', 'array', 'min:1'],
            // Cada linea es un articulo o un servicio, nunca los dos (se revisa en `withValidator`).
            'items.*.product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query->where('company_id', $companyId))],
            'items.*.service_id' => [
                'nullable', 'integer',
                Rule::exists('services', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('is_active', true)->whereNull('deleted_at')),
            ],
            // Los articulos que de verdad lleva el servicio en esta venta. Uno del maestro que no
            // venga es un articulo quitado. Los precios los pone el servidor.
            'items.*.components' => ['nullable', 'array', 'max:60'],
            'items.*.components.*.product_id' => ['required', 'integer'],
            'items.*.components.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.components.*.discount' => ['nullable', 'integer', 'min:0'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
            // El cajero puede decidir no aplicarle la promocion a una linea.
            'items.*.skip_promotion' => ['nullable', 'boolean'],
            // Un pago por medio CONFIGURADO: Nequi y Daviplata son dos transferencias y valen juntos.
            // Si el medio vale en esta caja, a esta hora y por ese monto lo decide el servidor
            // (`PaymentMethodAvailability`); aqui solo se mira la forma.
            'payments' => ['required', 'array', 'min:1', 'max:'.SaleService::MAX_PAYMENT_LINES],
            'payments.*.payment_method_id' => [
                'nullable', 'integer', 'distinct',
                Rule::exists('payment_methods', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            // Sin medio configurado se puede decir solo el `kind`: se usa el de fabrica de la caja.
            'payments.*.method' => ['required_without:payments.*.payment_method_id', 'nullable', 'distinct', Rule::in($this->paymentMethods())],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.received_amount' => ['nullable', 'integer', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:60'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('company_id', $companyId))],
            'note' => ['nullable', 'string', 'max:160'],
            // «Factura electronica» en la caja: la venta sale como factura a nombre del cliente.
            'einvoice_requested' => ['nullable', 'boolean'],

            // La caja en la que se esta cobrando. Viaja con la venta porque en el mostrador se
            // puede estar vendiendo en una que abrio otro, y la plata tiene que entrar al
            // cajon correcto: resolverla de nuevo en el servidor podria dar otra.
            'register_session_id' => [
                'nullable', 'integer',
                Rule::exists('register_sessions', 'id')->where(fn ($query) => $query
                    ->where('company_id', $companyId)
                    ->where('status', 'open')),
            ],

            // A quien se le atribuye la venta. Sin esto, es quien abrio la caja.
            'seller_employee_id' => [
                'nullable', 'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query
                    ->where('company_id', $companyId)
                    ->where('status', 'active')),
            ],
        ];
    }

    /**
     * Medios que admite el cobro. El cambio por devolucion solo lo trae `ExchangePosSaleRequest`.
     *
     * @return list<string>
     */
    protected function paymentMethods(): array
    {
        return SalePayment::POS_METHODS;
    }

    /**
     * Datos de la venta con el supervisor que autorizo, si hay una autorizacion vigente.
     *
     * @return array<string, mixed>
     */
    public function saleData(): array
    {
        $data = $this->validated();
        $creditMethods = PaymentMethod::query()->where('kind', PaymentMethod::KIND_CREDIT)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $needsCredit = collect($data['payments'] ?? [])->contains(fn ($payment) => ($payment['method'] ?? null) === SalePayment::METHOD_CREDIT
            || in_array((int) ($payment['payment_method_id'] ?? 0), $creditMethods, true));
        $action = $needsCredit ? 'credit' : 'discount';

        $data['approver'] = AuthorizationController::approverFor($this, $action);

        // Una venta puede necesitar varias autorizaciones: descuento y agregar un articulo a un
        // servicio, por ejemplo. Cada una con quien la dio.
        $data['approvers'] = collect(array_keys(AuthorizationController::ACTIONS))
            ->mapWithKeys(fn (string $name) => [$name => AuthorizationController::approverFor($this, $name)])
            ->filter()
            ->all();

        // `SaleService` lo pasa tal cual a `FiscalDocumentService::forSale`; con el modulo apagado no
        // hace nada.
        $data['einvoice'] = ['requested' => $this->boolean('einvoice_requested')];
        unset($data['einvoice_requested']);

        return $data;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            foreach ((array) $this->input('items', []) as $index => $item) {
                $product = ! empty($item['product_id']);
                $service = ! empty($item['service_id']);

                if ($product === $service) {
                    $validator->errors()->add("items.{$index}", 'Cada linea del tiquete es un articulo o un servicio.');
                }

                if ($product && isset($item['components'])) {
                    $validator->errors()->add("items.{$index}", 'Solo un servicio lleva articulos adentro.');
                }
            }

            $this->checkInvoiceBuyer($validator);
        });
    }

    /**
     * Pedir factura en la caja exige un cliente que se pueda facturar. Con el modulo sin emitir la
     * marca no significa nada y no se revisa: la caja ni siquiera pinta el interruptor.
     */
    protected function checkInvoiceBuyer(Validator $validator): void
    {
        $companyId = TenantContext::activeCompanyId();

        if (! $this->boolean('einvoice_requested') || ! $companyId || ! app(FiscalActivation::class)->emits($companyId)) {
            return;
        }

        $customer = $this->filled('customer_id')
            ? Customer::query()->where('company_id', $companyId)->find($this->integer('customer_id'))
            : null;

        if (! $customer || $customer->isGenericConsumer()) {
            $validator->errors()->add('customer_id', 'Para la factura electrónica elige el cliente.');

            return;
        }

        $missing = app(FiscalBuyerRules::class)->missing($customer);

        if ($missing !== []) {
            $validator->errors()->add('customer_id', 'Al cliente le falta para la factura: '.implode(', ', $missing).'.');
        }
    }

    public function messages(): array
    {
        return [
            'items.required' => 'El tiquete no tiene articulos.',
            'items.*.quantity.gt' => 'Las cantidades deben ser mayores que cero.',
            'payments.required' => 'Falta registrar el cobro.',
            'payments.max' => 'Un cobro admite como maximo '.SaleService::MAX_PAYMENT_LINES.' pagos.',
            'payments.*.payment_method_id.distinct' => 'Hay dos pagos con el mismo medio.',
            'payments.*.payment_method_id.exists' => 'Ese medio de pago no existe.',
            'payments.*.method.in' => 'Medio de pago no reconocido.',
            'payments.*.method.distinct' => 'Hay dos pagos con el mismo medio.',
            'payments.*.amount.min' => 'Un pago en cero no se registra: quitalo del cobro.',
            'register_session_id.exists' => 'Esa caja ya no esta abierta. Recarga el punto de venta.',
            'seller_employee_id.exists' => 'Ese vendedor no existe o ya no esta activo.',
        ];
    }
}
