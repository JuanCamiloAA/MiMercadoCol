import { Select } from '@/components/ui/Field';

/** Una opción del selector de IVA como la manda el servidor (`VatTreatment::selectOptions`). */
export interface VatOption {
    value: string;
    label: string;
    rate: number;
    treatment: string;
}

/** La clave del selector para una tarifa y un tratamiento. La misma cuenta de `VatTreatment::optionKey`. */
export function vatOptionKey(rate: number | string, treatment: string | null | undefined): string {
    const numeric = Number(rate) || 0;

    if (numeric > 0) {
        return String(Math.round(numeric));
    }

    return treatment === 'excluded' ? 'excluded' : 'exempt';
}

interface Props {
    options: VatOption[];
    rate: number | string;
    treatment: string | null | undefined;
    onChange: (value: { tax_rate: number; vat_treatment: string }) => void;
    error?: string;
    disabled?: boolean;
    required?: boolean;
    label?: string;
    hint?: string;
}

/**
 * El IVA de un artículo, una familia o un servicio: «IVA 19 %», «IVA 5 %», «Exento (0 %)» o
 * «Excluido». Una sola elección llena la tarifa y el tratamiento, así nunca se contradicen.
 */
export function VatSelect({ options, rate, treatment, onChange, error, disabled, required = true, label = 'IVA', hint }: Props) {
    return (
        <Select
            label={label}
            required={required}
            disabled={disabled}
            options={options.map((option) => ({ value: option.value, label: option.label }))}
            value={vatOptionKey(rate, treatment)}
            onChange={(event) => {
                const option = options.find((item) => item.value === event.target.value);

                if (option) {
                    onChange({ tax_rate: option.rate, vat_treatment: option.treatment });
                }
            }}
            error={error}
            hint={hint}
        />
    );
}
