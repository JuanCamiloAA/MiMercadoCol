import { Link, router } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, StatCard } from '@/components/ui/Card';
import { Input, Select } from '@/components/ui/Field';
import { Badge, PageHeader } from '@/components/ui/Misc';
import { EmptyState, Pagination, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import { DOCUMENT_STATUS_TONE, fiscalRoute, isPlatformIssuer } from '@/lib/einvoicing';
import { dateTime, money } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import EInvoicingTabs from '@/pages/EInvoicing/components/EInvoicingTabs';
import type { DocumentRow, Option } from '@/pages/EInvoicing/setup/types';
import type { Paginated } from '@/types';

interface Filters {
    status: string;
    type: string;
    environment: string;
    store: string;
    from: string;
    to: string;
    search: string;
}

interface Props {
    documents: Paginated<DocumentRow>;
    filters: Filters;
    today: { accepted: number; open: number; problems: number };
    options: { types: Option[]; statuses: Option[]; environments: Option[]; stores: Option[] };
}

/**
 * La bandeja de documentos electrónicos. Producción por defecto; las pruebas van aparte con el
 * filtro de ambiente.
 */
export default function EInvoicingDocuments({ documents, filters, today, options }: Props) {
    const { can } = usePermission();
    const platform = isPlatformIssuer();
    const [form, setForm] = useState<Filters>(filters);

    const apply = (next: Partial<Filters>) => {
        const merged = { ...form, ...next };
        setForm(merged);
        router.get(fiscalRoute('einvoicing.documents.index'), Object.fromEntries(Object.entries(merged).filter(([, value]) => value !== '')), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        apply({});
    };

    return (
        <AppLayout title="Documentos electrónicos">
            <PageHeader
                title="Facturación electrónica"
                description={
                    platform
                        ? 'Cada factura de membresía y nota crédito que salió hacia el proveedor de la plataforma, con su estado ante la DIAN.'
                        : 'Cada documento que salió hacia tu proveedor, con su estado ante la DIAN.'
                }
            />

            <EInvoicingTabs active="documents" started={can('einvoicing.setup.view')} />

            <div className="mb-4 grid gap-4 sm:grid-cols-3">
                <button type="button" className="text-left" onClick={() => apply({ status: 'accepted' })}>
                    <StatCard label="Aceptados hoy" value={today.accepted} tone="accent" />
                </button>
                <button type="button" className="text-left" onClick={() => apply({ status: 'open' })}>
                    <StatCard label="En proceso hoy" value={today.open} tone="neutral" />
                </button>
                <button type="button" className="text-left" onClick={() => apply({ status: 'problems' })}>
                    <StatCard label="Con problemas hoy" value={today.problems} tone={today.problems > 0 ? 'danger' : 'neutral'} />
                </button>
            </div>

            <Card className="mb-4">
                <form onSubmit={submit} className={platform ? 'grid gap-3 md:grid-cols-3 xl:grid-cols-6' : 'grid gap-3 md:grid-cols-3 xl:grid-cols-7'}>
                    <Select label="Estado" options={options.statuses} placeholder="Todos" value={form.status} onChange={(event) => apply({ status: event.target.value })} />
                    <Select label="Documento" options={options.types} placeholder="Todos" value={form.type} onChange={(event) => apply({ type: event.target.value })} />
                    <Select label="Ambiente" options={options.environments} value={form.environment} onChange={(event) => apply({ environment: event.target.value })} />
                    {!platform && (
                        <Select label="Sede" options={options.stores} placeholder="Todas" value={form.store} onChange={(event) => apply({ store: event.target.value })} />
                    )}
                    <Input label="Desde" type="date" value={form.from} onChange={(event) => apply({ from: event.target.value })} />
                    <Input label="Hasta" type="date" value={form.to} onChange={(event) => apply({ to: event.target.value })} />
                    <Input
                        label="Buscar"
                        value={form.search}
                        onChange={(event) => setForm({ ...form, search: event.target.value })}
                        placeholder={platform ? 'Número, factura o empresa' : 'Número, venta o adquirente'}
                    />
                    <div className={platform ? 'md:col-span-3 xl:col-span-6' : 'md:col-span-3 xl:col-span-7'}>
                        <Button type="submit" variant="secondary" size="sm">
                            Buscar
                        </Button>
                    </div>
                </form>
            </Card>

            <Card padded={false}>
                {documents.data.length === 0 ? (
                    <EmptyState title="No hay documentos" description="Con estos filtros no aparece ningún documento electrónico." />
                ) : (
                    <Table name="einvoicing-documents">
                        <THead>
                            <TH>Fecha</TH>
                            <TH>Documento</TH>
                            <TH>{platform ? 'Factura de membresía' : 'Venta'}</TH>
                            <TH>{platform ? 'Empresa' : 'Adquirente'}</TH>
                            <TH align="right">Total</TH>
                            <TH>Estado</TH>
                        </THead>
                        <TBody>
                            {documents.data.map((row) => (
                                <TR key={row.id} onClick={() => router.visit(fiscalRoute('einvoicing.documents.show', row.id))} className="cursor-pointer">
                                    <TD>{dateTime(row.issued_at)}</TD>
                                    <TD>
                                        <Link href={fiscalRoute('einvoicing.documents.show', row.id)} className="font-medium hover:underline">
                                            {row.type_short} {row.number_or_pending}
                                        </Link>
                                        {row.store_name && <span className="block text-[0.75rem] text-[var(--muted)]">{row.store_name}</span>}
                                    </TD>
                                    <TD>
                                        {platform ? (
                                            row.membership_invoice ? (
                                                <Link
                                                    href={route('platform.membership_billing.show', row.membership_invoice.id)}
                                                    className="hover:underline"
                                                    onClick={(event) => event.stopPropagation()}
                                                >
                                                    {row.membership_invoice.number}
                                                </Link>
                                            ) : (
                                                '—'
                                            )
                                        ) : row.sale ? (
                                            can('sales.index.view') ? (
                                                <Link href={route('sales.show', row.sale.id)} className="hover:underline" onClick={(event) => event.stopPropagation()}>
                                                    {row.sale.number}
                                                </Link>
                                            ) : (
                                                row.sale.number
                                            )
                                        ) : (
                                            '—'
                                        )}
                                    </TD>
                                    <TD>{row.buyer_name}</TD>
                                    <TD align="right" className="font-mono tabular">
                                        {money(row.total)}
                                    </TD>
                                    <TD>
                                        <div className="flex flex-wrap gap-1">
                                            <Badge tone={DOCUMENT_STATUS_TONE[row.status] ?? 'neutral'}>{row.status_label}</Badge>
                                            {row.is_test && <Badge tone="info">Prueba</Badge>}
                                        </div>
                                        {row.last_error && row.status !== 'accepted' && <span className="mt-1 block max-w-xs truncate text-[0.75rem] text-[var(--muted)]">{row.last_error}</span>}
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>

            <Pagination meta={documents} className="mt-4" />
        </AppLayout>
    );
}
