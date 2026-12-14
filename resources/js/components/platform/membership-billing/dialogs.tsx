import { useForm } from '@inertiajs/react';
import { WarningCircleIcon } from '@phosphor-icons/react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/Button';
import { Checkbox, Field, Input, Select, Textarea } from '@/components/ui/Field';
import { Modal } from '@/components/ui/Modal';
import { cn } from '@/lib/cn';
import { money } from '@/lib/format';
import type { BillingOptions, CompanyContext, CreditOptions, NoteRow } from './types';
import { digits, todayInBogota } from './types';

type Errors = Partial<Record<string, string>>;

function Notice({ tone = 'warn', children }: { tone?: 'warn' | 'danger' | 'info'; children: ReactNode }) {
    const colors = {
        warn: 'border-[var(--warn)]/40 bg-[var(--warn-soft)] text-[var(--warn)]',
        danger: 'border-[var(--danger)]/40 bg-[var(--danger-soft)] text-[var(--danger)]',
        info: 'border-[var(--line)] bg-[var(--surface-2)] text-[var(--muted)]',
    };

    return (
        <div className={cn('flex items-start gap-2 rounded-control border px-3 py-2 text-[0.8125rem]', colors[tone])}>
            <WarningCircleIcon size={16} weight="fill" className="mt-0.5 shrink-0" />
            <div>{children}</div>
        </div>
    );
}

function FileField({ label, hint, error, onChange }: { label: string; hint: string; error?: string; onChange: (file: File | null) => void }) {
    return (
        <Field label={label} hint={error ? undefined : hint} error={error}>
            <input
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.webp"
                onChange={(event) => onChange(event.target.files?.[0] ?? null)}
                className="block w-full text-[0.8125rem] file:mr-3 file:rounded-control file:border-0 file:bg-[var(--surface-2)] file:px-3 file:py-2 file:text-[0.8125rem] file:font-medium"
            />
        </Field>
    );
}

/** El aviso de datos de facturación incompletos: la factura sale igual, la electrónica no. */
function BillingMissing({ context }: { context: CompanyContext }) {
    if (context.billing_missing.length === 0) {
        return null;
    }

    return (
        <Notice>
            A {context.company.name} le faltan datos de facturación ({context.billing_missing.join(', ')}).
            {context.platform_emits
                ? ' La factura se genera, pero la electrónica queda rechazada hasta completarlos en «Cobros y facturas».'
                : ' Complétalos en «Cobros y facturas» antes de que la plataforma empiece a emitir.'}
        </Notice>
    );
}

/**
 * Plan, ciclo y valor de una factura nueva. El valor llega puesto con el precio de la empresa
 * (`MembershipPricing`, con su precio especial); cambiarlo pide el motivo.
 */
function PlanAmountFields({
    context,
    data,
    setData,
    errors,
}: {
    context: CompanyContext;
    data: { plan_id: string; cycle_id: string; amount: string; price_reason: string };
    setData: (patch: Partial<{ plan_id: string; cycle_id: string; amount: string; price_reason: string }>) => void;
    errors: Errors;
}) {
    const price = context.prices[`${data.plan_id}:${data.cycle_id}`];
    const differs = price !== undefined && data.amount !== '' && Number(data.amount) !== price;

    const choose = (patch: { plan_id?: string; cycle_id?: string }) => {
        const plan = patch.plan_id ?? data.plan_id;
        const cycle = patch.cycle_id ?? data.cycle_id;
        const next = context.prices[`${plan}:${cycle}`];

        setData({ ...patch, amount: next !== undefined ? String(next) : '' });
    };

    return (
        <>
            <div className="grid gap-3 sm:grid-cols-2">
                <Select label="Plan" required options={context.plans} placeholder="Elige" value={data.plan_id} onChange={(event) => choose({ plan_id: event.target.value })} error={errors.plan_id} />
                <Select label="Ciclo" required options={context.cycles} placeholder="Elige" value={data.cycle_id} onChange={(event) => choose({ cycle_id: event.target.value })} error={errors.cycle_id} />
            </div>
            <Input
                label="Valor (IVA incluido)"
                required
                inputMode="numeric"
                prefix="$"
                value={data.amount}
                onChange={(event) => setData({ amount: digits(event.target.value) })}
                error={errors.amount}
                hint={price !== undefined ? `Precio de la empresa: ${money(price)}.` : undefined}
            />
            {differs && (
                <Textarea
                    label="Motivo del valor distinto"
                    required
                    maxLength={255}
                    className="min-h-[3.5rem]"
                    value={data.price_reason}
                    onChange={(event) => setData({ price_reason: event.target.value })}
                    error={errors.price_reason}
                    hint="Queda en la factura y en la bitácora de la empresa."
                />
            )}
        </>
    );
}

