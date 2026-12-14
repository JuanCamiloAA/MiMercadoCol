import { useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Input, Select } from '@/components/ui/Field';
import { Badge } from '@/components/ui/Misc';
import { fiscalRoute } from '@/lib/einvoicing';
import { usePermission } from '@/lib/permissions';
import type { MappingGroup } from './types';

/**
 * Pestaña «Equivalencias»: lo de la empresa (medios de pago, sedes, cajas…) contra los códigos del
 * proveedor. Solo existe si el conector en uso las pide.
 */
export default function MappingsTab({ mappings }: { mappings: MappingGroup[] }) {
    const [accountId, setAccountId] = useState(mappings[0]?.account_id ?? 0);
    const group = mappings.find((item) => item.account_id === accountId) ?? mappings[0];

    if (!group) {
        return null;
    }

    return (
        <div className="flex flex-col gap-4">
            {mappings.length > 1 && (
                <div className="max-w-sm">
                    <Select
                        label="Cuenta"
                        options={mappings.map((item) => ({ value: item.account_id, label: item.account_label }))}
                        value={accountId}
                        onChange={(event) => setAccountId(Number(event.target.value))}
                    />
                </div>
            )}
            <MappingForm key={group.account_id} group={group} />
        </div>
    );
}

function MappingForm({ group }: { group: MappingGroup }) {
    const { can } = usePermission();
    const canEdit = can('einvoicing.setup.edit');
    const initial: Record<string, Record<string, string>> = {};

    group.types.forEach((type) => {
        initial[type.type] = Object.fromEntries(type.items.map((item) => [item.key, item.value ?? '']));
    });

    const form = useForm({ account_id: group.account_id, mappings: initial });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(fiscalRoute('einvoicing.mappings.update'), { preserveScroll: true });
    };

    const set = (type: string, key: string, value: string) => form.setData('mappings', { ...form.data.mappings, [type]: { ...form.data.mappings[type], [key]: value } });

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            {group.types.map((type) => {
                const missing = type.required ? type.items.filter((item) => (form.data.mappings[type.type]?.[item.key] ?? '') === '').length : 0;

                return (
                    <Card key={type.type}>
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <CardHeader title={type.label} description={type.required ? 'El proveedor las pide todas.' : 'Opcionales.'} />
                            {missing > 0 && <Badge tone="warn">Faltan {missing}</Badge>}
                        </div>
                        <div className="mt-4 grid gap-3 md:grid-cols-2">
                            {type.items.map((item) =>
                                type.options.length > 0 ? (
                                    <Select
                                        key={item.key}
                                        label={item.label}
                                        options={type.options}
                                        placeholder="Sin asignar"
                                        value={form.data.mappings[type.type]?.[item.key] ?? ''}
                                        onChange={(event) => set(type.type, item.key, event.target.value)}
                                        disabled={!canEdit}
                                    />
                                ) : (
                                    <Input
                                        key={item.key}
                                        label={item.label}
                                        maxLength={120}
                                        value={form.data.mappings[type.type]?.[item.key] ?? ''}
                                        onChange={(event) => set(type.type, item.key, event.target.value)}
                                        placeholder="Código en el proveedor"
                                        disabled={!canEdit}
                                    />
                                ),
                            )}
                        </div>
                    </Card>
                );
            })}
            {(form.errors as Record<string, string | undefined>).mappings && (
                <p className="text-[0.75rem] font-medium text-[var(--danger)]">{(form.errors as Record<string, string | undefined>).mappings}</p>
            )}
            {canEdit && (
                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing}>
                        Guardar equivalencias
                    </Button>
                </div>
            )}
        </form>
    );
}
