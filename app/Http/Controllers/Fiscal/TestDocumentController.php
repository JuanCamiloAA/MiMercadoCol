<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\StoreFiscalTestRequest;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Models\Sale;
use App\Services\Fiscal\FiscalDispatcher;
use App\Services\Fiscal\FiscalDocumentService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;

/**
 * Pestaña «Pruebas»: documentos al ambiente de pruebas del proveedor, sin venta de verdad. Se
 * mandan en el acto para que la persona vea la respuesta sin esperar la cola.
 */
class TestDocumentController extends Controller
{
    public function store(StoreFiscalTestRequest $request, FiscalDocumentService $documents, FiscalDispatcher $dispatcher): RedirectResponse
    {
        $companyId = TenantContext::requireCompanyId();
        $account = FiscalProviderAccount::query()->withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($request->validated('account_id'));
        $sale = $request->validated('sale_id')
            ? Sale::query()->withoutGlobalScopes()->where('company_id', $companyId)->find($request->validated('sale_id'))
            : null;
        $corrects = $request->validated('corrects_id')
            ? FiscalDocument::query()->withoutGlobalScopes()->where('company_id', $companyId)->find($request->validated('corrects_id'))
            : null;

        $document = $documents->sendTest($account, (string) $request->validated('document_type'), $sale, $corrects, $request->user());

        // La cola ya pudo haberlo mandado (sync); el despachador no repite lo que ya no esta pendiente.
        if (in_array($document->refresh()->status, FiscalDocument::OPEN_STATUSES, true)) {
            $dispatcher->process($document->id, $request->user()->id);
        }

        $document->refresh();

        return back()->with(match ($document->status) {
            FiscalDocument::STATUS_ACCEPTED => 'success',
            FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_FAILED => 'error',
            default => 'info',
        }, $this->message($document));
    }

    protected function message(FiscalDocument $document): string
    {
        $what = $document->typeLabel().($document->full_number ? ' '.$document->full_number : '');

        return match ($document->status) {
            FiscalDocument::STATUS_ACCEPTED => "Prueba aceptada: {$what}.",
            FiscalDocument::STATUS_REJECTED => "Prueba rechazada: {$what}. ".($document->last_error ?? ''),
            FiscalDocument::STATUS_FAILED => "La prueba falló: {$what}. ".($document->last_error ?? ''),
            default => "La prueba {$what} quedó en proceso: el proveedor responde en un momento.",
        };
    }
}
