<?php

namespace App\Services\Membership;

use App\Models\BillingCycle;
use App\Models\Company;
use App\Models\CompanyMembershipEvent;
use App\Models\MembershipCharge;
use App\Models\MembershipCreditNote;
use App\Models\MembershipInvoice;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\Fiscal\FiscalDocumentService;
use App\Services\NumberSequenceService;
use App\Services\PlatformSettingsService;
use App\Support\Money;
use App\Support\PlatformIssuer;
use App\Support\Uploads;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Las facturas de membresia y su saldo. Es lo unico que mueve `paid_total`, `credited_total` y
 * `refunded_total`, y el estado sale de esas tres (`MembershipInvoice::deriveStatus`).
 *
 * Cada cobro tiene su factura: la renovacion programada y «Generar cobro» la crean por pagar; un
 * pago que llega sin factura la crea ya pagada. La factura electronica sale al crearla, o al
 * pagarla si cuando se creo la plataforma todavia no emitia. Una empresa tiene a lo sumo una
 * factura con saldo: los pagos siguientes la saldan a ella.
 */
class MembershipInvoiceService
{
    public function __construct(
        protected PlatformSettingsService $platform,
        protected NumberSequenceService $numbers,
        protected CompanyBillingData $billing,
        protected FiscalDocumentService $documents,
        protected MembershipService $membership,
    ) {}

    public function vatRate(): float
    {
        return max(0.0, (float) $this->platform->get('membership.vat_rate'));
    }

    /**
     * Base e IVA de un total que ya lo incluye, con la misma cuenta del documento electronico.
     *
     * @return array{subtotal: int, tax_total: int}
     */
    public function split(int $total, ?float $rate = null): array
    {
        $rate ??= $this->vatRate();
        $base = Money::baseFromGross($total, $rate);

        return ['subtotal' => $base, 'tax_total' => $total - $base];
    }

    /** La factura con saldo a cargo de la empresa, si tiene. */
    public function openInvoice(Company $company): ?MembershipInvoice
    {
        return MembershipInvoice::query()
            ->where('company_id', $company->id)
            ->whereIn('status', MembershipInvoice::OPEN_STATUSES)
            ->latest('id')
            ->first();
    }

    /**
     * Crea la factura. Con `$issue`, sale de una vez la factura electronica (a credito si nadie la
     * ha pagado); sin, la emite quien la pague (`applyCharge`).
     *
     * @param  array{plan: ?MembershipPlan, cycle: ?BillingCycle, total: int, list_price?: ?int, price_reason?: ?string, starts?: ?CarbonInterface, ends?: ?CarbonInterface, source: string, due_at?: ?CarbonInterface, concept?: ?string}  $data
     */
    public function create(Company $company, array $data, ?User $user, bool $issue = true): MembershipInvoice
    {
        $total = (int) $data['total'];

        if ($total <= 0) {
            throw ValidationException::withMessages(['amount' => 'El valor de la factura tiene que ser mayor que cero.']);
        }

        return DB::transaction(function () use ($company, $data, $user, $issue, $total) {
            $rate = $this->vatRate();
            $plan = $data['plan'] ?? null;
            $cycle = $data['cycle'] ?? null;

            $invoice = MembershipInvoice::query()->create([
                'company_id' => $company->id,
                'number' => $this->nextNumber('membership_invoice', MembershipInvoice::NUMBER_PREFIX),
                'source' => $data['source'],
                'membership_plan_id' => $plan?->id,
                'billing_cycle_id' => $cycle?->id,
                'concept' => mb_substr((string) ($data['concept'] ?? self::concept($plan, $cycle)), 0, 160),
                'period_starts_at' => $data['starts'] ?? null,
                'period_ends_at' => $data['ends'] ?? null,
                'currency' => 'COP',
                'list_price' => $data['list_price'] ?? null,
                'price_reason' => isset($data['price_reason']) && trim((string) $data['price_reason']) !== '' ? mb_substr(trim((string) $data['price_reason']), 0, 255) : null,
                'tax_rate' => $rate,
                ...$this->split($total, $rate),
                'total' => $total,
                'status' => MembershipInvoice::STATUS_PENDING,
                'issued_at' => now(),
                'due_at' => $data['due_at'] ?? null,
                'buyer' => $this->billing->snapshot($company),
                'created_by_user_id' => $user?->id,
            ]);

            $this->membership->record($company, CompanyMembershipEvent::INVOICED, [
                'invoice' => $invoice->number,
                'amount' => $total,
                'source' => $invoice->source,
            ], $user);

            if ($issue) {
                $this->documents->forMembershipInvoice($invoice, $user?->id);
            }

            return $invoice;
        });
    }

