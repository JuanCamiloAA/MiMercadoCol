<?php

namespace App\Http\Controllers\Fiscal;

use App\Http\Controllers\Concerns\AuthorizesCompanyRecords;
use App\Http\Controllers\Controller;
use App\Models\FiscalDocument;
use App\Models\FiscalProviderAccount;
use App\Models\Store;
use App\Services\Fiscal\FiscalDispatcher;
use App\Services\Fiscal\FiscalDocumentService;
use App\Services\Fiscal\FiscalPresenter;
use App\Support\TenantContext;
use App\Support\Uploads;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/** La bandeja de documentos electronicos y su detalle. */
class DocumentController extends Controller
{
    use AuthorizesCompanyRecords;

    public const STATUS_FILTERS = [
        'problems' => FiscalDocument::PROBLEM_STATUSES,
        'open' => FiscalDocument::OPEN_STATUSES,
        'accepted' => [FiscalDocument::STATUS_ACCEPTED],
    ];

    public function __construct(
        protected FiscalPresenter $presenter,
        protected FiscalDocumentService $documents,
        protected FiscalDispatcher $dispatcher,
    ) {}

    public function index(Request $request): Response
    {
        $companyId = TenantContext::requireCompanyId();

        $filters = [
            'status' => array_key_exists((string) $request->query('status'), self::STATUS_FILTERS) ? (string) $request->query('status') : '',
            'type' => in_array($request->query('type'), FiscalDocument::TYPES, true) ? (string) $request->query('type') : '',
            'environment' => $request->query('environment') === FiscalProviderAccount::ENV_TESTING
                ? FiscalProviderAccount::ENV_TESTING
                : FiscalProviderAccount::ENV_PRODUCTION,
            'store' => ctype_digit((string) $request->query('store')) ? (string) $request->query('store') : '',
            'from' => $this->date($request->query('from'))?->toDateString() ?? '',
            'to' => $this->date($request->query('to'))?->toDateString() ?? '',
            'search' => trim((string) $request->query('search')),
        ];

        $base = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('environment', $filters['environment'])
            ->when($filters['type'], fn (Builder $query, string $type) => $query->where('document_type', $type))
            ->when($filters['store'], fn (Builder $query, string $store) => $query->where('store_id', (int) $store))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['search'], fn (Builder $query, string $search) => $query->where(function (Builder $inner) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $inner->where('full_number', 'like', $like)
                    ->orWhere('cufe', 'like', $like)
                    ->orWhere('buyer->name', 'like', $like)
                    ->orWhere('buyer->id_number', 'like', $like)
                    ->orWhereHas('sale', fn (Builder $sale) => $sale->withoutGlobalScopes()->where('number', 'like', $like))
                    ->orWhereHas('membershipInvoice', fn (Builder $invoice) => $invoice->where('number', 'like', $like));
            }));

        $documents = (clone $base)
            ->when($filters['status'], fn (Builder $query, string $status) => $query->whereIn('status', self::STATUS_FILTERS[$status]))
            ->with(['sale:id,number', 'store:id,name', 'membershipInvoice:id,number'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (FiscalDocument $document) => $this->presenter->row($document));

        return Inertia::render('EInvoicing/Documents', [
            'documents' => $documents,
            'filters' => $filters,
            'today' => $this->today($companyId, $filters['environment']),
            'options' => [
                // El emisor de la plataforma solo emite facturas y notas credito de membresia.
                'types' => collect(TenantContext::company()?->is_platform_issuer ? [FiscalDocument::TYPE_INVOICE, FiscalDocument::TYPE_CREDIT_NOTE] : FiscalDocument::TYPES)
                    ->map(fn (string $type) => ['value' => $type, 'label' => FiscalDocument::TYPE_LABELS[$type]])->values(),
                'statuses' => [
                    ['value' => 'problems', 'label' => 'Con problemas'],
                    ['value' => 'open', 'label' => 'En proceso'],
                    ['value' => 'accepted', 'label' => 'Aceptados'],
                ],
                'environments' => collect(FiscalProviderAccount::ENVIRONMENT_LABELS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
                'stores' => Store::query()->withoutGlobalScopes()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Store $store) => ['value' => (string) $store->id, 'label' => $store->name])->values(),
            ],
        ]);
    }

    public function show(FiscalDocument $document): Response
    {
        $this->authorizeCompany($document);

        $preview = null;

        if (in_array($document->status, FiscalDocument::PROBLEM_STATUSES, true)) {
            try {
                $preview = $this->documents->rebuildPreview($document);
            } catch (Throwable) {
                $preview = null;
            }
        }

        return Inertia::render('EInvoicing/DocumentShow', [
            'document' => $this->presenter->detail($document),
            'rebuild' => $preview,
        ]);
    }

    /** «Enviar ahora»: el mismo trabajo de la cola, dentro de la peticion. */
    public function send(Request $request, FiscalDocument $document): RedirectResponse
    {
        $this->authorizeCompany($document);
        $document = $this->documents->sendNow($document, $request->user());

        return back()->with($this->tone($document), $this->outcome($document));
    }

    public function retry(Request $request, FiscalDocument $document): RedirectResponse
    {
        $this->authorizeCompany($document);
        $this->documents->retry($document, $request->user());

        return back()->with('success', 'El documento volvió a la cola: sale en un momento.');
    }

    /** «Corregir y reenviar»: rehace la foto desde los maestros de hoy, con el mismo numero. */
    public function rebuild(Request $request, FiscalDocument $document): RedirectResponse
    {
        $this->authorizeCompany($document);
        $document = $this->documents->rebuild($document, $request->user());

        if ($document->status === FiscalDocument::STATUS_REJECTED) {
            return back()->with('error', 'Todavía falta algo: '.$document->last_error);
        }

        return back()->with('success', 'Quedó corregido y en la cola con el mismo número.');
    }

    public function resend(Request $request, FiscalDocument $document): RedirectResponse
    {
        $this->authorizeCompany($document);

        if (! $document->isAccepted()) {
            return back()->with('error', 'Solo se envía por correo un documento aceptado.');
        }

        $sent = $this->dispatcher->emailBuyer($document, $request->user()->id, true);

        return back()->with($sent ? 'success' : 'error', $sent
            ? 'El documento salió al correo del adquirente.'
            : 'No se pudo enviar: revisa el correo del adquirente o intenta de nuevo.');
    }

    /** El PDF o el XML. Si todavia no esta guardado, se le pide al proveedor en el acto. */
    public function download(FiscalDocument $document, string $format): SymfonyResponse
    {
        $this->authorizeCompany($document);
        abort_unless($document->isAccepted(), 404);

        $column = $format === 'xml' ? 'xml_path' : 'pdf_path';

        if (! $document->{$column}) {
            $this->dispatcher->storeFiles($document);
            $document->refresh();
        }

        $path = $document->{$column};
        abort_if(! $path || ! Uploads::privateDisk()->exists($path), 404);

        $name = ($document->full_number ?: $document->uuid).'.'.$format;

        return Uploads::privateDisk()->download($path, $name, [
            'Content-Type' => $format === 'xml' ? 'application/xml' : 'application/pdf',
        ]);
    }

    /**
     * Los tres contadores del dia.
     *
     * @return array{accepted: int, open: int, problems: int}
     */
    protected function today(int $companyId, string $environment): array
    {
        $counts = FiscalDocument::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('environment', $environment)
            ->where('created_at', '>=', Carbon::today())
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sum = fn (array $statuses) => (int) collect($statuses)->sum(fn (string $status) => (int) ($counts[$status] ?? 0));

        return [
            'accepted' => $sum([FiscalDocument::STATUS_ACCEPTED]),
            'open' => $sum(FiscalDocument::OPEN_STATUSES),
            'problems' => $sum(FiscalDocument::PROBLEM_STATUSES),
        ];
    }

    protected function tone(FiscalDocument $document): string
    {
        return match ($document->status) {
            FiscalDocument::STATUS_ACCEPTED => 'success',
            FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_FAILED => 'error',
            default => 'info',
        };
    }

    protected function outcome(FiscalDocument $document): string
    {
        return match ($document->status) {
            FiscalDocument::STATUS_ACCEPTED => 'Aceptado por la DIAN.',
            FiscalDocument::STATUS_REJECTED => 'Rechazado: '.($document->last_error ?? 'revisa los mensajes del proveedor.'),
            FiscalDocument::STATUS_FAILED => 'No se pudo enviar: '.($document->last_error ?? 'revisa la bitácora.'),
            FiscalDocument::STATUS_PENDING => $document->last_error ? 'Sigue en espera: '.$document->last_error : 'Sigue en espera: se reintenta solo.',
            default => 'Quedó en proceso: el proveedor responde en un momento.',
        };
    }

    protected function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
