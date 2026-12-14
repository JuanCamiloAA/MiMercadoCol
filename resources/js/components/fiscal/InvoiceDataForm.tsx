import { Checkbox, Input, Select, Toggle } from '@/components/ui/Field';
import { checkDigit, type InvoiceForm } from '@/lib/einvoicing';
import type { FiscalOption } from './FiscalBuyerFields';
import { MunicipalitySelect } from './MunicipalitySelect';

interface Props {
    value: InvoiceForm;
    onChange: (next: InvoiceForm) => void;
    /** Con la clave del campo (`document_type`), no la del formulario (`invoice.document_type`). */
    errors: Partial<Record<string, string>>;
    documentTypes: FiscalOption[];
    personTypes: FiscalOption[];
    responsibilities: FiscalOption[];
    municipalityLabel?: string | null;
    /** La URL del buscador de municipios: la del panel o la de la tienda. */
    municipalityEndpoint?: string;
}

/**
 * Los datos de facturación completos de un pedido: el checkout de la tienda y el pedido de
 * mostrador del panel. Todo es obligatorio, con las reglas de `FiscalBuyerRules`; el DV del NIT se
 * calcula solo. Las listas llegan del servidor.
 */
export function InvoiceDataForm({ value, onChange, errors, documentTypes, personTypes, responsibilities, municipalityLabel, municipalityEndpoint }: Props) {
    const nit = value.document_type === 'NIT';
    const natural = value.person_type === 'natural';

    const set = (patch: Partial<InvoiceForm>) => {
        const next = { ...value, ...patch };

        onChange({ ...next, check_digit: next.document_type === 'NIT' ? checkDigit(next.document_number) : '' });
    };

    const toggleResponsibility = (code: string, checked: boolean) =>
        set({ responsibilities: checked ? [...value.responsibilities, code] : value.responsibilities.filter((item) => item !== code) });

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <Select
                label="Tipo de persona"
                required
                options={personTypes}
                placeholder="Elige"
                value={value.person_type}
                onChange={(event) => set({ person_type: event.target.value })}
                error={errors.person_type}
            />
            <Select
                label="Tipo de documento"
                required
                options={documentTypes}
                value={value.document_type}
                onChange={(event) => set({ document_type: event.target.value })}
                error={errors.document_type}
            />
            <div className="flex gap-2 sm:col-span-2">
                <Input
                    label="Número de documento"
                    required
                    inputMode={nit ? 'numeric' : 'text'}
                    maxLength={20}
                    value={value.document_number}
                    onChange={(event) => set({ document_number: event.target.value })}
                    error={errors.document_number}
                    containerClassName="flex-1"
                />
                {nit && <Input label="DV" value={value.check_digit} readOnly containerClassName="w-16" error={errors.check_digit} />}
            </div>
            {natural ? (
                <>
                    <Input
                        label="Nombres"
                        required
                        maxLength={120}
                        value={value.first_names}
                        onChange={(event) => set({ first_names: event.target.value })}
                        error={errors.first_names}
                    />
                    <Input
                        label="Apellidos"
                        required
                        maxLength={120}
                        value={value.last_names}
                        onChange={(event) => set({ last_names: event.target.value })}
                        error={errors.last_names}
                    />
                </>
            ) : (
                <Input
                    label="Razón social"
                    required
                    maxLength={255}
                    value={value.name}
                    onChange={(event) => set({ name: event.target.value })}
                    error={errors.name}
                    containerClassName="sm:col-span-2"
                />
            )}
            <Input
                label="Correo para la factura"
                type="email"
                required
                maxLength={255}
                value={value.email}
                onChange={(event) => set({ email: event.target.value })}
                error={errors.email}
            />
            <Input label="Teléfono" maxLength={40} value={value.phone} onChange={(event) => set({ phone: event.target.value })} error={errors.phone} />
            <Input
                label="Dirección"
                required
                maxLength={255}
                value={value.address}
                onChange={(event) => set({ address: event.target.value })}
                error={errors.address}
                containerClassName="sm:col-span-2"
            />
            <MunicipalitySelect
                required
                value={value.municipality_code || null}
                initialLabel={municipalityLabel}
                endpoint={municipalityEndpoint}
                onChange={(code) => set({ municipality_code: code ?? '' })}
                error={errors.municipality_code}
            />
            <Input
                label="Código postal"
                inputMode="numeric"
                maxLength={6}
                value={value.postal_code}
                onChange={(event) => set({ postal_code: event.target.value.replace(/\D/g, '') })}
                error={errors.postal_code}
            />
            <div className="sm:col-span-2">
                <Toggle checked={value.vat_responsible} onChange={(checked) => set({ vat_responsible: checked })} label="Responsable de IVA" hint="Como aparece en el RUT." />
                {errors.vat_responsible && <p className="mt-1 text-[0.75rem] font-medium text-[var(--danger)]">{errors.vat_responsible}</p>}
            </div>
            <fieldset className="sm:col-span-2">
                <legend className="text-[0.8125rem] font-medium">
                    Responsabilidades fiscales <span className="text-[var(--danger)]">*</span>
                </legend>
                <p className="text-[0.75rem] text-[var(--muted)]">Las de la casilla 53 del RUT. Si no tiene ninguna, R-99-PN.</p>
                <div className="mt-2 grid gap-2 sm:grid-cols-2">
                    {responsibilities.map((option) => (
                        <Checkbox
                            key={option.value}
                            label={option.label}
                            checked={value.responsibilities.includes(option.value)}
                            onChange={(event) => toggleResponsibility(option.value, event.target.checked)}
                        />
                    ))}
                </div>
                {errors.responsibilities && <p className="mt-1 text-[0.75rem] font-medium text-[var(--danger)]">{errors.responsibilities}</p>}
            </fieldset>
        </div>
    );
}