    /**
     * La factura de la renovacion programada, antes de intentar el cobro: si la tarjeta falla, la
     * factura queda por pagar y el pago siguiente la salda. Si ya hay una con saldo, es esa.
     */
    public function forRenewal(Company $company): ?MembershipInvoice
    {
        $open = $this->openInvoice($company);

        if ($open) {
            return $open;
        }

        try {
            $quote = app(MembershipBillingService::class)->quote($company);
        } catch (ValidationException) {
            return null;
        }

        if ($quote['amount'] <= 0) {
            return null;
        }

        return $this->create($company, [
            'plan' => $quote['plan'],
            'cycle' => $quote['cycle'],
            'total' => $quote['amount'],
            'list_price' => $quote['amount'],
            'starts' => $quote['starts'],
            'ends' => $quote['ends'],
            'source' => MembershipInvoice::SOURCE_RENEWAL,
            // Se paga antes de que arranque el periodo; despues corre la gracia.
            'due_at' => $quote['starts']->isFuture() ? $quote['starts'] : now(),
            'concept' => $quote['concept'],
        ], null);
    }

    /**
     * «Generar cobro»: la factura por pagar que el super usuario le genera a una empresa. Si el
     * valor no es el precio del plan, el motivo es obligatorio.
     */
    public function charge(Company $company, MembershipPlan $plan, BillingCycle $cycle, int $amount, ?string $reason, ?CarbonInterface $dueAt, User $user): MembershipInvoice
    {
        return DB::transaction(function () use ($company, $plan, $cycle, $amount, $reason, $dueAt, $user) {
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $this->assertNoOpenInvoice($company);

            [$listPrice, $starts, $ends] = $this->pricing($company, $plan, $cycle, $amount, $reason);

            return $this->create($company, [
                'plan' => $plan,
                'cycle' => $cycle,
                'total' => $amount,
                'list_price' => $listPrice,
                'price_reason' => $reason,
                'starts' => $starts,
                'ends' => $ends,
                'source' => MembershipInvoice::SOURCE_PLATFORM,
                'due_at' => $dueAt ?? now()->addDays(max(0, (int) $this->platform->get('membership.grace_days'))),
            ], $user);
        });
    }

    /**
     * El precio del plan para esa empresa y el periodo que cubriria. Si el valor es otro, sin
     * motivo no pasa.
     *
     * @return array{0: int, 1: CarbonInterface, 2: CarbonInterface}
     */
    public function pricing(Company $company, MembershipPlan $plan, BillingCycle $cycle, int $amount, ?string $reason): array
    {
        $listPrice = MembershipPricing::priceFor($plan, $cycle, $company);

        if ($amount !== $listPrice && trim((string) $reason) === '') {
            throw ValidationException::withMessages([
                'price_reason' => 'El valor es distinto del precio del plan ('.Money::format($listPrice).'): escribe el motivo.',
            ]);
        }

        $starts = $this->membership->nextPeriod($company)['starts'];
        $ends = $starts->copy()->addMonthsNoOverflow(max(1, (int) $cycle->months));

        return [$listPrice, $starts, $ends];
    }

    public function assertNoOpenInvoice(Company $company): void
    {
        $open = $this->openInvoice($company);

        if ($open) {
            throw ValidationException::withMessages([
                'invoice_id' => "La empresa tiene la factura {$open->number} por pagar (".Money::format($open->balance()).'). Abónale a esa o hazle una nota crédito antes de generar otra.',
            ]);
        }
    }

