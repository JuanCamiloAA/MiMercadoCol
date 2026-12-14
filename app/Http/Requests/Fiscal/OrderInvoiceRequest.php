<?php

namespace App\Http\Requests\Fiscal;

use App\Services\Fiscal\FiscalActivation;
use App\Services\Fiscal\FiscalBuyerRules;
use App\Support\StorefrontContext;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * La factura electronica de un pedido: la casilla «Necesito factura electrónica» y los datos del
 * adquirente (`invoice.*`). La comparten el checkout de la tienda y el pedido de mostrador del
 * panel; el resto del formulario lo sigue validando cada controlador.
 *
 * Con la empresa sin emitir (modulo apagado o en preparacion) la casilla no significa nada: no se
 * valida ni se guarda, y el pedido sale a consumidor final como siempre.
 */
class OrderInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Cada ruta ya pide su sesion (`customer.auth`) o su permiso (`orders.index.create`).
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! is_array($this->input('invoice'))) {
            return;
        }

        $invoice = $this->input('invoice');
        $invoice['document_number'] = preg_replace('/[\s.]/', '', (string) ($invoice['document_number'] ?? ''));

        $this->merge(['invoice' => $invoice]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = ['invoice_requested' => ['nullable', 'boolean']];

        if ($this->wantsInvoice()) {
            $rules['invoice'] = ['required', 'array'];
            $rules += FiscalBuyerRules::rules(true, 'invoice.');
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'invoice.required' => 'Escribe los datos de facturación.',
            ...FiscalBuyerRules::messages('invoice.'),
        ];
    }

    /** La casilla marcada, con la empresa emitiendo de verdad. */
    public function wantsInvoice(): bool
    {
        $companyId = $this->companyId();

        return $this->boolean('invoice_requested') && $companyId !== null && app(FiscalActivation::class)->emits($companyId);
    }

    /**
     * La foto para `orders.invoice_data`, o null si el pedido sale a consumidor final.
     *
     * @return array<string, mixed>|null
     */
    public function invoiceData(): ?array
    {
        return $this->wantsInvoice() ? FiscalBuyerRules::normalize((array) $this->validated('invoice', [])) : null;
    }

    /**
     * La tienda vende a nombre de la empresa de la sede elegida; el panel, de la empresa activa.
     * En la tienda no se pregunta por el usuario del panel: el mismo navegador puede tener las dos
     * sesiones abiertas.
     */
    protected function companyId(): ?int
    {
        if ($this->routeIs('storefront.*')) {
            return StorefrontContext::store()?->company_id;
        }

        return TenantContext::activeCompanyId();
    }
}
