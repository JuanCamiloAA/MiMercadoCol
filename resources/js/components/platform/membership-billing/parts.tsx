import { router, useForm } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import { InvoiceDataForm } from '@/components/fiscal/InvoiceDataForm';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Badge } from '@/components/ui/Misc';
import { EmptyState, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import { DOCUMENT_STATUS_TONE, type FiscalBuyerData, type InvoiceForm, invoiceForm } from '@/lib/einvoicing';
import { date, money } from '@/lib/format';
import type { BillingDataProps, BillingDocument, BillingOptions, CompanyContext, InvoiceRow } from './types';
import { INVOICE_STATUS_TONE } from './types';

/** El estado de la factura, con «Vencida» cuando ya pasó su fecha y sigue debiendo. */
export function InvoiceStatusBadges({ invoice }: { invoice: Pick<InvoiceRow, 'status' | 'status_label' | 'overdue'> }) {
    return (
        <span className="flex flex-wrap gap-1">
            <Badge tone={INVOICE_STATUS_TONE[invoice.status] ?? 'neutral'}>{invoice.status_label}</Badge>
            {invoice.overdue && <Badge tone="danger">Vencida</Badge>}
        </span>
    );
}

/** El documento electrónico en una celda: número y estado ante la DIAN, o lo que falta. */
export function DocumentCell({ document }: { document: BillingDocument | null }) {
    if (!document) {
        return <span className="text-[var(--muted)]">—</span>;
    }

    return (
        <span className="flex flex-col gap-0.5">
            <span className="font-mono text-[0.75rem]">{document.full_number ?? 'Sin número'}</span>
            <Badge tone={DOCUMENT_STATUS_TONE[document.status] ?? 'neutral'} className="self-start">
                {document.status_label}
            </Badge>
        </span>
    );
}

/** El periodo que cubre la factura, con el último día incluido. */
export function periodLabel(invoice: Pick<InvoiceRow, 'period_starts_at' | 'period_ends_at'>): string {
    if (!invoice.period_starts_at || !invoice.period_ends_at) {
        return '—';
    }

    return `${date(invoice.period_starts_at)} – ${date(invoice.period_ends_at)}`;
}

/**
 * Las facturas de membresía en una tabla. La misma en Cobros de membresía (con la empresa) y en
 * «Cobros y facturas» de cada empresa (sin ella).
 */
export function InvoiceTable({
    invoices,
    name,
    showCompany = false,
    href,
    actions,
}: {
    invoices: InvoiceRow[];
    name: string;
    showCompany?: boolean;
    href?: (invoice: InvoiceRow) => string;
    actions?: (invoice: InvoiceRow) => ReactNode;
}) {
    return (
        <Table name={name}>
            <THead>
                <TH>Factura</TH>
                {showCompany && <TH>Empresa</TH>}
                <TH>Periodo</TH>
                <TH align="right">Total</TH>
                <TH align="right">Saldo</TH>
                <TH>Estado</TH>
                <TH>Electrónica</TH>
                {actions && <TH>Acciones</TH>}
            </THead>
            <TBody>
                {invoices.map((invoice) => (
                    <TR key={invoice.id} onClick={href ? () => router.visit(href(invoice)) : undefined} className={href ? 'cursor-pointer' : undefined}>
                        <TD>
                            <span className="font-mono font-medium">{invoice.number}</span>
                            <span className="block text-[0.75rem] text-[var(--muted)]">
                                {invoice.issued_at ? date(invoice.issued_at) : '—'} · {invoice.source_label}
                            </span>
                        </TD>
                        {showCompany && <TD className="font-medium">{invoice.company?.name ?? '—'}</TD>}
                        <TD className="text-[0.8125rem]">
                            {invoice.concept}
                            <span className="block text-[0.75rem] text-[var(--muted)]">{periodLabel(invoice)}</span>
                        </TD>
                        <TD align="right" className="font-mono tabular">
                            {money(invoice.total)}
                        </TD>
                        <TD align="right" className="font-mono tabular">
                            {invoice.refund_pending > 0 ? (
                                <span className="text-[var(--danger)]">Devolver {money(invoice.refund_pending)}</span>
                            ) : invoice.balance > 0 ? (
                                money(invoice.balance)
                            ) : (
                                <span className="text-[var(--muted)]">{money(0)}</span>
                            )}
                            {invoice.due_at && invoice.balance > 0 && <span className="block text-[0.75rem] text-[var(--muted)]">Vence {date(invoice.due_at)}</span>}
                        </TD>
                        <TD>
                            <InvoiceStatusBadges invoice={invoice} />
                        </TD>
                        <TD>
                            <DocumentCell document={invoice.document} />
                        </TD>
                        {actions && (
                            <TD>
                                <span className="flex flex-wrap gap-1" onClick={(event) => event.stopPropagation()}>
                                    {actions(invoice)}
                                </span>
                            </TD>
                        )}
                    </TR>
                ))}
            </TBody>
        </Table>
    );
}

/**
 * Con qué datos le factura la plataforma a la empresa. Mientras no se guarden, salen de su ficha
 * (razón social, NIT, correo, dirección); el municipio y las responsabilidades los confirma quien
 * cobra. Las facturas ya generadas conservan los datos con que salieron.
 */
export function BillingDataCard({ companyId, billing, options, canEdit }: { companyId: number; billing: BillingDataProps; options: BillingOptions; canEdit: boolean }) {
    const form = useForm<InvoiceForm>(invoiceForm(billing.values as Partial<FiscalBuyerData>));
    const errors = form.errors as Partial<Record<string, string>>;

    return (
        <Card>
            <CardHeader
                title="Datos de facturación"
                description={
                    billing.is_custom
                        ? 'Con estos datos salen sus facturas de membresía. Las ya generadas conservan los suyos.'
                        : 'Todavía salen de la ficha de la empresa. Confírmalos y guárdalos: la factura electrónica los necesita completos.'
                }
                action={billing.missing.length > 0 ? <Badge tone="warn">Incompletos</Badge> : <Badge tone="accent">Completos</Badge>}
            />
            {billing.missing.length > 0 && <p className="mb-3 text-[0.8125rem] text-[var(--warn)]">Falta: {billing.missing.join(', ')}.</p>}
            <fieldset disabled={!canEdit}>
                <InvoiceDataForm
                    value={form.data}
                    onChange={(next) => form.setData(next)}
                    errors={errors}
                    documentTypes={options.buyer.document_types}
                    personTypes={options.buyer.person_types}
                    responsibilities={options.buyer.responsibilities}
                    municipalityEndpoint={route('platform.catalogs.municipalities')}
                />
            </fieldset>
            {canEdit && (
                <div className="mt-4 flex justify-end">
                    <Button loading={form.processing} onClick={() => form.put(route('companies.billing.update', companyId), { preserveScroll: true })}>
                        Guardar datos de facturación
                    </Button>
                </div>
            )}
        </Card>
    );
}

/**
 * Lo que necesitan los diálogos para una empresa elegida en el listado: se pide al servidor
 * (`platform.membership_billing.options`) cuando se elige, no se calcula aquí.
 */
export function useCompanyContext(companyId: string | null) {
    const [state, setState] = useState<{ id: string; context: CompanyContext } | null>(null);
    const [failed, setFailed] = useState<string | null>(null);

    useEffect(() => {
        if (!companyId) {
            return;
        }

        let cancelled = false;

        fetch(route('platform.membership_billing.options', companyId), { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json() as Promise<CompanyContext>;
            })
            .then((context) => {
                if (!cancelled) {
                    setState({ id: companyId, context });
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setFailed(companyId);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [companyId]);

    return {
        context: companyId && state?.id === companyId ? state.context : null,
        loading: companyId !== null && state?.id !== companyId && failed !== companyId,
        failed: companyId !== null && failed === companyId,
    };
}

export function NoInvoices({ action }: { action?: ReactNode }) {
    return <EmptyState title="Sin facturas de membresía" description="Cada cobro, pago o renovación genera su factura y aparece aquí." action={action} />;
}