    /**
     * Abona un pago aprobado. Lo llama `MembershipService::approveCharge` dentro de su transaccion,
     * con el cobro y la empresa bloqueados. Un pago sin factura, o cuya factura ya quedo saldada
     * por otro lado (pagaron por la pasarela y a mano a la vez), estrena factura: paga el periodo
     * siguiente, como siempre.
     */
    public function applyCharge(MembershipCharge $charge, Company $company, ?string $source = null): MembershipInvoice
    {
        $invoice = $charge->membership_invoice_id
            ? MembershipInvoice::query()->lockForUpdate()->find($charge->membership_invoice_id)
            : null;

        if ($invoice && $invoice->balance() <= 0) {
            $invoice = null;
        }

        if (! $invoice) {
            $charge->loadMissing(['plan', 'cycle', 'createdBy']);
            $invoice = $this->create($company, [
                'plan' => $charge->plan,
                'cycle' => $charge->cycle,
                'total' => (int) $charge->amount,
                'list_price' => $charge->plan && $charge->cycle ? MembershipPricing::priceFor($charge->plan, $charge->cycle, $company) : null,
                'starts' => $charge->period_starts_at,
                'ends' => $charge->period_ends_at,
                'source' => $source ?? ($charge->method === MembershipCharge::METHOD_MANUAL ? MembershipInvoice::SOURCE_PLATFORM : MembershipInvoice::SOURCE_PAYMENT),
                'concept' => self::concept($charge->plan, $charge->cycle),
            ], $charge->createdBy, issue: false);

            $invoice = MembershipInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $charge->forceFill(['membership_invoice_id' => $invoice->id])->save();
        }

        $invoice->paid_total = (int) $invoice->paid_total + (int) $charge->amount;
        $invoice->status = $invoice->deriveStatus();

        if ($invoice->balance() <= 0 && $invoice->paid_at === null) {
            $invoice->paid_at = $charge->paid_at ?? now();
        }

        $invoice->save();

        // La que no tenia documento (nacio con este pago, o cuando la plataforma no emitia) lo saca ahora.
        if (! $this->documents->membershipInvoiceDocument($invoice)) {
            $invoice->load('charges');
            $this->documents->forMembershipInvoice($invoice, $charge->created_by_user_id);
        }

        return $invoice;
    }

    /**
     * Cuanto valdria la nota en cada modo, para que el super usuario elija. «Dias sin usar» cuenta
     * desde mañana hasta el fin del periodo (hoy ya se uso); un periodo que no ha empezado esta
     * completo sin usar.
     *
     * @return array{balance: int, paid: int, creditable: int, prorated: array{amount: int, unused_days: int, period_days: int}|null, full: array{amount: int}}
     */
    public function creditOptions(MembershipInvoice $invoice, ?CarbonInterface $on = null): array
    {
        $creditable = max(0, (int) $invoice->total - (int) $invoice->credited_total);
        $prorated = null;

        if ($invoice->period_starts_at && $invoice->period_ends_at) {
            $tz = 'America/Bogota';
            $start = $invoice->period_starts_at->copy()->setTimezone($tz)->startOfDay();
            $end = $invoice->period_ends_at->copy()->setTimezone($tz)->startOfDay();
            $today = ($on ? Carbon::parse($on) : now())->copy()->setTimezone($tz)->startOfDay();
            $periodDays = max(1, (int) round($start->diffInDays($end, true)));

            $unused = match (true) {
                $today->lt($start) => $periodDays,
                $today->gte($end) => 0,
                default => max(0, (int) round($today->diffInDays($end, true)) - 1),
            };

            $prorated = [
                'amount' => min($creditable, (int) round((int) $invoice->total * $unused / $periodDays)),
                'unused_days' => $unused,
                'period_days' => $periodDays,
            ];
        }

        return [
            'balance' => max(0, $invoice->balance()),
            'paid' => (int) $invoice->paid_total - (int) $invoice->refunded_total,
            'creditable' => $creditable,
            'prorated' => $prorated,
            'full' => ['amount' => $creditable],
        ];
    }

