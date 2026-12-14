import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Checkbox, Input } from '@/components/ui/Field';
import { Badge, PageHeader } from '@/components/ui/Misc';
import { EmptyState, TBody, TD, TH, THead, TR, Table } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import EInvoicingTabs from '@/pages/EInvoicing/components/EInvoicingTabs';
import { MODULE_STATUS_TONE } from '@/lib/einvoicing';
import { date, money } from '@/lib/format';
import { usePermission } from '@/lib/permissions';

interface Provider {
    provider: string;
    label: string;
    description: string;
    capabilities: string[];
    enabled: boolean;
    testing_only: boolean;
    accounts: number;
    accounts_current: number;
}

interface CompanyRow {
    id: number;
    name: string;
    status: 'off' | 'setup' | 'live';
    status_label: string;
    live_since: string | null;
    provider: string | null;
    problems: number;
}

interface Props {
    providers: Provider[];
    capabilityLabels: Record<string, string>;
    uvt: { value: number | null; year: number | null };
    companies: CompanyRow[];
    issuer: { started: boolean; status: 'off' | 'setup' | 'live'; status_label: string };
}

/**
 * Plataforma › Facturación electrónica: los conectores que pueden usar las empresas (y la plataforma
 * como emisor de sus facturas de membresía), la UVT del año y cómo va cada empresa. Apagar un
 * conector no borra cuentas: lo ya numerado se sigue enviando.
 */
export default function PlatformEInvoicing({ providers, capabilityLabels, uvt, companies, issuer }: Props) {
    const { can } = usePermission();
    const canEdit = can('platform.einvoicing.edit');
    const form = useForm({
        providers: providers.filter((provider) => provider.enabled).map((provider) => provider.provider),
        uvt_value: uvt.value ? String(uvt.value) : '',
        uvt_year: uvt.year ? String(uvt.year) : '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const toggle = (provider: string, checked: boolean) =>
        form.setData('providers', checked ? [...form.data.providers, provider] : form.data.providers.filter((item) => item !== provider));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route('platform.einvoicing.update'), { preserveScroll: true });
    };

    return (
        <AppLayout title="Facturación electrónica">
            <PageHeader
                title="Facturación electrónica"
                description="Los proveedores tecnológicos que pueden conectar las empresas y la plataforma, y la UVT con que se calcula el tope de facturación."
                actions={
                    <span className="flex items-center gap-2 text-[0.8125rem] text-[var(--muted)]">
                        Facturas de membresía <Badge tone={MODULE_STATUS_TONE[issuer.status]}>{issuer.status_label}</Badge>
                    </span>
                }
            />
            <EInvoicingTabs active="providers" started={issuer.started} />

            <form onSubmit={submit} className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <Card>
                    <CardHeader
                        title="Conectores habilitados"
                        description="Las empresas, y la plataforma para sus facturas de membresía, solo pueden elegir los marcados. Apagar uno no borra sus cuentas, y lo ya numerado se sigue enviando."
                    />
                    <div className="mt-4 flex flex-col gap-3">
                        {providers.map((provider) => (
                            <div key={provider.provider} className="rounded-card border border-[var(--line)] p-3">
                                <Checkbox
                                    label={
                                        <span className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">{provider.label}</span>
                                            {provider.testing_only && <Badge tone="info">Solo pruebas</Badge>}
                                            {provider.accounts > 0 && (
                                                <span className="text-[0.75rem] text-[var(--muted)]">
                                                    {provider.accounts} cuenta{provider.accounts === 1 ? '' : 's'} · {provider.accounts_current} en uso
                                                </span>
                                            )}
                                        </span>
                                    }
                                    hint={provider.description}
                                    checked={form.data.providers.includes(provider.provider)}
                                    onChange={(event) => toggle(provider.provider, event.target.checked)}
                                    disabled={!canEdit}
                                />
                                <div className="mt-2 flex flex-wrap gap-1.5 pl-7">
                                    {provider.capabilities.map((capability) => (
                                        <Badge key={capability}>{capabilityLabels[capability] ?? capability}</Badge>
                                    ))}
                                </div>
                            </div>
                        ))}
                    </div>
                </Card>

                <Card>
                    <CardHeader title="UVT" description="La DIAN la fija cada año. Con ella se calcula desde cuánto la caja factura." />
                    <fieldset disabled={!canEdit} className="mt-4 grid gap-3">
                        <Input
                            label="Valor en pesos"
                            inputMode="numeric"
                            value={form.data.uvt_value}
                            onChange={(event) => form.setData('uvt_value', event.target.value.replace(/\D/g, ''))}
                            error={errors.uvt_value}
                            hint={form.data.uvt_value ? money(Number(form.data.uvt_value)) : 'Sin cargar: el tope en UVT no se aplica.'}
                        />
                        <Input
                            label="Año"
                            inputMode="numeric"
                            maxLength={4}
                            value={form.data.uvt_year}
                            onChange={(event) => form.setData('uvt_year', event.target.value.replace(/\D/g, ''))}
                            error={errors.uvt_year}
                        />
                    </fieldset>
                    {canEdit && (
                        <Button type="submit" className="mt-4" loading={form.processing}>
                            Guardar
                        </Button>
                    )}
                </Card>
            </form>

            <Card padded={false} className="mt-4">
                <div className="p-[calc(1rem*var(--density))]">
                    <CardHeader title="Empresas" description="Las que empezaron a configurar la facturación electrónica." />
                </div>
                {companies.length === 0 ? (
                    <EmptyState title="Ninguna empresa la ha empezado" description="Cuando una empresa pulse «Empezar», aparece aquí." />
                ) : (
                    <Table name="platform-einvoicing-companies">
                        <THead>
                            <TH>Empresa</TH>
                            <TH>Estado</TH>
                            <TH>Proveedor en uso</TH>
                            <TH align="right">Con problemas</TH>
                        </THead>
                        <TBody>
                            {companies.map((company) => (
                                <TR key={company.id}>
                                    <TD className="font-medium">{company.name}</TD>
                                    <TD>
                                        <Badge tone={MODULE_STATUS_TONE[company.status]}>{company.status_label}</Badge>
                                        {company.live_since && <span className="block text-[0.75rem] text-[var(--muted)]">Desde {date(company.live_since)}</span>}
                                    </TD>
                                    <TD>{company.provider ?? '—'}</TD>
                                    <TD align="right" className="font-mono tabular">
                                        {company.problems > 0 ? <Badge tone="danger">{company.problems}</Badge> : '0'}
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>
        </AppLayout>
    );
}
