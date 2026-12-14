import { Link, router } from '@inertiajs/react';
import { ArrowClockwiseIcon, EnvelopeSimpleIcon, FilePdfIcon, FileXIcon, PaperPlaneTiltIcon, WrenchIcon } from '@phosphor-icons/react';
import { type ReactNode, useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Badge, PageHeader } from '@/components/ui/Misc';
import { Modal } from '@/components/ui/Modal';
import { TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import { DOCUMENT_STATUS_TONE, type FiscalSummary, fiscalRoute } from '@/lib/einvoicing';
import { date, dateTime, money, number } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import EInvoicingTabs from '@/pages/EInvoicing/components/EInvoicingTabs';
import type { DocumentRow } from '@/pages/EInvoicing/setup/types';

interface Detail extends DocumentRow {
    uuid: string;
    revision: number;
    provider_label: string;
    environment_label: string;
    invoice_requested: boolean;
    correction_label: string | null;
    correction_reason: string | null;
    payment_form_label: string;
    due_date: string | null;
    subtotal: number;
    discount_total: number;
    tax_total: number;
    rounding_total: number;
    taxes: { label: string; base: number; amount: number }[];
    payments: { name: string; means: string | null; means_label: string | null; amount: number }[];
    issuer: { name: string | null; tax_number: string | null; address: string | null; municipality: string | null; software: string | null };
    buyer: { final_consumer: boolean; name: string | null; document: string; email?: string | null; address?: string | null; municipality?: string | null };
    pos: { register_name?: string; cashier?: string; seller?: string } | null;
    lines: {
        line: number;
        code: string;
        code_scheme: string;
        description: string;
        unit_code: string;
        quantity: number;
        unit_price: number;
        discount: number;
        line_total: number;
        tax_label: string;
    }[];
    range: { resolution_number: string | null; prefix: string } | null;
    corrects: FiscalSummary | null;
    corrections: FiscalSummary[];
    messages: string[];
    qr_image: string | null;
    validated_at: string | null;
    emailed_at: string | null;
    can_email: boolean;
    attempts_log: {
        id: number;
        action_label: string;
        outcome: string;
        outcome_label: string;
        http_status: number | null;
        message: string | null;
        user: string | null;
        duration_ms: number | null;
        created_at: string | null;
    }[];
}

interface Props {
    document: Detail;
    /** Lo que cambiaría «Corregir y reenviar» (solo en rechazados o con fallas). */
    rebuild: { changes: { label: string; from: string | null; to: string | null }[]; problems: string[] } | null;
}

const OUTCOME_TONE: Record<string, 'accent' | 'danger' | 'warn' | 'info' | 'neutral'> = {
    accepted: 'accent',
    rejected: 'danger',
    error: 'warn',
    processing: 'info',
};

/** El detalle de un documento electrónico: la foto que se envió y lo que respondió el proveedor. */
export default function EInvoicingDocumentShow({ document, rebuild }: Props) {
    const { can } = usePermission();
    const canRetry = can('einvoicing.documents.retry');
    const canDownload = can('einvoicing.documents.download');
    const [confirmRebuild, setConfirmRebuild] = useState(false);
    const [busy, setBusy] = useState(false);

    const post = (name: string) =>
        router.post(fiscalRoute(name, document.id), {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: () => setConfirmRebuild(false) });

    const codeName = document.document_type === 'invoice' ? 'CUFE' : 'CUDE';

    return (
        <AppLayout title={`${document.type_short} ${document.number_or_pending}`}>
            <PageHeader
                title={`${document.type_label} ${document.number_or_pending}`}
                description={`${document.provider_label} · ${document.environment_label}${document.revision > 1 ? ` · revisión ${document.revision}` : ''}`}
                breadcrumb={
                    <Link href={fiscalRoute('einvoicing.documents.index', document.is_test ? { environment: 'testing' } : {})} className="hover:underline">
                        Documentos electrónicos
                    </Link>
                }
                actions={
                    <div className="flex flex-wrap gap-2">
                        {canRetry && ['pending', 'processing'].includes(document.status) && (
                            <Button size="sm" icon={<PaperPlaneTiltIcon size={14} />} loading={busy} onClick={() => post('einvoicing.documents.send')}>
                                Enviar ahora
                            </Button>
                        )}
                        {canRetry && document.status === 'failed' && (
                            <Button size="sm" icon={<ArrowClockwiseIcon size={14} />} loading={busy} onClick={() => post('einvoicing.documents.retry')}>
                                Reintentar
                            </Button>
                        )}
                        {canRetry && ['rejected', 'failed'].includes(document.status) && (
                            <Button size="sm" variant="secondary" icon={<WrenchIcon size={14} />} onClick={() => setConfirmRebuild(true)}>
                                Corregir y reenviar
                            </Button>
                        )}
                        {canDownload && document.status === 'accepted' && (
                            <>
                                <a
                                    href={fiscalRoute('einvoicing.documents.download', { document: document.id, format: 'pdf' })}
                                    className="inline-flex h-8 items-center gap-1.5 rounded-chip border border-[var(--line)] bg-[var(--surface-2)] px-3 text-[0.8125rem] font-medium hover:bg-[var(--surface-3)]"
                                >
                                    <FilePdfIcon size={14} /> PDF
                                </a>
                                <a
                                    href={fiscalRoute('einvoicing.documents.download', { document: document.id, format: 'xml' })}
                                    className="inline-flex h-8 items-center gap-1.5 rounded-chip border border-[var(--line)] bg-[var(--surface-2)] px-3 text-[0.8125rem] font-medium hover:bg-[var(--surface-3)]"
                                >
                                    <FileXIcon size={14} /> XML
                                </a>
                            </>
                        )}
                        {can('einvoicing.documents.resend') && document.status === 'accepted' && document.can_email && (
                            <Button size="sm" variant="secondary" icon={<EnvelopeSimpleIcon size={14} />} loading={busy} onClick={() => post('einvoicing.documents.resend')}>
                                Reenviar al correo
                            </Button>
                        )}
                    </div>
                }
            />

            <EInvoicingTabs active="documents" started={can('einvoicing.setup.view')} />

            <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div className="flex flex-col gap-4">
                    <Card>
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge tone={DOCUMENT_STATUS_TONE[document.status] ?? 'neutral'}>{document.status_label}</Badge>
                                    {document.is_test && <Badge tone="info">Prueba, sin validez fiscal</Badge>}
                                    {document.invoice_requested && <Badge>Factura pedida por el cliente</Badge>}
                                </div>
                                {document.cufe && (
                                    <p className="mt-3 break-all font-mono text-[0.75rem]">
                                        <span className="text-[var(--muted)]">{codeName}: </span>
                                        {document.cufe}
                                    </p>
                                )}
                                {document.last_error && document.status !== 'accepted' && <p className="mt-3 text-[0.8125rem] text-[var(--danger)]">{document.last_error}</p>}
                                <dl className="mt-3 grid gap-x-6 gap-y-1 text-[0.8125rem] sm:grid-cols-2">
                                    <Row label="Generado" value={dateTime(document.issued_at)} />
                                    <Row label="Validado" value={document.validated_at ? dateTime(document.validated_at) : '—'} />
                                    <Row label="Forma de pago" value={document.payment_form_label} />
                                    {document.due_date && <Row label="Vence" value={date(document.due_date)} />}
                                    {document.range?.resolution_number && <Row label="Resolución" value={document.range.resolution_number} />}
                                    {document.membership_invoice && (
                                        <Row
                                            label="Factura de membresía"
                                            value={
                                                <Link href={route('platform.membership_billing.show', document.membership_invoice.id)} className="hover:underline">
                                                    {document.membership_invoice.number}
                                                </Link>
                                            }
                                        />
                                    )}
                                    {document.sale && (
                                        <Row
                                            label="Venta"
                                            value={
                                                can('sales.index.view') ? (
                                                    <Link href={route('sales.show', document.sale.id)} className="hover:underline">
                                                        {document.sale.number}
                                                    </Link>
                                                ) : (
                                                    document.sale.number
                                                )
                                            }
                                        />
                                    )}
                                    {document.emailed_at && <Row label="Enviado al correo" value={dateTime(document.emailed_at)} />}
                                    {document.status === 'pending' && document.next_attempt_at && <Row label="Próximo intento" value={dateTime(document.next_attempt_at)} />}
                                </dl>
                            </div>
                            {document.qr_image && <img src={document.qr_image} alt={`Código QR del ${codeName}`} className="size-28 shrink-0 rounded-control border border-[var(--line)] bg-white p-1" />}
                        </div>
                    </Card>

                    {(document.corrects || document.corrections.length > 0) && (
                        <Card>
                            {document.corrects && (
                                <p className="text-[0.8125rem]">
                                    Corrige{' '}
                                    <Link href={fiscalRoute('einvoicing.documents.show', document.corrects.id)} className="font-medium hover:underline">
                                        {document.corrects.type_short} {document.corrects.full_number ?? 'sin número'}
                                    </Link>
                                    {document.correction_label && <span className="text-[var(--muted)]"> · {document.correction_label}</span>}
                                    {document.correction_reason && <span className="block text-[var(--muted)]">{document.correction_reason}</span>}
                                </p>
                            )}
                            {document.corrections.length > 0 && (
                                <div className="text-[0.8125rem]">
                                    <p className="font-medium">Notas que lo corrigen</p>
                                    <ul className="mt-1 flex flex-col gap-1">
                                        {document.corrections.map((note) => (
                                            <li key={note.id} className="flex items-center gap-2">
                                                <Link href={fiscalRoute('einvoicing.documents.show', note.id)} className="hover:underline">
                                                    {note.type_short} {note.full_number ?? 'sin número'}
                                                </Link>
                                                <Badge tone={DOCUMENT_STATUS_TONE[note.status] ?? 'neutral'}>{note.status_label}</Badge>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </Card>
                    )}

                    <Card padded={false}>
                        <div className="p-[calc(1rem*var(--density))]">
                            <CardHeader title="Líneas" />
                        </div>
                        <Table name="einvoicing-lines">
                            <THead>
                                <TH>Artículo</TH>
                                <TH align="right">Cantidad</TH>
                                <TH align="right">Precio</TH>
                                <TH align="right">Descuento</TH>
                                <TH>Impuesto</TH>
                                <TH align="right">Total</TH>
                            </THead>
                            <TBody>
                                {document.lines.map((line) => (
                                    <TR key={line.line}>
                                        <TD>
                                            {line.description}
                                            <span className="block font-mono text-[0.75rem] text-[var(--muted)]">
                                                {line.code} · {line.unit_code}
                                            </span>
                                        </TD>
                                        <TD align="right" className="font-mono tabular">
                                            {number(line.quantity)}
                                        </TD>
                                        <TD align="right" className="font-mono tabular">
                                            {money(line.unit_price)}
                                        </TD>
                                        <TD align="right" className="font-mono tabular">
                                            {line.discount > 0 ? money(line.discount) : '—'}
                                        </TD>
                                        <TD>{line.tax_label}</TD>
                                        <TD align="right" className="font-mono tabular">
                                            {money(line.line_total)}
                                        </TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                        <dl className="grid gap-1 border-t border-[var(--line)] p-[calc(1rem*var(--density))] text-[0.8125rem]">
                            <Total label="Subtotal sin impuestos" value={document.subtotal} />
                            {document.discount_total > 0 && <Total label="Descuentos" value={document.discount_total} />}
                            {document.taxes.map((tax) => (
                                <Total key={tax.label} label={`${tax.label} sobre ${money(tax.base)}`} value={tax.amount} />
                            ))}
                            {document.rounding_total !== 0 && <Total label="Redondeo" value={document.rounding_total} />}
                            <Total label="Total" value={document.total} strong />
                        </dl>
                    </Card>

                    <Card padded={false}>
                        <div className="p-[calc(1rem*var(--density))]">
                            <CardHeader title="Bitácora" description="Cada envío y cada consulta al proveedor, con lo que respondió." />
                        </div>
                        {document.messages.length > 0 && (
                            <ul className="mx-[calc(1rem*var(--density))] mb-3 list-disc pl-5 text-[0.8125rem] text-[var(--muted)]">
                                {document.messages.map((message, index) => (
                                    <li key={index}>{message}</li>
                                ))}
                            </ul>
                        )}
                        <Table name="einvoicing-attempts">
                            <THead>
                                <TH>Fecha</TH>
                                <TH>Acción</TH>
                                <TH>Resultado</TH>
                                <TH>Mensaje</TH>
                            </THead>
                            <TBody>
                                {document.attempts_log.length === 0 ? (
                                    <TR>
                                        <TD className="text-[var(--muted)]">Todavía no hay intentos.</TD>
                                    </TR>
                                ) : (
                                    document.attempts_log.map((attempt) => (
                                        <TR key={attempt.id}>
                                            <TD>{dateTime(attempt.created_at)}</TD>
                                            <TD>
                                                {attempt.action_label}
                                                {attempt.user && <span className="block text-[0.75rem] text-[var(--muted)]">{attempt.user}</span>}
                                            </TD>
                                            <TD>
                                                <Badge tone={OUTCOME_TONE[attempt.outcome] ?? 'neutral'}>{attempt.outcome_label}</Badge>
                                            </TD>
                                            <TD className="text-[0.8125rem]">{attempt.message ?? '—'}</TD>
                                        </TR>
                                    ))
                                )}
                            </TBody>
                        </Table>
                    </Card>
                </div>

                <div className="flex flex-col gap-4">
                    <Card>
                        <CardHeader title="Emisor" />
                        <dl className="mt-3 grid gap-1 text-[0.8125rem]">
                            <p className="font-medium">{document.issuer.name ?? '—'}</p>
                            {document.issuer.tax_number && <p className="font-mono text-[0.75rem]">NIT {document.issuer.tax_number}</p>}
                            {document.issuer.address && <p className="text-[var(--muted)]">{document.issuer.address}</p>}
                            {document.issuer.municipality && <p className="text-[var(--muted)]">{document.issuer.municipality}</p>}
                            {document.issuer.software && <p className="text-[var(--muted)]">Software: {document.issuer.software}</p>}
                        </dl>
                    </Card>
                    <Card>
                        <CardHeader title="Adquirente" />
                        <div className="mt-3 grid gap-1 text-[0.8125rem]">
                            <p className="font-medium">{document.buyer.name ?? '—'}</p>
                            {document.buyer.document && <p className="font-mono text-[0.75rem]">{document.buyer.document}</p>}
                            {document.buyer.email && <p className="text-[var(--muted)]">{document.buyer.email}</p>}
                            {document.buyer.address && <p className="text-[var(--muted)]">{document.buyer.address}</p>}
                            {document.buyer.municipality && <p className="text-[var(--muted)]">{document.buyer.municipality}</p>}
                        </div>
                    </Card>
                    <Card>
                        <CardHeader title="Pagos" />
                        <ul className="mt-3 flex flex-col gap-1.5 text-[0.8125rem]">
                            {document.payments.length === 0 ? (
                                <li className="text-[var(--muted)]">Sin pagos.</li>
                            ) : (
                                document.payments.map((payment, index) => (
                                    <li key={index} className="flex justify-between gap-3">
                                        <span>
                                            {payment.name}
                                            {payment.means_label && <span className="block text-[0.75rem] text-[var(--muted)]">DIAN: {payment.means_label}</span>}
                                        </span>
                                        <span className="font-mono tabular">{money(payment.amount)}</span>
                                    </li>
                                ))
                            )}
                        </ul>
                    </Card>
                    {document.pos && (document.pos.register_name || document.pos.cashier) && (
                        <Card>
                            <CardHeader title="Caja" />
                            <div className="mt-3 grid gap-1 text-[0.8125rem] text-[var(--muted)]">
                                {document.pos.register_name && <p>{document.pos.register_name}</p>}
                                {document.pos.cashier && <p>Cajero: {document.pos.cashier}</p>}
                                {document.pos.seller && <p>Vendedor: {document.pos.seller}</p>}
                            </div>
                        </Card>
                    )}
                </div>
            </div>

            <Modal
                open={confirmRebuild}
                onClose={() => setConfirmRebuild(false)}
                title="Corregir y reenviar"
                description="Se rehacen el emisor, el adquirente y los códigos con los datos de hoy. Los montos y los pagos no cambian, y el número se conserva."
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setConfirmRebuild(false)}>
                            Cancelar
                        </Button>
                        <Button loading={busy} onClick={() => post('einvoicing.documents.rebuild')}>
                            Corregir y reenviar
                        </Button>
                    </>
                }
            >
                {rebuild === null ? (
                    <p className="text-[0.8125rem] text-[var(--muted)]">No se pudo calcular qué cambiaría.</p>
                ) : (
                    <div className="flex flex-col gap-3 text-[0.8125rem]">
                        {rebuild.changes.length === 0 ? (
                            <p className="text-[var(--muted)]">Con los datos de hoy no cambia nada: se volvería a enviar igual.</p>
                        ) : (
                            <ul className="flex flex-col gap-1.5">
                                {rebuild.changes.map((change) => (
                                    <li key={change.label}>
                                        <span className="font-medium">{change.label}:</span> <span className="text-[var(--muted)] line-through">{change.from ?? 'vacío'}</span> →{' '}
                                        <span>{change.to ?? 'vacío'}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {rebuild.problems.length > 0 && (
                            <div className="rounded-control border border-[var(--warn)]/40 bg-[var(--warn-soft)] px-3 py-2 text-[var(--warn)]">
                                Todavía falta: {rebuild.problems.join(' ')}
                            </div>
                        )}
                    </div>
                )}
            </Modal>
        </AppLayout>
    );
}

function Row({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="flex justify-between gap-3 sm:block">
            <dt className="text-[var(--muted)]">{label}</dt>
            <dd>{value}</dd>
        </div>
    );
}

function Total({ label, value, strong }: { label: string; value: number; strong?: boolean }) {
    return (
        <div className={`flex justify-between gap-3 ${strong ? 'text-[0.9375rem] font-semibold' : ''}`}>
            <dt className={strong ? '' : 'text-[var(--muted)]'}>{label}</dt>
            <dd className="font-mono tabular">{money(value)}</dd>
        </div>
    );
}