    /**
     * La nota credito (casi siempre, el retiro de la empresa). Primero salda lo que faltaba por
     * pagar; lo que pase de ahi ya estaba pagado y queda por devolver. Con `$cancelMembership`, la
     * empresa deja el plan: ya si la nota cubre el periodo en curso, o al terminar el que pago si la
     * factura es del siguiente.
     */
    public function credit(MembershipInvoice $invoice, string $mode, ?int $customAmount, string $reason, bool $cancelMembership, User $user): MembershipCreditNote
    {
        if (! in_array($mode, MembershipCreditNote::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Elige cómo se calcula la nota.']);
        }

        return DB::transaction(function () use ($invoice, $mode, $customAmount, $reason, $cancelMembership, $user) {
            /** @var MembershipInvoice $locked */
            $locked = MembershipInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            /** @var Company $company */
            $company = Company::query()->lockForUpdate()->findOrFail($locked->company_id);
            $options = $this->creditOptions($locked);

            if ($mode === MembershipCreditNote::MODE_PRORATED && $options['prorated'] === null) {
                throw ValidationException::withMessages(['mode' => 'Esta factura no tiene periodo: elige periodo completo o un valor a criterio.']);
            }

            $amount = match ($mode) {
                MembershipCreditNote::MODE_PRORATED => $options['prorated']['amount'],
                MembershipCreditNote::MODE_FULL => $options['full']['amount'],
                default => (int) $customAmount,
            };

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => $mode === MembershipCreditNote::MODE_PRORATED
                    ? 'No quedan días sin usar en este periodo: la nota daría cero.'
                    : 'La nota tiene que ser mayor que cero.']);
            }

            if ($amount > $options['creditable']) {
                throw ValidationException::withMessages(['amount' => 'La nota no puede pasar de lo que queda por acreditar de la factura ('.Money::format($options['creditable']).').']);
            }

            $applied = min($amount, $options['balance']);

            $note = MembershipCreditNote::query()->create([
                'company_id' => $company->id,
                'membership_invoice_id' => $locked->id,
                'number' => $this->nextNumber('membership_credit_note', MembershipCreditNote::NUMBER_PREFIX),
                'mode' => $mode,
                'reason' => mb_substr(trim($reason), 0, 255),
                'unused_days' => $mode === MembershipCreditNote::MODE_PRORATED ? $options['prorated']['unused_days'] : null,
                'period_days' => $mode === MembershipCreditNote::MODE_PRORATED ? $options['prorated']['period_days'] : null,
                ...$this->split($amount, (float) $locked->tax_rate),
                'amount' => $amount,
                'applied_to_balance' => $applied,
                'refund_amount' => $amount - $applied,
                'cancels_membership' => $cancelMembership,
                'issued_at' => now(),
                'created_by_user_id' => $user->id,
            ]);

            $locked->credited_total = (int) $locked->credited_total + $amount;
            $locked->status = $locked->deriveStatus();
            $locked->save();

            $this->membership->record($company, CompanyMembershipEvent::CREDIT_NOTE, [
                'note' => $note->number,
                'invoice' => $locked->number,
                'mode' => $mode,
                'amount' => $amount,
                'refund' => $note->refund_amount,
                'reason' => $note->reason,
            ], $user);

            if ($cancelMembership) {
                // El retiro corre desde donde empieza lo que se acredito: hoy, o el inicio de un periodo que no ha empezado.
                $from = $locked->period_starts_at && $locked->period_starts_at->isFuture() ? $locked->period_starts_at : now();
                $this->membership->withdraw($company, $from, $note->reason, $user, ['note' => $note->number]);
            }

            $this->documents->forMembershipCreditNote($note, $user->id);

            return $note;
        });
    }

    /**
     * La devolucion de lo que una nota dejo por devolver: la plata ya salio por fuera (transferencia,
     * consignacion) y aqui queda la constancia. Se registra completa.
     *
     * @param  array{means: string, reference?: ?string, refunded_on: string, note?: ?string}  $data
     */
    public function refund(MembershipCreditNote $note, array $data, ?UploadedFile $receipt, User $user): MembershipCreditNote
    {
        $path = $receipt ? Uploads::privateDisk()->putFile('membership/refunds/'.$note->company_id, $receipt) : null;

        try {
            return DB::transaction(function () use ($note, $data, $path, $user) {
                /** @var MembershipCreditNote $locked */
                $locked = MembershipCreditNote::query()->lockForUpdate()->findOrFail($note->id);
                $pending = $locked->refundPending();

                if ($pending <= 0) {
                    throw ValidationException::withMessages(['means' => 'Esta nota no tiene plata por devolver.']);
                }

                /** @var MembershipInvoice $invoice */
                $invoice = MembershipInvoice::query()->lockForUpdate()->findOrFail($locked->membership_invoice_id);

                $locked->forceFill([
                    'refunded_amount' => (int) $locked->refunded_amount + $pending,
                    'refund_means' => $data['means'],
                    'refund_reference' => isset($data['reference']) && trim((string) $data['reference']) !== '' ? mb_substr(trim((string) $data['reference']), 0, 80) : null,
                    'refund_note' => isset($data['note']) && trim((string) $data['note']) !== '' ? mb_substr(trim((string) $data['note']), 0, 255) : null,
                    'refund_receipt_path' => $path ?? $locked->refund_receipt_path,
                    'refunded_at' => self::moment($data['refunded_on']),
                    'refunded_by_user_id' => $user->id,
                ])->save();

                $invoice->refunded_total = (int) $invoice->refunded_total + $pending;
                $invoice->status = $invoice->deriveStatus();
                $invoice->save();

                $this->membership->record($invoice->company()->firstOrFail(), CompanyMembershipEvent::REFUNDED, [
                    'note' => $locked->number,
                    'invoice' => $invoice->number,
                    'amount' => $pending,
                    'means' => $locked->refund_means,
                    'reference' => $locked->refund_reference,
                ], $user);

                return $locked;
            });
        } catch (Throwable $exception) {
            if ($path) {
                Uploads::privateDisk()->delete($path);
            }

            throw $exception;
        }
    }

    /**
     * «Emitir factura electronica»: la factura que nacio cuando la plataforma no emitia.
     */
    public function issueElectronic(MembershipInvoice $invoice, User $user): void
    {
        $issuerId = PlatformIssuer::existingId();

        if ($issuerId === null || ! app(\App\Services\Fiscal\FiscalActivation::class)->emits($issuerId)) {
            throw ValidationException::withMessages(['invoice' => 'La plataforma todavía no emite factura electrónica: actívala en Plataforma › Facturación electrónica.']);
        }

        if ($this->documents->membershipInvoiceDocument($invoice)) {
            throw ValidationException::withMessages(['invoice' => 'Esta factura ya tiene su documento electrónico.']);
        }

        DB::transaction(function () use ($invoice, $user) {
            $invoice->load('charges');
            $this->documents->forMembershipInvoice($invoice, $user->id);

            foreach ($invoice->creditNotes as $note) {
                $this->documents->forMembershipCreditNote($note, $user->id);
            }
        });
    }

    /** «Membresía Pyme · Mensual». */
    public static function concept(?MembershipPlan $plan, ?BillingCycle $cycle): string
    {
        return 'Membresía '.trim(($plan?->name ?? 'plan').($cycle ? ' · '.$cycle->name : ''));
    }

    /**
     * Una fecha que escribio la persona (Bogota): hoy es ahora mismo; otro dia, al mediodia.
     */
    public static function moment(string $date): Carbon
    {
        $day = Carbon::parse($date, 'America/Bogota');

        return $day->isSameDay(now()->setTimezone('America/Bogota'))
            ? now()
            : $day->setTime(12, 0)->setTimezone(config('app.timezone'));
    }

    /** El consecutivo de la plataforma: va en el contador del emisor, que lo bloquea. */
    protected function nextNumber(string $key, string $prefix): string
    {
        return $prefix.str_pad((string) $this->numbers->next(PlatformIssuer::id(), $key), 6, '0', STR_PAD_LEFT);
    }
}
