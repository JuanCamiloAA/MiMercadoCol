import { router, useForm } from '@inertiajs/react';
import { ArrowsClockwiseIcon, PencilSimpleIcon, PlusIcon } from '@phosphor-icons/react';
import { type FormEvent, useEffect, useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Checkbox, Input, Select } from '@/components/ui/Field';
import { Badge } from '@/components/ui/Misc';
import { Modal } from '@/components/ui/Modal';
import { EmptyState, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import { fiscalRoute, isPlatformIssuer } from '@/lib/einvoicing';
import { date, number } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { Catalog, NumberingRange, Option, SetupProps } from './types';

interface Props {
    ranges: NumberingRange[];
    catalog: Catalog;
    stores: SetupProps['stores'];
    registers: SetupProps['registers'];
    numbering: SetupProps['numbering'];
}

/**
 * Pestaña «Numeración»: las resoluciones de la DIAN. Una numeración se busca de lo más puntual a lo
 * más general: la de la caja, la de la sede y la de la empresa.
 */
export default function NumberingTab({ ranges, catalog, stores, registers, numbering }: Props) {
    const { can } = usePermission();
    const canEdit = can('einvoicing.setup.edit');
    const [editing, setEditing] = useState<NumberingRange | 'new' | null>(null);

    return (
        <div className="flex flex-col gap-4">
            {numbering.own_numbering && (
                <div className="rounded-card border border-[var(--line)] bg-[var(--surface-2)] px-4 py-3 text-[0.8125rem]">
                    Tu proveedor pone el número de cada documento en producción: no hace falta cargar numeración para producción.
                </div>
            )}

            <Card padded={false}>
                <div className="flex flex-wrap items-start justify-between gap-3 p-[calc(1rem*var(--density))]">
                    <CardHeader title="Numeraciones" description="Las resoluciones que te autorizó la DIAN, una por tipo de documento y ambiente." />
                    {canEdit && (
                        <div className="flex flex-wrap gap-2">
                            {numbering.sync && (
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    icon={<ArrowsClockwiseIcon size={14} />}
                                    onClick={() => router.post(fiscalRoute('einvoicing.ranges.sync'), { environment: 'production' }, { preserveScroll: true })}
                                >
                                    Traer del proveedor
                                </Button>
                            )}
                            <Button size="sm" icon={<PlusIcon size={14} />} onClick={() => setEditing('new')}>
                                Agregar numeración
                            </Button>
                        </div>
                    )}
                </div>

                {ranges.length === 0 ? (
                    <EmptyState title="No hay numeraciones" description="Agrega la resolución de tu documento POS y la de factura, en pruebas y en producción." />
                ) : (
                    <Table name="einvoicing-ranges">
                        <THead>
                            <TH>Documento</TH>
                            <TH>Alcance</TH>
                            <TH>Resolución</TH>
                            <TH>Rango</TH>
                            <TH align="right">Usados</TH>
                            <TH>Vigencia</TH>
                            <TH>Estado</TH>
                            {canEdit && <TH align="right">Acciones</TH>}
                        </THead>
                        <TBody>
                            {ranges.map((range) => (
                                <TR key={range.id}>
                                    <TD>
                                        <span className="font-medium">{range.type_label}</span>
                                        <span className="block text-[0.75rem] text-[var(--muted)]">{range.environment_label}</span>
                                    </TD>
                                    <TD>{range.reach_label}</TD>
                                    <TD>
                                        {range.resolution_number || '—'}
                                        {range.resolution_date && <span className="block text-[0.75rem] text-[var(--muted)]">{date(range.resolution_date)}</span>}
                                    </TD>
                                    <TD className="font-mono text-[0.8125rem]">
                                        {range.prefix}
                                        {range.from_number} – {range.prefix}
                                        {range.to_number}
                                    </TD>
                                    <TD align="right" className="font-mono tabular">
                                        {number(range.used)}
                                        <span className="block text-[0.75rem] text-[var(--muted)]">quedan {number(range.remaining)}</span>
                                    </TD>
                                    <TD>
                                        {range.valid_from ? date(range.valid_from) : '—'} a {range.valid_to ? date(range.valid_to) : '—'}
                                    </TD>
                                    <TD>
                                        <div className="flex flex-wrap gap-1">
                                            {!range.is_active ? (
                                                <Badge>Inactiva</Badge>
                                            ) : range.remaining === 0 ? (
                                                <Badge tone="danger">Agotada</Badge>
                                            ) : !range.is_valid ? (
                                                <Badge tone="danger">Fuera de vigencia</Badge>
                                            ) : (
                                                <Badge tone="accent">Vigente</Badge>
                                            )}
                                            {range.is_active && range.running_low && range.remaining > 0 && <Badge tone="warn">Por agotarse</Badge>}
                                            {range.is_active && range.expires_soon && <Badge tone="warn">Por vencer</Badge>}
                                        </div>
                                    </TD>
                                    {canEdit && (
                                        <TD align="right">
                                            <Button size="sm" variant="ghost" icon={<PencilSimpleIcon size={14} />} onClick={() => setEditing(range)}>
                                                Editar
                                            </Button>
                                        </TD>
                                    )}
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>

            {canEdit && <RangeModal range={editing} onClose={() => setEditing(null)} catalog={catalog} stores={stores} registers={registers} />}
        </div>
    );
}

function RangeModal({
    range,
    onClose,
    catalog,
    stores,
    registers,
}: {
    range: NumberingRange | 'new' | null;
    onClose: () => void;
    catalog: Catalog;
    stores: SetupProps['stores'];
    registers: (Option & { store_id: string })[];
}) {
    const editing = range !== null && range !== 'new' ? range : null;
    const form = useForm({
        environment: 'production',
        document_type: 'pos',
        store_id: '',
        register_id: '',
        resolution_number: '',
        resolution_date: '',
        prefix: '',
        from_number: '1',
        to_number: '',
        valid_from: '',
        valid_to: '',
        technical_key: '',
        is_active: true as boolean,
    });
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (range === null) {
            return;
        }

        form.clearErrors();
        form.setData(
            editing
                ? {
                      environment: editing.environment,
                      document_type: editing.document_type,
                      store_id: editing.store_id ? String(editing.store_id) : '',
                      register_id: editing.register_id ? String(editing.register_id) : '',
                      resolution_number: editing.resolution_number ?? '',
                      resolution_date: editing.resolution_date ?? '',
                      prefix: editing.prefix,
                      from_number: String(editing.from_number),
                      to_number: String(editing.to_number),
                      valid_from: editing.valid_from ?? '',
                      valid_to: editing.valid_to ?? '',
                      technical_key: '',
                      is_active: editing.is_active,
                  }
                : {
                      environment: 'production',
                      document_type: 'pos',
                      store_id: '',
                      register_id: '',
                      resolution_number: '',
                      resolution_date: '',
                      prefix: '',
                      from_number: '1',
                      to_number: '',
                      valid_from: '',
                      valid_to: '',
                      technical_key: '',
                      is_active: true,
                  },
        );
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [range]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (editing) {
            form.put(fiscalRoute('einvoicing.ranges.update', editing.id), { preserveScroll: true, onSuccess: () => onClose() });
        } else {
            form.post(fiscalRoute('einvoicing.ranges.store'), { preserveScroll: true, onSuccess: () => onClose() });
        }
    };

    const used = editing?.has_documents ?? false;
    const registerOptions = form.data.store_id ? registers.filter((register) => register.store_id === form.data.store_id) : registers;

    return (
        <Modal
            open={range !== null}
            onClose={onClose}
            title={editing ? 'Editar numeración' : 'Agregar numeración'}
            description="Copia los datos tal cual de la resolución de la DIAN (o del portal de tu proveedor)."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" form="fiscal-range-form" loading={form.processing}>
                        Guardar
                    </Button>
                </>
            }
        >
            <form id="fiscal-range-form" onSubmit={submit} className="grid gap-3 sm:grid-cols-2" autoComplete="off">
                <Select
                    label="Documento"
                    required
                    options={catalog.document_types}
                    value={form.data.document_type}
                    onChange={(event) => form.setData('document_type', event.target.value)}
                    error={errors.document_type}
                    disabled={used}
                />
                <Select
                    label="Ambiente"
                    required
                    options={catalog.environments}
                    value={form.data.environment}
                    onChange={(event) => form.setData('environment', event.target.value)}
                    error={errors.environment}
                    disabled={used}
                />
                {/* La plataforma como emisor no tiene sedes ni cajas: su numeración es de toda ella. */}
                {!isPlatformIssuer() && (
                    <>
                        <Select
                            label="Sede"
                            options={stores}
                            placeholder="Toda la empresa"
                            value={form.data.store_id}
                            onChange={(event) => form.setData((current) => ({ ...current, store_id: event.target.value, register_id: '' }))}
                            error={errors.store_id}
                            hint="Déjala vacía si la numeración es de toda la empresa."
                        />
                        <Select
                            label="Caja"
                            options={registerOptions}
                            placeholder="Todas"
                            value={form.data.register_id}
                            onChange={(event) => form.setData('register_id', event.target.value)}
                            error={errors.register_id}
                            hint="Solo si la resolución es de una caja."
                        />
                    </>
                )}
                <Input
                    label="Número de resolución"
                    maxLength={40}
                    value={form.data.resolution_number}
                    onChange={(event) => form.setData('resolution_number', event.target.value)}
                    error={errors.resolution_number}
                />
                <Input label="Fecha de la resolución" type="date" value={form.data.resolution_date} onChange={(event) => form.setData('resolution_date', event.target.value)} error={errors.resolution_date} />
                <Input
                    label="Prefijo"
                    maxLength={10}
                    value={form.data.prefix}
                    onChange={(event) => form.setData('prefix', event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))}
                    error={errors.prefix}
                    disabled={used}
                />
                <div className="grid grid-cols-2 gap-2">
                    <Input
                        label="Desde"
                        required
                        inputMode="numeric"
                        value={form.data.from_number}
                        onChange={(event) => form.setData('from_number', event.target.value.replace(/\D/g, ''))}
                        error={errors.from_number}
                        disabled={used}
                    />
                    <Input
                        label="Hasta"
                        required
                        inputMode="numeric"
                        value={form.data.to_number}
                        onChange={(event) => form.setData('to_number', event.target.value.replace(/\D/g, ''))}
                        error={errors.to_number}
                    />
                </div>
                <Input label="Vigente desde" type="date" value={form.data.valid_from} onChange={(event) => form.setData('valid_from', event.target.value)} error={errors.valid_from} />
                <Input label="Vigente hasta" type="date" value={form.data.valid_to} onChange={(event) => form.setData('valid_to', event.target.value)} error={errors.valid_to} />
                <div className="sm:col-span-2">
                    <Input
                        label="Clave técnica"
                        type="password"
                        autoComplete="off"
                        value={form.data.technical_key}
                        onChange={(event) => form.setData('technical_key', event.target.value)}
                        error={errors.technical_key}
                        placeholder={editing?.has_technical_key ? 'Guardada. Escribe solo para reemplazarla.' : undefined}
                        hint="Solo si tu proveedor la pide. Se guarda cifrada."
                    />
                </div>
                <div className="sm:col-span-2">
                    <Checkbox label="Activa" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} />
                    {used && <p className="mt-2 text-[0.75rem] text-[var(--muted)]">Esta numeración ya se usó: el documento, el prefijo y el inicio no cambian. Si ya no sirve, desactívala.</p>}
                </div>
            </form>
        </Modal>
    );
}
