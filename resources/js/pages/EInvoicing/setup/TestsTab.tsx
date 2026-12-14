import { Link, useForm } from '@inertiajs/react';
import { FilePdfIcon, PaperPlaneTiltIcon } from '@phosphor-icons/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Select } from '@/components/ui/Field';
import { Badge } from '@/components/ui/Misc';
import { EmptyState, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import { DOCUMENT_STATUS_TONE, fiscalRoute } from '@/lib/einvoicing';
import { dateTime, money } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { Catalog, TestsData } from './types';

const NOTES = ['credit_note', 'pos_adjustment'];
/** Qué documento puede corregir cada nota. */
const NOTE_SOURCE: Record<string, string> = { credit_note: 'invoice', pos_adjustment: 'pos' };

/**
 * Pestaña «Pruebas»: documentos al ambiente de pruebas del proveedor. Sirve en preparación y con el
 * módulo activo, siempre con una cuenta de pruebas: nada de esto tiene validez fiscal.
 */
export default function TestsTab({ tests, catalog }: { tests: TestsData; catalog: Catalog }) {
    const { can } = usePermission();
    const canDownload = can('einvoicing.documents.download');
    const form = useForm({
        account_id: tests.accounts.find((account) => account.is_current)?.value ?? tests.accounts[0]?.value ?? '',
        document_type: 'pos',
        sale_id: '',
        corrects_id: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const isNote = NOTES.includes(form.data.document_type);
    const correctable = tests.accepted.filter((item) => item.document_type === NOTE_SOURCE[form.data.document_type]);
    const latest = tests.recent[0];

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(fiscalRoute('einvoicing.tests.store'), { preserveScroll: true });
    };

    if (tests.accounts.length === 0) {
        return (
            <Card>
                <EmptyState
                    icon={<PaperPlaneTiltIcon size={24} />}
                    title="Falta una cuenta de pruebas"
                    description="Conecta en la pestaña Proveedor una cuenta en el ambiente de pruebas. Las pruebas nunca salen por la cuenta de producción."
                />
            </Card>
        );
    }

    return (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <Card>
                <CardHeader title="Enviar una prueba" description="El documento va al ambiente de pruebas del proveedor. No tiene validez fiscal ni toca tus ventas." />
                <form onSubmit={submit} className="mt-4 flex flex-col gap-3">
                    <Select
                        label="Cuenta de pruebas"
                        required
                        options={tests.accounts}
                        value={form.data.account_id}
                        onChange={(event) => form.setData('account_id', event.target.value)}
                        error={errors.account_id}
                    />
                    <Select
                        label="Documento"
                        required
                        options={catalog.document_types}
                        value={form.data.document_type}
                        onChange={(event) => form.setData((current) => ({ ...current, document_type: event.target.value, corrects_id: '' }))}
                        error={errors.document_type}
                    />
                    {isNote ? (
                        <Select
                            label="Prueba aceptada que corrige"
                            required
                            options={correctable}
                            placeholder={correctable.length === 0 ? 'Primero envía y acepta una prueba de ese tipo' : 'Elige una'}
                            value={form.data.corrects_id}
                            onChange={(event) => form.setData('corrects_id', event.target.value)}
                            error={errors.corrects_id}
                        />
                    ) : (
                        <Select
                            label="Venta"
                            options={tests.sales}
                            placeholder="Venta de ejemplo"
                            value={form.data.sale_id}
                            onChange={(event) => form.setData('sale_id', event.target.value)}
                            error={errors.sale_id}
                            hint="Con una venta real se prueba con tus artículos y medios de pago. La de ejemplo trae un artículo con IVA del 19 %."
                        />
                    )}
                    {errors.account && <p className="text-[0.75rem] font-medium text-[var(--danger)]">{errors.account}</p>}
                    <Button type="submit" className="self-start" loading={form.processing} icon={<PaperPlaneTiltIcon size={16} />}>
                        Enviar prueba
                    </Button>
                </form>
            </Card>

            <Card>
                <CardHeader title="Último resultado" />
                {latest ? (
                    <div className="mt-3 flex flex-col gap-2 text-[0.8125rem]">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-semibold">
                                {latest.type_short} {latest.number_or_pending}
                            </span>
                            <Badge tone={DOCUMENT_STATUS_TONE[latest.status] ?? 'neutral'}>{latest.status_label}</Badge>
                        </div>
                        {latest.cufe && (
                            <p className="break-all font-mono text-[0.75rem] text-[var(--muted)]">
                                {latest.document_type === 'invoice' ? 'CUFE' : 'CUDE'}: {latest.cufe}
                            </p>
                        )}
                        {latest.last_error && <p className="text-[var(--danger)]">{latest.last_error}</p>}
                        <div className="mt-1 flex flex-wrap gap-2">
                            {can('einvoicing.documents.view') && (
                                <Link href={fiscalRoute('einvoicing.documents.show', latest.id)} className="font-medium text-[var(--accent)] hover:underline">
                                    Ver el detalle y los mensajes
                                </Link>
                            )}
                            {canDownload && latest.has_pdf && (
                                <a href={fiscalRoute('einvoicing.documents.download', { document: latest.id, format: 'pdf' })} className="inline-flex items-center gap-1 font-medium text-[var(--accent)] hover:underline">
                                    <FilePdfIcon size={14} /> PDF
                                </a>
                            )}
                        </div>
                    </div>
                ) : (
                    <p className="mt-3 text-[0.8125rem] text-[var(--muted)]">Todavía no has enviado pruebas.</p>
                )}
            </Card>

            {tests.recent.length > 0 && (
                <Card padded={false} className="lg:col-span-2">
                    <div className="p-[calc(1rem*var(--density))]">
                        <CardHeader title="Últimas pruebas" />
                    </div>
                    <Table name="einvoicing-tests">
                        <THead>
                            <TH>Documento</TH>
                            <TH>Estado</TH>
                            <TH align="right">Total</TH>
                            <TH>Fecha</TH>
                        </THead>
                        <TBody>
                            {tests.recent.map((row) => (
                                <TR key={row.id}>
                                    <TD>
                                        {can('einvoicing.documents.view') ? (
                                            <Link href={fiscalRoute('einvoicing.documents.show', row.id)} className="font-medium hover:underline">
                                                {row.type_short} {row.number_or_pending}
                                            </Link>
                                        ) : (
                                            <span className="font-medium">
                                                {row.type_short} {row.number_or_pending}
                                            </span>
                                        )}
                                    </TD>
                                    <TD>
                                        <Badge tone={DOCUMENT_STATUS_TONE[row.status] ?? 'neutral'}>{row.status_label}</Badge>
                                    </TD>
                                    <TD align="right" className="font-mono tabular">
                                        {money(row.total)}
                                    </TD>
                                    <TD>{dateTime(row.issued_at)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            )}
        </div>
    );
}
