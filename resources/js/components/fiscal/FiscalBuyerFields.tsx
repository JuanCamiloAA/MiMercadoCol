import { Checkbox, Input, Select, Toggle } from '@/components/ui/Field';
import { MunicipalitySelect } from './MunicipalitySelect';

export interface FiscalOption {
    value: string;
    label: string;
}

/** Lo que agrega «Datos de facturación» a lo que la ficha ya tiene (nombre, correo, dirección). */
export interface FiscalBuyerFieldsValue {
    person_type: string;
    first_names: string;
    last_names: string;
    vat_responsible: boolean;
    responsibilities: string[];
    municipality_code: string;
    postal_code: string;
}

interface Props {
    value: FiscalBuyerFieldsValue;
    onChange: (patch: Partial<FiscalBuyerFieldsValue>) => void;
    errors: Partial<Record<string, string>>;
    personTypes: FiscalOption[];
    responsibilities: FiscalOption[];
    /** En la caja que factura todo es obligatorio; en la ficha es opcional. */
    required?: boolean;
    municipalityLabel?: string | null;
    municipalityEndpoint?: string;
}

/**
 * Los campos fiscales del adquirente, iguales en la ficha del cliente y en la caja. Las listas
 * (tipo de persona, responsabilidades) llegan del servidor.
 */
export function FiscalBuyerFields({
    value,
    onChange,
    errors,
    personTypes,
    responsibilities,
    required = false,
    municipalityLabel,
    municipalityEndpoint,
}: Props) {
    const natural = value.person_type === 'natural';

    const toggleResponsibility = (code: string, checked: boolean) =>
        onChange({ responsibilities: checked ? [...value.responsibilities, code] : value.responsibilities.filter((item) => item !== code) });

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <Select
                label="Tipo de persona"
                required={required}
                options={personTypes}
                placeholder="Elige"
                value={value.person_type}
                onChange={(event) => onChange({ person_type: event.target.value })}
                error={errors.person_type}
            />
            <Input
                label="Código postal"
                inputMode="numeric"
                maxLength={6}
                value={value.postal_code}
                onChange={(event) => onChange({ postal_code: event.target.value.replace(/\D/g, '') })}
                error={errors.postal_code}
            />
            {natural && (
                <>
                    <Input
                        label="Nombres"
                        required={required}
                        maxLength={120}
                        value={value.first_names}
                        onChange={(event) => onChange({ first_names: event.target.value })}
                        error={errors.first_names}
                    />
                    <Input
                        label="Apellidos"
                        required={required}
                        maxLength={120}
                        value={value.last_names}
                        onChange={(event) => onChange({ last_names: event.target.value })}
                        error={errors.last_names}
                    />
                </>
            )}
            <div className="sm:col-span-2">
                <MunicipalitySelect
                    required={required}
                    value={value.municipality_code || null}
                    initialLabel={municipalityLabel}
                    endpoint={municipalityEndpoint}
                    onChange={(code) => onChange({ municipality_code: code ?? '' })}
                    error={errors.municipality_code}
                />
            </div>
            <div className="sm:col-span-2">
                <Toggle
                    checked={value.vat_responsible}
                    onChange={(checked) => onChange({ vat_responsible: checked })}
                    label="Responsable de IVA"
                    hint="Como aparece en su RUT."
                />
            </div>
            <div className="sm:col-span-2">
                <p className="text-[0.8125rem] font-medium">
                    Responsabilidades fiscales {required && <span className="text-[var(--danger)]">*</span>}
                </p>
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
                {(errors.responsibilities ?? errors['responsibilities.0']) && (
                    <p className="mt-1 text-[0.75rem] font-medium text-[var(--danger)]">{errors.responsibilities ?? errors['responsibilities.0']}</p>
                )}
            </div>
        </div>
    );
}
