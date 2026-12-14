import { router } from '@inertiajs/react';
import { CurrencyDollarIcon, ReceiptIcon } from '@phosphor-icons/react';
import { type FormEvent, useState } from 'react';
import { ChargeDialog, PaymentDialog } from '@/components/platform/membership-billing/dialogs';
import { InvoiceTable, NoInvoices, useCompanyContext } from '@/components/platform/membership-billing/parts';
import type { BillingOptions, InvoiceRow, Option } from '@/components/platform/membership-billing/types';
import { Button } from '@/components/ui/Button';
import { Card, StatCard } from '@/components/ui/Card';
import { Input, Select } from '@/components/ui/Field';
import { PageHeader } from '@/components/ui/Misc';
import { Modal } from '@/components/ui/Modal';
import { Pagination } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import { money } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { Paginated } from '@/types';

interface Filters {
    search: string;
    status: string;
    company: string;
    from: string;
    to: string;
}

interface Props {
    invoices: Paginated<InvoiceRow>;
    filters: Filters;
    summary: { receivable: number; overdue: number; open_count: number; collected_month: number; refund_pending: number };
    companies: Option[];
    options: BillingOptions;
}

const STATUS_FILTERS: Option[] = [
    { value: 'open', label: 'Por cobrar' },
    { value: 'overdue', label: 'Vencidas' },
];

/**
 * Plataforma › Cobros de membresía: las facturas de todas las empresas con su saldo. «Generar cobro»
 * crea la factura por pagar; «Registrar pago» abona lo que llegó por fuera de la pasarela. La nota
 * crédito y la devolución se hacen desde la factura.
 */
export default function MembershipBillingIndex({ invoices, filters, summary, companies, options }: Props) {
    const { can } = usePermission();
    const [form, setForm] = useState<Filters>(filters);
    const [action, setAction] = useState<'charge' | 'pay' | null>(null);
    const [companyId, setCompanyId] = useState<string | null>(null);
    const [picking, setPicking] = useState('');
    const { context, loading, failed } = useCompanyContext(companyId);

    const apply = (next: Partial<Filters>) => {
        const merged = { ...form, ...next };
        setForm(merged);
        router.get(route('platform.membership_billing.index'), Object.fromEntries(Object.entries(merged).filter(([, value]) => value !== '')), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        apply({});
    };

    const start = (kind: 'charge' | 'pay') => {
        setAction(kind);
        setCompanyId(null);
        setPicking(form.company);
    };

    const close = () => {
        setAction(null);
        setCompanyId(null);
    };

    return (
        <AppLayout title="Cobros de membresía">
            <PageHeader
                title="Cobros de membresía"
                description="Las facturas de membresía de cada empresa, con lo pagado, lo acreditado y lo que falta. Cada cobro genera su factura."
                actions={
                    <>
                        {can('platform.membership_billing.charge') && (
                            <Button variant="secondary" icon={<ReceiptIcon size={16} />} onClick={() => start('charge')}>
                                Generar cobro
                            </Button>
                        )}
                        {can('platform.membership_billing.pay') && (
                            <Button icon={<CurrencyDollarIcon size={16} />} onClick={() => start('pay')}>
                                Registrar pago
                            </Button>
                        )}
                    </>
                }
            />

            <div className="mb-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <button type="button" className="text-left" onClick={() => apply({ status: 'open' })}>
                    <StatCard label="Por cobrar" value={money(summary.receivable)} tone="accent" caption={`${summary.open_count} factura${summary.open_count === 1 ? '' : 's'} abierta${summary.open_count === 1 ? '' : 's'}`} />
                </button>
                <button type="button" className="text-left" onClick={() => apply({ status: 'overdue' })}>
                    <StatCard label="Vencido" value={money(summary.overdue)} tone={summary.overdue > 0 ? 'danger' : 'neutral'} caption="Pasó su fecha y sigue debiendo" />
                </button>
                <StatCard label="Cobrado este mes" value={money(summary.collected_month)} tone="neutral" caption="Pagos aprobados, en línea y a mano" />
                <button type="button" className="text-left" onClick={() => apply({ status: 'refund_due' })}>
                    <StatCard
                        label="Por devolver"
                        value={money(summary.refund_pending)}
                        tone={summary.refund_pending > 0 ? 'warn' : 'neutral'}
                        caption="Notas crédito sobre lo ya pagado"
                    />
                </button>
            </div>

            <Card className="mb-4">
                <form onSubmit={submit} className="grid gap-3 md:grid-cols-3 xl:grid-cols-5">
                    <Select
                        label="Estado"
                        options={[...STATUS_FILTERS, ...options.statuses]}
                        placeholder="Todos"
                        value={form.status}
                        onChange={(event) => apply({ status: event.target.value })}
                    />
                    <Select label="Empresa" options={companies} placeholder="Todas" value={form.company} onChange={(event) => apply({ company: event.target.value })} />
                    <Input label="Desde" type="date" value={form.from} onChange={(event) => apply({ from: event.target.value })} />
                    <Input label="Hasta" type="date" value={form.to} onChange={(event) => apply({ to: event.target.value })} />
                    <Input label="Buscar" value={form.search} onChange={(event) => setForm({ ...form, search: event.target.value })} placeholder="Número, concepto, empresa o NIT" />
                    <div className="md:col-span-3 xl:col-span-5">
                        <Button type="submit" variant="secondary" size="sm">
                            Buscar
                        </Button>
                    </div>
                </form>
            </Card>

            <Card padded={false}>
                {invoices.data.length === 0 ? (
                    <NoInvoices />
                ) : (
                    <InvoiceTable invoices={invoices.data} name="membership-invoices" showCompany href={(invoice) => route('platform.membership_billing.show', invoice.id)} />
                )}
            </Card>

            <Pagination meta={invoices} className="mt-4" />

            {/* Primero la empresa: los precios y la factura abierta son suyos. */}
            {action && !context && (
                <Modal
                    open
                    size="sm"
                    onClose={close}
                    title={action === 'charge' ? 'Generar cobro' : 'Registrar pago'}
                    description="¿A qué empresa?"
                    footer={
                        <>
                            <Button variant="secondary" onClick={close}>
                                Cancelar
                            </Button>
                            <Button disabled={picking === ''} loading={loading} onClick={() => setCompanyId(picking)}>
                                Continuar
                            </Button>
                        </>
                    }
                >
                    <Select
                        label="Empresa"
                        required
                        options={companies}
                        placeholder="Elige la empresa"
                        value={picking}
                        onChange={(event) => setPicking(event.target.value)}
                        error={failed ? 'No se pudieron cargar los datos de esa empresa. Intenta de nuevo.' : undefined}
                    />
                </Modal>
            )}
            {action === 'charge' && context && <ChargeDialog context={context} options={options} onClose={close} />}
            {action === 'pay' && context && <PaymentDialog context={context} options={options} onClose={close} />}
        </AppLayout>
    );
}
