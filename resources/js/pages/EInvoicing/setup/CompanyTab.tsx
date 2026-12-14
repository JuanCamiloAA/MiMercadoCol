import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { MunicipalitySelect } from '@/components/fiscal/MunicipalitySelect';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Checkbox, Input, Select, Toggle } from '@/components/ui/Field';
import { checkDigit, fiscalRoute } from '@/lib/einvoicing';
import { usePermission } from '@/lib/permissions';
import type { Catalog, FiscalProfileData, SetupProps } from './types';

/**
 * Pestaña «Empresa»: la empresa como emisor. Razón social y NIT vienen de Ajustes › Empresa, en solo
 * lectura; el DV se calcula solo y el municipio sale del buscador del DANE.
 */
export default function CompanyTab({ company, profile, catalog }: { company: SetupProps['company']; profile: FiscalProfileData; catalog: Catalog }) {
    const { can } = usePermission();
    const canEdit = can('einvoicing.setup.edit');
    // La plataforma no tiene Ajustes › Empresa: su razón social y nombre comercial se escriben aquí.
    const platform = Boolean(company.is_platform);
    const form = useForm({
        ...(platform ? { legal_name: company.legal_name ?? '', trade_name: company.name ?? '' } : {}),
        person_type: profile.person_type ?? 'legal',
        tax_number: profile.tax_number ?? '',
        check_digit: profile.check_digit ?? '',
        vat_responsible: profile.vat_responsible ?? true,
        responsibilities: profile.responsibilities ?? [],
        economic_activity: profile.economic_activity ?? '',
        commercial_registration: profile.commercial_registration ?? '',
        municipality_code: profile.municipality_code ?? '',
        address: profile.address ?? '',
        postal_code: profile.postal_code ?? '',
        email: profile.email ?? '',
        phone: profile.phone ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(fiscalRoute('einvoicing.profile.update'), { preserveScroll: true });
    };

    const toggleResponsibility = (code: string, checked: boolean) =>
        form.setData('responsibilities', checked ? [...form.data.responsibilities, code] : form.data.responsibilities.filter((item) => item !== code));

    return (
        <form onSubmit={submit} className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <Card>
                <CardHeader
                    title="Datos del emisor"
                    description={
                        platform
                            ? 'Así sale la plataforma en cada factura de membresía. Revísalos con el contador.'
                            : 'Así sale tu empresa en cada documento electrónico. Revísalos con tu contador.'
                    }
                />

                <fieldset disabled={!canEdit} className="mt-4 grid gap-3 sm:grid-cols-2">
                    {platform && (
                        <>
                            <Input
                                label="Razón social"
                                required
                                maxLength={160}
                                value={String(form.data.legal_name ?? '')}
                                onChange={(event) => form.setData('legal_name', event.target.value)}
                                error={errors.legal_name}
                                hint="Como aparece en el RUT."
                            />
                            <Input
                                label="Nombre comercial"
                                required
                                maxLength={120}
                                value={String(form.data.trade_name ?? '')}
                                onChange={(event) => form.setData('trade_name', event.target.value)}
                                error={errors.trade_name}
                            />
                        </>
                    )}
                    <Select
                        label="Tipo de persona"
                        required
                        options={catalog.person_types}
                        value={form.data.person_type}
                        onChange={(event) => form.setData('person_type', event.target.value)}
                        error={errors.person_type}
                    />
                    <div className="grid grid-cols-[minmax(0,1fr)_5rem] gap-2">
                        <Input
                            label="NIT (sin DV)"
                            required
                            inputMode="numeric"
                            value={form.data.tax_number}
                            onChange={(event) => {
                                const number = event.target.value.replace(/\D/g, '');
                                form.setData((current) => ({ ...current, tax_number: number, check_digit: checkDigit(number) }));
                            }}
                            error={errors.tax_number}
                        />
                        <Input label="DV" value={form.data.check_digit} readOnly error={errors.check_digit} hint="Se calcula" />
                    </div>
                    <Input
                        label="Actividad económica (CIIU)"
                        inputMode="numeric"
                        maxLength={4}
                        value={form.data.economic_activity}
                        onChange={(event) => form.setData('economic_activity', event.target.value.replace(/\D/g, ''))}
                        error={errors.economic_activity}
                        hint="Cuatro dígitos, como en el RUT."
                    />
                    <Input
                        label="Matrícula mercantil"
                        maxLength={40}
                        value={form.data.commercial_registration}
                        onChange={(event) => form.setData('commercial_registration', event.target.value)}
                        error={errors.commercial_registration}
                    />
                    <div className="sm:col-span-2">
                        <MunicipalitySelect
                            required
                            endpoint={platform ? route('platform.catalogs.municipalities') : undefined}
                            value={form.data.municipality_code || null}
                            initialLabel={profile.municipality_code === form.data.municipality_code ? profile.municipality_label : null}
                            onChange={(code) => form.setData('municipality_code', code ?? '')}
                            error={errors.municipality_code}
                        />
                    </div>
                    <Input
                        label="Dirección"
                        required
                        maxLength={255}
                        value={form.data.address}
                        onChange={(event) => form.setData('address', event.target.value)}
                        error={errors.address}
                    />
                    <Input
                        label="Código postal"
                        inputMode="numeric"
                        maxLength={6}
                        value={form.data.postal_code}
                        onChange={(event) => form.setData('postal_code', event.target.value.replace(/\D/g, ''))}
                        error={errors.postal_code}
                    />
                    <Input
                        label="Correo de facturación"
                        required
                        type="email"
                        value={form.data.email}
                        onChange={(event) => form.setData('email', event.target.value)}
                        error={errors.email}
                        hint={platform ? 'Desde aquí reciben las empresas sus facturas.' : 'Desde aquí reciben tus clientes los documentos.'}
                    />
                    <Input label="Teléfono" maxLength={40} value={form.data.phone} onChange={(event) => form.setData('phone', event.target.value)} error={errors.phone} />
                    <div className="sm:col-span-2">
                        <Toggle
                            checked={Boolean(form.data.vat_responsible)}
                            onChange={(checked) => form.setData('vat_responsible', checked)}
                            label="Responsable de IVA"
                            hint="Como aparece en el RUT."
                            disabled={!canEdit}
                        />
                    </div>
                </fieldset>

                <div className="mt-5">
                    <p className="text-[0.8125rem] font-medium">
                        Responsabilidades fiscales <span className="text-[var(--danger)]">*</span>
                    </p>
                    <p className="text-[0.75rem] text-[var(--muted)]">Las de la casilla 53 del RUT. Si no tiene ninguna, R-99-PN.</p>
                    <div className="mt-2 grid gap-2 sm:grid-cols-2">
                        {catalog.responsibilities.map((option) => (
                            <Checkbox
                                key={option.value}
                                label={option.label}
                                checked={form.data.responsibilities.includes(option.value)}
                                onChange={(event) => toggleResponsibility(option.value, event.target.checked)}
                                disabled={!canEdit}
                            />
                        ))}
                    </div>
                    {errors.responsibilities && <p className="mt-1 text-[0.75rem] font-medium text-[var(--danger)]">{errors.responsibilities}</p>}
                </div>

                {canEdit && (
                    <div className="mt-5 flex justify-end">
                        <Button type="submit" loading={form.processing}>
                            Guardar
                        </Button>
                    </div>
                )}
            </Card>

            {platform ? (
                <Card>
                    <CardHeader
                        title="Facturas de membresía"
                        description="Cada cobro a una empresa genera su factura, y cada retiro con nota crédito su nota. Las dos salen con estos datos y con la numeración de la plataforma."
                    />
                    <p className="mt-3 text-[0.8125rem] text-[var(--muted)]">
                        Los datos del cliente (la empresa) se toman de su ficha en Plataforma › Empresas › «Cobros y facturas».
                    </p>
                </Card>
            ) : (
                <Card>
                    <CardHeader title="De Ajustes › Empresa" description="Salen tal cual en los documentos. Se cambian allá." />
                    <dl className="mt-3 grid gap-2 text-[0.8125rem]">
                        <div>
                            <dt className="text-[var(--muted)]">Razón social</dt>
                            <dd className="font-medium">{company.legal_name || company.name || '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-[var(--muted)]">NIT registrado</dt>
                            <dd className="font-mono">{company.tax_id || '—'}</dd>
                        </div>
                    </dl>
                    {can('settings.index.view') && (
                        <Link href={route('settings.index', { pestana: 'empresa' })} className="mt-3 inline-block text-[0.8125rem] font-medium text-[var(--accent)] hover:underline">
                            Cambiarlos en Ajustes
                        </Link>
                    )}
                </Card>
            )}
        </form>
    );
}