/**
 * «Generar cobro»: una factura por pagar, sin plata todavía. Al pagarse completa renueva la
 * membresía. Una empresa tiene a lo sumo una factura abierta.
 */
export function ChargeDialog({ context, options, onClose }: { context: CompanyContext; options: BillingOptions; onClose: () => void }) {
    const form = useForm({
        company_id: String(context.company.id),
        plan_id: context.default_plan_id,
        cycle_id: context.default_cycle_id,
        amount: context.prices[`${context.default_plan_id}:${context.default_cycle_id}`] !== undefined ? String(context.prices[`${context.default_plan_id}:${context.default_cycle_id}`]) : '',
        price_reason: '',
        due_on: '',
    });
    const errors = form.errors as Errors;
    const blocked = context.open_invoice !== null;

    const submit = (event?: FormEvent) => {
        event?.preventDefault();
        form.post(route('platform.membership_billing.store'), { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={`Generar cobro a ${context.company.name}`}
            description={`Crea la factura del próximo periodo, por pagar. El valor incluye IVA del ${options.vat_rate} %.`}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button onClick={() => submit()} loading={form.processing} disabled={blocked}>
                        Generar factura
                    </Button>
                </>
            }
        >
            <form onSubmit={submit} className="flex flex-col gap-3">
                {blocked && context.open_invoice && (
                    <Notice tone="danger">
                        Ya tiene la factura {context.open_invoice.number} por pagar ({money(context.open_invoice.balance)}). Registra su pago o haz la nota crédito antes de
                        generar otra.
                    </Notice>
                )}
                {errors.invoice_id && <Notice tone="danger">{errors.invoice_id}</Notice>}
                <BillingMissing context={context} />
                <PlanAmountFields context={context} data={form.data} setData={(patch) => form.setData((current) => ({ ...current, ...patch }))} errors={errors} />
                <Input
                    label="Vence"
                    type="date"
                    min={todayInBogota()}
                    value={form.data.due_on}
                    onChange={(event) => form.setData('due_on', event.target.value)}
                    error={errors.due_on}
                    hint="Vacío: vence cuando empieza el periodo."
                />
            </form>
        </Modal>
    );
}

/**
 * «Registrar pago»: plata que llegó por fuera de la pasarela. Si la empresa tiene una factura por
 * pagar, el pago la abona (o la salda); si no, nace la factura del próximo periodo ya pagada.
 */
export function PaymentDialog({ context, options, onClose }: { context: CompanyContext; options: BillingOptions; onClose: () => void }) {
    const open = context.open_invoice;
    const defaultMeans = options.means.find((option) => option.value === '47') ?? options.means[0];
    const form = useForm<{
        company_id: string;
        invoice_id: string;
        plan_id: string;
        cycle_id: string;
        amount: string;
        price_reason: string;
        means: string;
        reference: string;
        paid_on: string;
        note: string;
        receipt: File | null;
    }>({
        company_id: String(context.company.id),
        invoice_id: open ? String(open.id) : '',
        plan_id: context.default_plan_id,
        cycle_id: context.default_cycle_id,
        amount: open
            ? String(open.balance)
            : context.prices[`${context.default_plan_id}:${context.default_cycle_id}`] !== undefined
              ? String(context.prices[`${context.default_plan_id}:${context.default_cycle_id}`])
              : '',
        price_reason: '',
        means: defaultMeans?.value ?? '',
        reference: '',
        paid_on: todayInBogota(),
        note: '',
        receipt: null,
    });
    const errors = form.errors as Errors;
    const partial = open !== null && form.data.amount !== '' && Number(form.data.amount) < open.balance;

    const submit = (event?: FormEvent) => {
        event?.preventDefault();
        form.post(route('platform.membership_billing.payments.store'), { forceFormData: true, preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={`Registrar pago de ${context.company.name}`}
            description={
                open
                    ? `Abona a la factura ${open.number}. Cuando quede pagada, la membresía se renueva.`
                    : 'No tiene facturas por pagar: el pago genera la factura del próximo periodo, ya pagada, y renueva la membresía.'
            }
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button onClick={() => submit()} loading={form.processing}>
                        Registrar pago
                    </Button>
                </>
            }
        >
            <form onSubmit={submit} className="flex flex-col gap-3">
                {errors.invoice_id && <Notice tone="danger">{errors.invoice_id}</Notice>}
                {!open && <BillingMissing context={context} />}
                {open ? (
                    <Input
                        label="Valor recibido"
                        required
                        inputMode="numeric"
                        prefix="$"
                        value={form.data.amount}
                        onChange={(event) => form.setData('amount', digits(event.target.value))}
                        error={errors.amount}
                        hint={partial ? `Abono parcial: la factura queda con saldo y la membresía no se renueva todavía.` : `Saldo de la factura: ${money(open.balance)}.`}
                    />
                ) : (
                    <PlanAmountFields context={context} data={form.data} setData={(patch) => form.setData((current) => ({ ...current, ...patch }))} errors={errors} />
                )}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Select label="Medio de pago" required options={options.means} value={form.data.means} onChange={(event) => form.setData('means', event.target.value)} error={errors.means} />
                    <Input label="Fecha del pago" required type="date" max={todayInBogota()} value={form.data.paid_on} onChange={(event) => form.setData('paid_on', event.target.value)} error={errors.paid_on} />
                </div>
                <Input
                    label="Referencia"
                    maxLength={80}
                    placeholder="Número de la transferencia o consignación"
                    value={form.data.reference}
                    onChange={(event) => form.setData('reference', event.target.value)}
                    error={errors.reference}
                />
                <Input label="Nota" maxLength={255} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} error={errors.note} />
                <FileField label="Soporte" hint="Opcional. PDF o imagen, hasta 5 MB." error={errors.receipt} onChange={(file) => form.setData('receipt', file)} />
            </form>
        </Modal>
    );
}

/**
 * La nota crédito cuando la empresa se retira. El super usuario elige cuánto: los días sin usar,
 * el periodo completo o un valor a su criterio. Primero salda lo que falte por pagar; lo que pase
 * de ahí ya estaba pagado y queda por devolver.
 */
export function CreditNoteDialog({
    invoice,
    options,
    onClose,
}: {
    invoice: { id: number; number: string; credit_options: CreditOptions };
    options: BillingOptions;
    onClose: () => void;
}) {
    const credit = invoice.credit_options;
    const canProrate = credit.prorated !== null && credit.prorated.amount > 0;
    const form = useForm<{ mode: string; amount: string; reason: string; cancels_membership: boolean }>({
        mode: canProrate ? 'prorated' : 'full',
        amount: '',
        reason: '',
        cancels_membership: true,
    });
    const errors = form.errors as Errors;

    const amount = form.data.mode === 'prorated' ? (credit.prorated?.amount ?? 0) : form.data.mode === 'full' ? credit.full.amount : Number(form.data.amount || 0);
    const applied = Math.min(amount, credit.balance);
    const refund = Math.max(0, amount - applied);

    const modeHint: Record<string, string> = {
        prorated: credit.prorated
            ? `${credit.prorated.unused_days} de ${credit.prorated.period_days} días sin usar: ${money(credit.prorated.amount)}.`
            : 'La factura no tiene periodo.',
        full: `Todo lo que queda por acreditar: ${money(credit.full.amount)}.`,
        custom: `Hasta ${money(credit.creditable)}.`,
    };

    const submit = (event?: FormEvent) => {
        event?.preventDefault();
        form.post(route('platform.membership_billing.credit', invoice.id), { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={`Nota crédito a la factura ${invoice.number}`}
            description="Para cuando la empresa desiste del plan. Sale con número propio y, si la plataforma emite, como nota crédito electrónica."
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button variant="danger" onClick={() => submit()} loading={form.processing} disabled={amount <= 0 || amount > credit.creditable}>
                        Generar nota crédito
                    </Button>
                </>
            }
        >
            <form onSubmit={submit} className="flex flex-col gap-3">
                <Field label="Valor de la nota" required error={errors.mode}>
                    <div className="flex flex-col gap-2">
                        {options.modes.map((mode) => {
                            const disabled = mode.value === 'prorated' && !canProrate;

                            return (
                                <label
                                    key={mode.value}
                                    className={cn(
                                        'flex cursor-pointer items-start gap-3 rounded-control border px-3 py-2',
                                        form.data.mode === mode.value ? 'border-[var(--accent)] bg-[var(--accent-soft)]' : 'border-[var(--line)]',
                                        disabled && 'cursor-not-allowed opacity-50',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="credit-mode"
                                        className="mt-1 accent-[var(--accent)]"
                                        value={mode.value}
                                        checked={form.data.mode === mode.value}
                                        disabled={disabled}
                                        onChange={() => form.setData('mode', mode.value)}
                                    />
                                    <span className="min-w-0">
                                        <span className="block text-[0.875rem] font-medium">{mode.label}</span>
                                        <span className="block text-[0.75rem] text-[var(--muted)]">{modeHint[mode.value]}</span>
                                    </span>
                                </label>
                            );
                        })}
                    </div>
                </Field>
                {form.data.mode === 'custom' && (
                    <Input
                        label="Valor (IVA incluido)"
                        required
                        inputMode="numeric"
                        prefix="$"
                        value={form.data.amount}
                        onChange={(event) => form.setData('amount', digits(event.target.value))}
                        error={errors.amount}
                    />
                )}
                <Textarea
                    label="Motivo"
                    required
                    maxLength={255}
                    className="min-h-[3.5rem]"
                    placeholder="La empresa informó su retiro el…"
                    value={form.data.reason}
                    onChange={(event) => form.setData('reason', event.target.value)}
                    error={errors.reason}
                />
                <Checkbox
                    label="La empresa deja la membresía"
                    hint="Si la factura es del periodo en curso, la membresía se cancela ya; si es de uno que no ha empezado, al terminar el que pagó. Sin marcar, la nota solo corrige el valor."
                    checked={form.data.cancels_membership}
                    onChange={(event) => form.setData('cancels_membership', event.target.checked)}
                />
                {errors.invoice && <Notice tone="danger">{errors.invoice}</Notice>}
                {amount > 0 && (
                    <dl className="grid grid-cols-2 gap-x-4 gap-y-1 rounded-control bg-[var(--surface-2)] px-3 py-2 text-[0.8125rem]">
                        <dt className="text-[var(--muted)]">Valor de la nota</dt>
                        <dd className="text-right font-mono tabular">{money(amount)}</dd>
                        <dt className="text-[var(--muted)]">Salda lo pendiente</dt>
                        <dd className="text-right font-mono tabular">{money(applied)}</dd>
                        <dt className="font-medium">Por devolver</dt>
                        <dd className="text-right font-mono font-medium tabular">{money(refund)}</dd>
                    </dl>
                )}
            </form>
        </Modal>
    );
}

/** «Registrar devolución»: la plata de una nota crédito que ya salió hacia la empresa. */
export function RefundDialog({ note, options, onClose }: { note: Pick<NoteRow, 'id' | 'number' | 'refund_pending'>; options: BillingOptions; onClose: () => void }) {
    const defaultMeans = options.means.find((option) => option.value === '47') ?? options.means[0];
    const form = useForm<{ means: string; reference: string; refunded_on: string; note: string; receipt: File | null }>({
        means: defaultMeans?.value ?? '',
        reference: '',
        refunded_on: todayInBogota(),
        note: '',
        receipt: null,
    });
    const errors = form.errors as Errors;

    const submit = (event?: FormEvent) => {
        event?.preventDefault();
        form.post(route('platform.membership_billing.refund', note.id), { forceFormData: true, preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="sm"
            title={`Devolución de la nota ${note.number}`}
            description={`Registra la salida de ${money(note.refund_pending)} hacia la empresa. No mueve plata: deja constancia de que salió.`}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button onClick={() => submit()} loading={form.processing}>
                        Registrar devolución
                    </Button>
                </>
            }
        >
            <form onSubmit={submit} className="flex flex-col gap-3">
                <Select label="Medio" required options={options.means} value={form.data.means} onChange={(event) => form.setData('means', event.target.value)} error={errors.means} />
                <Input
                    label="Fecha"
                    required
                    type="date"
                    max={todayInBogota()}
                    value={form.data.refunded_on}
                    onChange={(event) => form.setData('refunded_on', event.target.value)}
                    error={errors.refunded_on}
                />
                <Input label="Referencia" maxLength={80} value={form.data.reference} onChange={(event) => form.setData('reference', event.target.value)} error={errors.reference} />
                <Input label="Nota" maxLength={255} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} error={errors.note} />
                <FileField label="Soporte" hint="Opcional. PDF o imagen, hasta 5 MB." error={errors.receipt} onChange={(file) => form.setData('receipt', file)} />
            </form>
        </Modal>
    );
}
