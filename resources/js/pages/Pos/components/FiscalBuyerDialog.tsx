import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { MunicipalitySelect } from '@/components/fiscal/MunicipalitySelect';
import { Button } from '@/components/ui/Button';
import { Checkbox, Input, Select, Toggle } from '@/components/ui/Field';
import { Modal } from '@/components/ui/Modal';
import { checkDigit } from '@/lib/einvoicing';

export interface FiscalOption {
    value: string;
    label: string;
}

/** Los datos de facturación del cliente tal como los manda `PosCustomerPresenter` (`fiscal`). */
export interface PosFiscalData {
    document_type: string | null;
    document_number: string | null;
    check_digit: string | null;
    person_type: string | null;
    name: string | null;
    first_names: string | null;
    last_names: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    municipality_code: string | null;
    postal_code: string | null;
    vat_responsible: boolean | null;
    responsibilities: string[] | null;
}

export interface FiscalCatalog {
    document_types: FiscalOption[];
    person_types: FiscalOption[];
    responsibilities: FiscalOption[];
}

interface Props<T> {
    open: boolean;
    onClose: () => void;
    /** El cliente al que se le completan los datos; nulo crea uno nuevo. */
    customer: { id: number; fiscal?: PosFiscalData | null; fiscal_missing_keys?: string[]; is_generic?: boolean } | null;
    catalog: FiscalCatalog;
    onSaved: (customer: T) => void;
}

type FormState = {
    document_type: string;
    document_number: string;
    check_digit: string;
    person_type: string;
    name: string;
    first_names: string;
    last_names: string;
    email: string;
    phone: string;
    address: string;
    municipality_code: string | null;
    postal_code: string;
    vat_responsible: boolean;
    responsibilities: string[];
};

/** Qué campo muestra cada clave de lo que falta (`FiscalBuyerRules::LABELS`). */
const FIELDS_BY_KEY: Record<string, (keyof FormState)[]> = {
    document_type: ['document_type'],
    document_number: ['document_number'],
    check_digit: ['document_number', 'check_digit'],
    person_type: ['person_type'],
    name: ['name'],
    full_name: ['first_names', 'last_names'],
    email: ['email'],
    address: ['address'],
    municipality_code: ['municipality_code'],
    vat_responsible: ['vat_responsible'],
    responsibilities: ['responsibilities'],
};

function initial(data: PosFiscalData | null | undefined): FormState {
    return {
        document_type: data?.document_type ?? 'CC',
        document_number: data?.document_number ?? '',
        check_digit: data?.check_digit ?? '',
        person_type: data?.person_type ?? '',
        name: data?.name ?? '',
        first_names: data?.first_names ?? '',
        last_names: data?.last_names ?? '',
        email: data?.email ?? '',
        phone: data?.phone ?? '',
        address: data?.address ?? '',
        municipality_code: data?.municipality_code ?? null,
        postal_code: data?.postal_code ?? '',
        vat_responsible: data?.vat_responsible ?? false,
        responsibilities: data?.responsibilities ?? [],
    };
}

/**
 * «Datos de facturación» en la caja: crea el adquirente o completa lo que le falta a uno que ya
 * existe. Con un cliente conocido muestra solo lo que falta; «Ver todos los datos» abre el resto
 * para corregir. El servidor valida con las mismas reglas del checkout y de la ficha.
 */
