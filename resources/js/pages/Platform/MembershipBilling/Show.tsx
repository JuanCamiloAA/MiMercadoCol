import { Link, router, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, CurrencyDollarIcon, FilePdfIcon, PaperclipIcon, PaperPlaneTiltIcon, ReceiptXIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { CreditNoteDialog, PaymentDialog, RefundDialog } from '@/components/platform/membership-billing/dialogs';
import { DocumentCell, InvoiceStatusBadges, periodLabel } from '@/components/platform/membership-billing/parts';
import type { BillingOptions, CompanyContext, InvoiceDetail, NoteRow } from '@/components/platform/membership-billing/types';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { PageHeader } from '@/components/ui/Misc';
import { EmptyState, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import { date, dateTime, money } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { PageProps } from '@/types';

interface Props {
    invoice: InvoiceDetail;
    context: CompanyContext;
    options: BillingOptions;
}

const LINK = 'inline-flex items-center gap-1 font-medium text-[var(--accent)] hover:underline';

/**
 * Una factura de membresía: su valor, los pagos que la abonaron, las notas crédito y sus
 * devoluciones, y el documento electrónico. Desde aquí se abona, se hace la nota y se registra la
 * devolución.
 */
export default function MembershipBillingShow({ invoice, context, options }: Props) {
    const { can } = usePermission();
    const { errors } = usePage<PageProps>().props;
    const [dialog, setDialog] = useState<'pay' | 'credit' | null>(null);
    const [refunding, setRefunding] = useState<NoteRow | null>(null);
    const [issuing, setIssuing] = useState(false);

    const open = invoice.status === 'pending' || invoice.status === 'partial';
    const canCredit = can('platform.membership_billing.credit') && invoice.credit_options.creditable > 0;
    // El abono va a la factura abierta de la empresa: solo se ofrece si es esta.
    const canPay = can('platform.membership_billing.pay') && open && context.open_invoice?.id === invoice.id;
    const buyerName = typeof invoice.buyer?.name === 'string' ? invoice.buyer.name : invoice.company?.name;
    // La foto del adquirente (`FiscalBuyerRules::snapshotFrom`): `id_type`, `id_number`, `check_digit`.
    const buyerDocument =
        typeof invoice.buyer?.id_number === 'string' && invoice.buyer.id_number !== ''
            ? `${String(invoice.buyer.id_type ?? '')} ${invoice.buyer.id_number}${typeof invoice.buyer.check_digit === 'string' && invoice.buyer.check_digit !== '' ? `-${invoice.buyer.check_digit}` : ''}`
            : null;

    const issue = () =>
        router.post(route('platform.membership_billing.issue', invoice.id), {}, { preserveScroll: true, onStart: () => setIssuing(true), onFinish: () => setIssuing(false) });

    return (
        <AppLayout title={`Factura ${invoice.number}`}>
            <PageHeader
                title={`Factura ${invoice.number}`}
                description={`${invoice.company?.name ?? ''} · ${invoice.concept}`}
                breadcrumb={
                    <Link href={route('platform.membership_billing.index')} className="hover:underline">
                        Cobros de membresía
                    </Link>
                }
                actions={
                    <>
                        <ButtonLink href={route('platform.membership_billing.index')} variant="ghost" icon={<ArrowLeftIcon size={16} />}>
                            Volver
                        </ButtonLink>
                        <a
                            href={route('platform.membership_billing.pdf', invoice.id)}
                            className="inline-flex h-[calc(2.5rem*var(--density))] items-center gap-2 rounded-control border border-[var(--line)] bg-[var(--surface-2)] px-4 text-sm font-medium hover:bg-[var(--surface-3)]"
                        >
                            <FilePdfIcon size={16} /> PDF
                        </a>
                        {invoice.can_issue && can('platform.membership_billing.charge') && (
                            <Button variant="secondary" icon={<PaperPlaneTiltIcon size={16} />} loading={issuing} onClick={issue}>
                                Emitir factura electrónica
                            </Button>
                        )}
                        {canCredit && (
                            <Button variant="outline" icon={<ReceiptXIcon size={16} />} onClick={() => setDialog('credit')}>
                                Nota crédito
                            </Button>
                        )}
                        {canPay && (
                            <Button icon={<CurrencyDollarIcon size={16} />} onClick={() => setDialog('pay')}>
                                Registrar pago
                            </Button>
                        )}
                    </>
                }
            />

            {errors.invoice && (
                <div className="mb-4 rounded-card border border-[var(--danger)]/40 bg-[var(--danger-soft)] px-4 py-3 text-[0.8125rem] text-[var(--danger)]">{errors.invoice}</div>
            )}

            <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div className="flex flex-col gap-4">
                    <Card>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <InvoiceStatusBadges invoice={invoice} />
                            <span className="text-[0.75rem] text-[var(--muted)]">
                                {invoice.source_label}
                                {invoice.created_by ? ` · ${invoice.created_by}` : ''}
                            </span>
                        </div>
                        <dl className="mt-4 grid gap-x-6 gap-y-1.5 text-[0.8125rem] sm:grid-cols-2">
                            <Row label="Emitida" value={invoice.issued_at ? dateTime(invoice.issued_at) : '—'} />
                            <Row label="Vence" value={invoice.due_at ? date(invoice.due_at) : '—'} />
                            <Row label="Plan" value={[invoice.plan, invoice.cycle].filter(Boolean).join(' · ') || '—'} />
                            <Row label="Periodo" value={periodLabel(invoice)} />
                            {invoice.paid_at && <Row label="Pagada" value={dateTime(invoice.paid_at)} />}
                            {invoice.list_price !== null && invoice.list_price !== invoice.total && (
                                <Row label="Precio del plan" value={`${money(invoice.list_price)}${invoice.price_reason ? ` · ${invoice.price_reason}` : ''}`} />
                            )}
                        </dl>
                    </Card>

                    <Card padded={false}>
                        <div className="p-[calc(1rem*var(--density))]">
                            <CardHeader title="Pagos" description="Lo que abonó a esta factura: en línea o registrado a mano." />
                        </div>
                        {invoice.charges.length === 0 ? (
                            <EmptyState title="Sin pagos" description="Todavía no ha recibido abonos." />
                        ) : (
                            <Table name="membership-invoice-charges">
                                <THead>
                                    <TH>Fecha</TH>
                                    <TH>Medio</TH>
                                    <TH>Referencia</TH>
                                    <TH align="right">Valor</TH>
                                    <TH>Soporte</TH>
                                </THead>
                                <TBody>
                                    {invoice.charges.map((charge) => (
                                        <TR key={charge.id}>
                                            <TD>
                                                {charge.paid_at ? date(charge.paid_at) : '—'}
                                                {charge.created_by && <span className="block text-[0.75rem] text-[var(--muted)]">{charge.created_by}</span>}
                                            </TD>
                                            <TD>
                                                {charge.means_label ?? charge.method_label}
                                                <span className="block text-[0.75rem] text-[var(--muted)]">{charge.method_label}</span>
                                            </TD>
                                            <TD className="text-[0.8125rem]">
                                                {charge.external_reference ?? <span className="font-mono text-[0.75rem]">{charge.reference}</span>}
                                                {charge.note && <span className="block text-[0.75rem] text-[var(--muted)]">{charge.note}</span>}
                                            </TD>
                                            <TD align="right" className="font-mono tabular">
                                                {money(charge.amount)}
                                            </TD>
                                            <TD>
                                                {charge.has_receipt ? (
                                                    <a href={route('platform.membership_billing.payments.receipt', charge.id)} className={LINK}>
                                                        <PaperclipIcon size={14} /> Ver
                                                    </a>
                                                ) : (
                                                    <span className="text-[var(--muted)]">—</span>
                                                )}
                                            </TD>
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                        )}
                    </Card>

                    <Card padded={false}>
                        <div className="p-[calc(1rem*var(--density))]">
                            <CardHeader title="Notas crédito" description="Cuando la empresa desiste del plan: saldan lo pendiente y, si ya estaba pagado, queda por devolver." />
                        </div>
                        {invoice.notes.length === 0 ? (
                            <EmptyState title="Sin notas crédito" />
                        ) : (
                            <Table name="membership-invoice-notes">
                                <THead>
                                    <TH>Nota</TH>
                                    <TH>Motivo</TH>
                                    <TH align="right">Valor</TH>
                                    <TH>Devolución</TH>
                                    <TH>Electrónica</TH>
                                </THead>
                                <TBody>
                                    {invoice.notes.map((note) => (
                                        <TR key={note.id}>
                                            <TD>
                                                <span className="font-mono font-medium">{note.number}</span>
                                                <span className="block text-[0.75rem] text-[var(--muted)]">
                                                    {note.issued_at ? date(note.issued_at) : '—'} · {note.mode_label}
                                                    {note.unused_days !== null && note.period_days ? ` (${note.unused_days}/${note.period_days} días)` : ''}
                                                </span>
                                            </TD>
                                            <TD className="text-[0.8125rem]">
                                                {note.reason}
                                                {note.cancels_membership && <span className="block text-[0.75rem] text-[var(--muted)]">Retiro de la membresía</span>}
                                            </TD>
                                            <TD align="right" className="font-mono tabular">
                                                {money(note.amount)}
                                                {note.applied_to_balance > 0 && <span className="block text-[0.75rem] text-[var(--muted)]">Saldó {money(note.applied_to_balance)}</span>}
                                            </TD>
                                            <TD className="text-[0.8125rem]">
                                                {note.refund_amount === 0 ? (
                                                    <span className="text-[var(--muted)]">No aplica</span>
                                                ) : note.refund_pending > 0 ? (
                                                    <span className="flex flex-col items-start gap-1">
                                                        <span className="text-[var(--danger)]">Por devolver {money(note.refund_pending)}</span>
                                                        {can('platform.membership_billing.refund') && (
                                                            <Button size="sm" variant="secondary" onClick={() => setRefunding(note)}>
                                                                Registrar devolución
                                                            </Button>
                                                        )}
                                                    </span>
                                                ) : (
                                                    <span>
                                                        Devuelto {money(note.refunded_amount)}
                                                        <span className="block text-[0.75rem] text-[var(--muted)]">
                                                            {note.refunded_at ? date(note.refunded_at) : ''}
                                                            {note.refund_means_label ? ` · ${note.refund_means_label}` : ''}
                                                            {note.refund_reference ? ` · ${note.refund_reference}` : ''}
                                                        </span>
                                                        {note.has_refund_receipt && (
                                                            <a href={route('platform.membership_billing.refund_receipt', note.id)} className={LINK}>
                                                                <PaperclipIcon size={14} /> Soporte
                                                            </a>
                                                        )}
                                                    </span>
                                                )}
                                            </TD>
                                            <TD>
                                                <DocumentCell document={note.document} />
                                            </TD>
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                        )}
                    </Card>
                </div>

                <div className="flex flex-col gap-4">
                    <Card>
                        <CardHeader title="Valores" />
                        <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-1.5 text-[0.8125rem]">
                            <dt className="text-[var(--muted)]">Base</dt>
                            <dd className="text-right font-mono tabular">{money(invoice.subtotal)}</dd>
                            <dt className="text-[var(--muted)]">IVA {invoice.tax_rate} %</dt>
                            <dd className="text-right font-mono tabular">{money(invoice.tax_total)}</dd>
                            <dt className="font-medium">Total</dt>
                            <dd className="text-right font-mono font-medium tabular">{money(invoice.total)}</dd>
                            <dt className="mt-2 text-[var(--muted)]">Pagado</dt>
                            <dd className="mt-2 text-right font-mono tabular">{money(invoice.paid_total)}</dd>
                            {invoice.credited_total > 0 && (
                                <>
                                    <dt className="text-[var(--muted)]">Notas crédito</dt>
                                    <dd className="text-right font-mono tabular">−{money(invoice.credited_total)}</dd>
                                </>
                            )}
                            {invoice.refunded_total > 0 && (
                                <>
                                    <dt className="text-[var(--muted)]">Devuelto</dt>
                                    <dd className="text-right font-mono tabular">{money(invoice.refunded_total)}</dd>
                                </>
                            )}
                            <dt className="font-medium">{invoice.refund_pending > 0 ? 'Por devolver' : 'Saldo'}</dt>
                            <dd className={`text-right font-mono font-medium tabular ${invoice.refund_pending > 0 ? 'text-[var(--danger)]' : ''}`}>
                                {money(invoice.refund_pending > 0 ? invoice.refund_pending : invoice.balance)}
                            </dd>
                        </dl>
                    </Card>

                    <Card>
                        <CardHeader title="Factura electrónica" />
                        <div className="mt-3 text-[0.8125rem]">
                            {invoice.document ? (
                                <div className="flex flex-col gap-2">
                                    <DocumentCell document={invoice.document} />
                                    {invoice.document.cufe && <p className="break-all font-mono text-[0.71875rem] text-[var(--muted)]">CUFE: {invoice.document.cufe}</p>}
                                    {invoice.document.last_error && invoice.document.status !== 'accepted' && <p className="text-[var(--danger)]">{invoice.document.last_error}</p>}
                                    {can('platform.einvoicing.view') && (
                                        <Link href={route('platform.einvoicing.issuer.documents.show', invoice.document.id)} className={LINK}>
                                            Ver el documento
                                        </Link>
                                    )}
                                </div>
                            ) : (
                                <p className="text-[var(--muted)]">
                                    {context.platform_emits
                                        ? 'Esta factura no tiene documento electrónico: nació cuando la plataforma no emitía.'
                                        : 'La plataforma todavía no emite factura electrónica. Se configura en Plataforma › Facturación electrónica.'}
                                </p>
                            )}
                        </div>
                    </Card>

                    <Card>
                        <CardHeader title="Facturada a" />
                        <dl className="mt-3 grid gap-1 text-[0.8125rem]">
                            <dd className="font-medium">{buyerName ?? '—'}</dd>
                            {buyerDocument && <dd className="font-mono text-[0.75rem]">{buyerDocument}</dd>}
                            {typeof invoice.buyer?.email === 'string' && <dd className="text-[var(--muted)]">{invoice.buyer.email}</dd>}
                            {typeof invoice.buyer?.address === 'string' && <dd className="text-[var(--muted)]">{invoice.buyer.address}</dd>}
                        </dl>
                        {invoice.company && can('companies.index.edit') && (
                            <Link href={route('companies.edit', { company: invoice.company.id, pestana: 'cobros' })} className={`${LINK} mt-3 text-[0.8125rem]`}>
                                Ver la empresa
                            </Link>
                        )}
                    </Card>
                </div>
            </div>

            {dialog === 'pay' && <PaymentDialog context={context} options={options} onClose={() => setDialog(null)} />}
            {dialog === 'credit' && <CreditNoteDialog invoice={invoice} options={options} onClose={() => setDialog(null)} />}
            {refunding && <RefundDialog note={refunding} options={options} onClose={() => setRefunding(null)} />}
        </AppLayout>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex justify-between gap-3 sm:block">
            <dt className="text-[var(--muted)]">{label}</dt>
            <dd>{value}</dd>
        </div>
    );
}
