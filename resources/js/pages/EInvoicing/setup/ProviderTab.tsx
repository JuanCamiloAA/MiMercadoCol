import { router, useForm } from '@inertiajs/react';
import { ArrowsClockwiseIcon, CheckCircleIcon, CopyIcon, PencilSimpleIcon, PlugIcon, PlusIcon, TrashIcon, WarningCircleIcon } from '@phosphor-icons/react';
import { type FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Checkbox, Input, Select } from '@/components/ui/Field';
import { Badge } from '@/components/ui/Misc';
import { ConfirmDialog, Modal } from '@/components/ui/Modal';
import { EmptyState } from '@/components/ui/Table';
import { fiscalRoute } from '@/lib/einvoicing';
import { dateTime } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { Catalog, ProviderAccount, ProviderField, ProviderInfo } from './types';

interface Props {
    providers: ProviderInfo[];
    accounts: ProviderAccount[];
    catalog: Catalog;
    capabilityLabels: Record<string, string>;
}

/**
 * Pestaña «Proveedor»: los conectores que permite la plataforma y las cuentas de la empresa. Una en
 * uso por ambiente. Las llaves secretas se ven enmascaradas y solo se reemplazan.
 */
export default function ProviderTab({ providers, accounts, catalog, capabilityLabels }: Props) {
    const { can } = usePermission();
    const canConnect = can('einvoicing.setup.connect');
    const canTest = can('einvoicing.setup.test');
    const [connecting, setConnecting] = useState<ProviderInfo | null>(null);
    const [editing, setEditing] = useState<ProviderAccount | null>(null);
    const [rotating, setRotating] = useState<ProviderAccount | null>(null);
    const [deleting, setDeleting] = useState<ProviderAccount | null>(null);

    return (
        <div className="flex flex-col gap-4">
            <Card>
                <CardHeader title="Proveedores disponibles" description="Tu proveedor tecnológico valida cada documento con la DIAN. Elige el tuyo y conecta tu cuenta." />
                {providers.length === 0 ? (
                    <p className="mt-3 text-[0.8125rem] text-[var(--muted)]">La plataforma todavía no tiene proveedores disponibles.</p>
                ) : (
                    <div className="mt-4 grid gap-3 md:grid-cols-2">
                        {providers.map((provider) => (
                            <div key={provider.provider} className="flex flex-col rounded-card border border-[var(--line)] p-4">
                                <div className="flex items-start justify-between gap-2">
                                    <h3 className="text-[0.9375rem] font-semibold">{provider.label}</h3>
                                    {provider.testing_only && <Badge tone="info">Solo pruebas</Badge>}
                                </div>
                                <p className="mt-1 flex-1 text-[0.8125rem] leading-relaxed text-[var(--muted)]">{provider.description}</p>
                                <div className="mt-3 flex flex-wrap gap-1.5">
                                    {provider.capabilities.map((capability) => (
                                        <Badge key={capability}>{capabilityLabels[capability] ?? capability}</Badge>
                                    ))}
                                </div>
                                {canConnect && (
                                    <Button className="mt-3 self-start" size="sm" variant="secondary" icon={<PlusIcon size={14} />} onClick={() => setConnecting(provider)}>
                                        Conectar
                                    </Button>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </Card>

            {accounts.length === 0 ? (
                <Card>
                    <EmptyState icon={<PlugIcon size={24} />} title="No hay cuentas conectadas" description="Conecta primero una cuenta de pruebas, envía tus documentos de prueba y luego la de producción." />
                </Card>
            ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                    {accounts.map((account) => (
                        <Card key={account.id}>
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <h3 className="text-[1rem] font-semibold">{account.label || account.provider_label}</h3>
                                    <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                        <Badge>{account.provider_label}</Badge>
                                        <Badge tone={account.environment === 'production' ? 'accent' : 'info'}>{account.environment_label}</Badge>
                                        {account.is_current && <Badge tone="accent">En uso</Badge>}
                                        {!account.provider_enabled && <Badge tone="danger">Apagado por la plataforma</Badge>}
                                    </div>
                                </div>
                                {account.documents_count > 0 && (
                                    <span className="text-[0.75rem] text-[var(--muted)]">
                                        {account.documents_count} documento{account.documents_count === 1 ? '' : 's'}
                                    </span>
                                )}
                            </div>

                            <dl className="mt-4 grid gap-1.5 text-[0.8125rem]">
                                {Object.entries(account.public_fields).map(([key, value]) => (
                                    <div key={key} className="flex justify-between gap-3">
                                        <dt className="text-[var(--muted)]">{fieldFor(providers, account.provider, key)?.label ?? key}</dt>
                                        <dd className="truncate font-mono text-[0.75rem]">{displayValue(fieldFor(providers, account.provider, key), value)}</dd>
                                    </div>
                                ))}
                                {Object.entries(account.secret_fields).map(([key, value]) => (
                                    <div key={key} className="flex justify-between gap-3">
                                        <dt className="text-[var(--muted)]">{fieldFor(providers, account.provider, key)?.label ?? key}</dt>
                                        <dd className="font-mono text-[0.75rem]">{value}</dd>
                                    </div>
                                ))}
                            </dl>

                            {account.capabilities.includes('webhook') && (
                                <div className="mt-4 rounded-control border border-[var(--line)] bg-[var(--surface-2)] p-3">
                                    <p className="text-[0.75rem] font-semibold uppercase tracking-wide text-[var(--muted)]">URL del webhook</p>
                                    <div className="mt-1 flex items-center gap-2">
                                        <code className="min-w-0 flex-1 truncate font-mono text-[0.75rem]">{account.webhook_url}</code>
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            icon={<CopyIcon size={14} />}
                                            onClick={() => void navigator.clipboard?.writeText(account.webhook_url).then(() => toast.success('URL copiada.'))}
                                        >
                                            Copiar
                                        </Button>
                                    </div>
                                    {account.webhook_instructions && <p className="mt-1.5 text-[0.75rem] text-[var(--muted)]">{account.webhook_instructions}</p>}
                                </div>
                            )}

                            <p className="mt-3 flex items-center gap-1.5 text-[0.75rem]">
                                {account.verified_at ? (
                                    <>
                                        <CheckCircleIcon size={14} weight="fill" className="text-[var(--accent)]" />
                                        <span className="text-[var(--muted)]">Conexión probada el {dateTime(account.verified_at)}</span>
                                    </>
                                ) : account.last_error ? (
                                    <>
                                        <WarningCircleIcon size={14} weight="fill" className="text-[var(--danger)]" />
                                        <span className="text-[var(--danger)]">{account.last_error}</span>
                                    </>
                                ) : (
                                    <span className="text-[var(--muted)]">Todavía no se ha probado la conexión.</span>
                                )}
                            </p>

                            <div className="mt-4 flex flex-wrap gap-2">
                                {canTest && (
                                    <Button size="sm" variant="secondary" onClick={() => router.post(fiscalRoute('einvoicing.accounts.test', account.id), {}, { preserveScroll: true })}>
                                        Probar conexión
                                    </Button>
                                )}
                                {canConnect && (
                                    <>
                                        {!account.is_current && account.verified_at && account.provider_enabled && (
                                            <Button size="sm" onClick={() => router.post(fiscalRoute('einvoicing.accounts.use', account.id), {}, { preserveScroll: true })}>
                                                Usar esta cuenta
                                            </Button>
                                        )}
                                        <Button size="sm" variant="secondary" icon={<PencilSimpleIcon size={14} />} onClick={() => setEditing(account)}>
                                            Cambiar llaves
                                        </Button>
                                        {account.capabilities.includes('webhook') && (
                                            <Button size="sm" variant="secondary" icon={<ArrowsClockwiseIcon size={14} />} onClick={() => setRotating(account)}>
                                                Rotar token
                                            </Button>
                                        )}
                                        {account.documents_count === 0 && (
                                            <Button size="sm" variant="ghost" icon={<TrashIcon size={14} />} onClick={() => setDeleting(account)}>
                                                Borrar
                                            </Button>
                                        )}
                                    </>
                                )}
                            </div>
                        </Card>
                    ))}
                </div>
            )}

            {canConnect && (
                <>
                    <ConnectModal provider={connecting} onClose={() => setConnecting(null)} environments={catalog.environments} />
                    <EditKeysModal account={editing} onClose={() => setEditing(null)} fields={providers.find((item) => item.provider === editing?.provider)?.fields ?? []} />
                    <ConfirmDialog
                        open={rotating !== null}
                        onClose={() => setRotating(null)}
                        onConfirm={() => rotating && router.post(fiscalRoute('einvoicing.accounts.rotate', rotating.id), {}, { preserveScroll: true, onSuccess: () => setRotating(null) })}
                        title="Rotar el token del webhook"
                        message="La URL actual deja de funcionar en el acto. Tendrás que darle la nueva a tu proveedor, o sus avisos no llegarán (el sistema igual consulta cada minuto)."
                        confirmLabel="Rotarlo"
                    />
                    <ConfirmDialog
                        open={deleting !== null}
                        onClose={() => setDeleting(null)}
                        onConfirm={() => deleting && router.delete(fiscalRoute('einvoicing.accounts.destroy', deleting.id), { preserveScroll: true, onSuccess: () => setDeleting(null) })}
                        title="Borrar la cuenta"
                        message="Se borran sus llaves y sus equivalencias. Una cuenta que ya emitió documentos no se borra."
                        confirmLabel="Borrarla"
                    />
                </>
            )}
        </div>
    );
}

function fieldFor(providers: ProviderInfo[], provider: string, key: string): ProviderField | undefined {
    return providers.find((item) => item.provider === provider)?.fields.find((field) => field.key === key);
}

function displayValue(field: ProviderField | undefined, value: string): string {
    if (field?.boolean) {
        return value === '1' ? 'Sí' : 'No';
    }

    return field?.options?.[value] ?? value;
}

function ProviderFields({
    fields,
    values,
    onChange,
    errors,
    secrets,
}: {
    fields: ProviderField[];
    values: Record<string, string>;
    onChange: (key: string, value: string) => void;
    errors: Record<string, string | undefined>;
    secrets?: Record<string, string>;
}) {
    return (
        <>
            {fields.map((field) =>
                field.boolean ? (
                    <Checkbox
                        key={field.key}
                        label={field.label}
                        hint={field.hint}
                        checked={values[field.key] === '1'}
                        onChange={(event) => onChange(field.key, event.target.checked ? '1' : '0')}
                    />
                ) : field.options ? (
                    <Select
                        key={field.key}
                        label={field.label}
                        required={field.required}
                        options={Object.entries(field.options).map(([value, label]) => ({ value, label }))}
                        placeholder="Elige una opción"
                        value={values[field.key] ?? ''}
                        onChange={(event) => onChange(field.key, event.target.value)}
                        error={errors[`fields.${field.key}`]}
                        hint={field.hint}
                    />
                ) : (
                    <Input
                        key={field.key}
                        label={field.label}
                        required={field.required && (!field.secret || !secrets)}
                        type={field.secret ? 'password' : 'text'}
                        autoComplete="off"
                        value={values[field.key] ?? ''}
                        placeholder={
                            field.secret && secrets ? (secrets[field.key] ? `Guardada (${secrets[field.key]}). Escribe solo para reemplazarla.` : 'Sin guardar') : undefined
                        }
                        onChange={(event) => onChange(field.key, event.target.value)}
                        error={errors[`fields.${field.key}`]}
                        hint={field.hint}
                    />
                ),
            )}
        </>
    );
}

function ConnectModal({ provider, onClose, environments }: { provider: ProviderInfo | null; onClose: () => void; environments: { value: string; label: string }[] }) {
    const form = useForm({ provider: '', environment: 'testing', label: '', fields: {} as Record<string, string> });
    const errors = form.errors as Record<string, string | undefined>;
    const options = provider?.testing_only ? environments.filter((item) => item.value === 'testing') : environments;

    useEffect(() => {
        if (provider) {
            form.setData({ provider: provider.provider, environment: 'testing', label: '', fields: {} });
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [provider?.provider]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(fiscalRoute('einvoicing.accounts.store'), { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal
            open={provider !== null}
            onClose={onClose}
            title={`Conectar ${provider?.label ?? ''}`}
            description="Las llaves te las da tu proveedor. Las secretas se guardan cifradas y no se vuelven a mostrar."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" form="fiscal-connect-form" loading={form.processing}>
                        Guardar
                    </Button>
                </>
            }
        >
            <form id="fiscal-connect-form" onSubmit={submit} className="flex flex-col gap-3" autoComplete="off">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Select label="Ambiente" required options={options} value={form.data.environment} onChange={(event) => form.setData('environment', event.target.value)} error={errors.environment} />
                    <Input label="Nombre (opcional)" maxLength={80} value={form.data.label} onChange={(event) => form.setData('label', event.target.value)} error={errors.label} />
                </div>
                {errors.provider && <p className="text-[0.75rem] font-medium text-[var(--danger)]">{errors.provider}</p>}
                <ProviderFields
                    fields={provider?.fields ?? []}
                    values={form.data.fields}
                    errors={errors}
                    onChange={(key, value) => form.setData('fields', { ...form.data.fields, [key]: value })}
                />
            </form>
        </Modal>
    );
}

function EditKeysModal({ account, onClose, fields }: { account: ProviderAccount | null; onClose: () => void; fields: ProviderField[] }) {
    const form = useForm({ label: '', fields: {} as Record<string, string> });
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (account) {
            // Lo público se ve y se edita; lo secreto empieza vacío y vacío es «no lo cambio».
            form.setData({ label: account.label ?? '', fields: { ...account.public_fields } });
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [account?.id]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (account) {
            form.put(fiscalRoute('einvoicing.accounts.update', account.id), { preserveScroll: true, onSuccess: () => onClose() });
        }
    };

    return (
        <Modal
            open={account !== null}
            onClose={onClose}
            title="Cambiar llaves"
            description="Una llave secreta vacía se conserva. Al guardar hay que volver a probar la conexión."
            size="lg"
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" form="fiscal-edit-form" loading={form.processing}>
                        Guardar
                    </Button>
                </>
            }
        >
            <form id="fiscal-edit-form" onSubmit={submit} className="flex flex-col gap-3" autoComplete="off">
                <Input label="Nombre (opcional)" maxLength={80} value={form.data.label} onChange={(event) => form.setData('label', event.target.value)} error={errors.label} />
                <ProviderFields
                    fields={fields}
                    values={form.data.fields}
                    errors={errors}
                    secrets={account?.secret_fields ?? {}}
                    onChange={(key, value) => form.setData('fields', { ...form.data.fields, [key]: value })}
                />
            </form>
        </Modal>
    );
}