export function FiscalBuyerDialog<T>({ open, onClose, customer, catalog, onSaved }: Props<T>) {
    const creating = customer === null || customer.is_generic === true;
    const [form, setForm] = useState<FormState>(() => initial(creating ? null : customer?.fiscal));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [showAll, setShowAll] = useState(creating);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) {
            setForm(initial(creating ? null : customer?.fiscal));
            setErrors({});
            setShowAll(creating);
        }
    }, [open, creating, customer]);

    const visible = useMemo(() => {
        if (showAll) {
            return null;
        }

        return new Set((customer?.fiscal_missing_keys ?? []).flatMap((key) => FIELDS_BY_KEY[key] ?? []));
    }, [showAll, customer]);

    const natural = form.person_type === 'natural';
    const nit = form.document_type === 'NIT';
    const shows = (field: keyof FormState) => visible === null || visible.has(field);
    const set = (patch: Partial<FormState>) => setForm((current) => ({ ...current, ...patch }));

    const setDocument = (patch: Partial<Pick<FormState, 'document_type' | 'document_number'>>) =>
        setForm((current) => {
            const next = { ...current, ...patch };

            return { ...next, check_digit: next.document_type === 'NIT' ? checkDigit(next.document_number) : '' };
        });

    const save = async () => {
        setSaving(true);
        setErrors({});

        try {
            const response = await fetch(creating ? route('pos.customers.fiscal.store') : route('pos.customers.fiscal.update', customer!.id), {
                method: creating ? 'POST' : 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({ ...form, municipality_code: form.municipality_code ?? '' }),
            });
            const body = (await response.json().catch(() => null)) as { customer?: T; errors?: Record<string, string[]>; message?: string } | null;

            if (response.ok && body?.customer) {
                onSaved(body.customer);
                toast.success(creating ? 'Cliente creado con sus datos de facturación.' : 'Datos de facturación completos.');

                return;
            }

            if (response.status === 422 && body?.errors) {
                const flat = Object.fromEntries(Object.entries(body.errors).map(([key, messages]) => [key.split('.')[0], messages[0] ?? '']));
                setErrors(flat);

                // Un error en un campo que no se está mostrando: se abre todo para que se vea.
                if (visible !== null && Object.keys(flat).some((key) => !visible.has(key as keyof FormState))) {
                    setShowAll(true);
                }

                return;
            }

            toast.error(body?.message ?? 'No se pudieron guardar los datos de facturación.');
        } catch {
            toast.error('No hubo respuesta del servidor. Revisa la conexión y vuelve a intentarlo.');
        } finally {
            setSaving(false);
        }
    };

    const toggleResponsibility = (code: string, checked: boolean) =>
        set({ responsibilities: checked ? [...form.responsibilities, code] : form.responsibilities.filter((item) => item !== code) });

    return (
        <Modal
            open={open}
            onClose={onClose}
            title="Datos de facturación"
            description={creating ? 'El cliente nuevo queda guardado para las próximas compras.' : 'Solo lo que le falta para facturarle a su nombre.'}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button onClick={() => void save()} loading={saving}>
                        Guardar
                    </Button>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                {shows('document_type') && (
                    <Select
                        label="Tipo de documento"
                        required
                        options={catalog.document_types}
                        value={form.document_type}
                        onChange={(event) => setDocument({ document_type: event.target.value })}
                        error={errors.document_type}
                    />
                )}
                {shows('document_number') && (
                    <div className="flex gap-2">
                        <Input
                            label="Número"
                            required
                            inputMode={nit ? 'numeric' : 'text'}
                            value={form.document_number}
                            onChange={(event) => setDocument({ document_number: event.target.value })}
                            error={errors.document_number}
                            containerClassName="flex-1"
                        />
                        {nit && <Input label="DV" value={form.check_digit} readOnly containerClassName="w-16" error={errors.check_digit} />}
                    </div>
                )}
                {shows('person_type') && (
                    <Select
                        label="Tipo de persona"
                        required
                        options={catalog.person_types}
                        placeholder="Elige"
                        value={form.person_type}
                        onChange={(event) => set({ person_type: event.target.value })}
                        error={errors.person_type}
                    />
                )}
                {natural
                    ? (shows('first_names') || shows('last_names')) && (
                          <>
                              <Input
                                  label="Nombres"
                                  required
                                  maxLength={120}
                                  value={form.first_names}
                                  onChange={(event) => set({ first_names: event.target.value })}
                                  error={errors.first_names}
                              />
                              <Input
                                  label="Apellidos"
                                  required
                                  maxLength={120}
                                  value={form.last_names}
                                  onChange={(event) => set({ last_names: event.target.value })}
                                  error={errors.last_names}
                              />
                          </>
                      )
                    : shows('name') && (
                          <Input
                              label="Razón social"
                              required
                              maxLength={255}
                              value={form.name}
                              onChange={(event) => set({ name: event.target.value })}
                              error={errors.name}
                              containerClassName="sm:col-span-2"
                          />
                      )}
                {shows('email') && (
                    <Input
                        label="Correo para la factura"
                        type="email"
                        required
                        value={form.email}
                        onChange={(event) => set({ email: event.target.value })}
                        error={errors.email}
                    />
                )}
                {showAll && <Input label="Teléfono" value={form.phone} onChange={(event) => set({ phone: event.target.value })} error={errors.phone} />}
                {shows('address') && (
                    <Input
                        label="Dirección"
                        required
                        maxLength={255}
                        value={form.address}
                        onChange={(event) => set({ address: event.target.value })}
                        error={errors.address}
                        containerClassName="sm:col-span-2"
                    />
                )}
                {shows('municipality_code') && (
                    <MunicipalitySelect
                        required
                        value={form.municipality_code}
                        onChange={(code) => set({ municipality_code: code })}
                        error={errors.municipality_code}
                    />
                )}
                {showAll && (
                    <Input
                        label="Código postal"
                        inputMode="numeric"
                        maxLength={6}
                        value={form.postal_code}
                        onChange={(event) => set({ postal_code: event.target.value.replace(/\D/g, '') })}
                        error={errors.postal_code}
                    />
                )}
                {shows('vat_responsible') && (
                    <div className="sm:col-span-2">
                        <Toggle label="Responsable de IVA" checked={form.vat_responsible} onChange={(checked) => set({ vat_responsible: checked })} />
                        {errors.vat_responsible && <p className="mt-1 text-[0.75rem] text-[var(--danger)]">{errors.vat_responsible}</p>}
                    </div>
                )}
                {shows('responsibilities') && (
                    <fieldset className="flex flex-col gap-2 sm:col-span-2">
                        <legend className="mb-1 text-[0.8125rem] font-medium">Responsabilidades fiscales (RUT)</legend>
                        {catalog.responsibilities.map((option) => (
                            <Checkbox
                                key={option.value}
                                label={option.label}
                                checked={form.responsibilities.includes(option.value)}
                                onChange={(event) => toggleResponsibility(option.value, event.target.checked)}
                            />
                        ))}
                        {errors.responsibilities && <p className="text-[0.75rem] text-[var(--danger)]">{errors.responsibilities}</p>}
                    </fieldset>
                )}
            </div>

            {!showAll && (
                <button type="button" onClick={() => setShowAll(true)} className="mt-4 text-[0.78125rem] font-medium text-[var(--accent)] hover:underline">
                    Ver todos los datos
                </button>
            )}
        </Modal>
    );
}
