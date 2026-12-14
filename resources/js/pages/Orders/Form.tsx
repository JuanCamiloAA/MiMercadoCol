import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, PlusIcon, TrashIcon } from '@phosphor-icons/react';
import { type FormEvent, useMemo, useState } from 'react';
import type { FiscalOption } from '@/components/fiscal/FiscalBuyerFields';
import { InvoiceDataForm } from '@/components/fiscal/InvoiceDataForm';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Input, Select, Textarea, Toggle } from '@/components/ui/Field';
import { PageHeader, SearchInput } from '@/components/ui/Misc';
import { EmptyState, Table, TBody, TD, TH, THead, TR } from '@/components/ui/Table';
import AppLayout from '@/layouts/AppLayout';
import { type FiscalBuyerData, type InvoiceForm, invoiceErrors, invoiceForm } from '@/lib/einvoicing';
import { money, number, UNIT_SHORT } from '@/lib/format';

interface ProductOption {
    value: number;
    label: string;
    sku: string;
    unit: string;
    price: number;
}

interface ServiceOption {
    value: number;
    label: string;
    price: number;
    includes: { name: string; quantity: number; unit: string }[];
}

interface CustomerOption {
    value: number;
    label: string;
    address: string;
    notes: string | null;
    /** Sus datos de facturación para prellenar; solo con la empresa facturando. */
    fiscal: FiscalBuyerData | null;
}

interface OrderFormProps {
    customers: CustomerOption[];
    products: ProductOption[];
    services: ServiceOption[];
    slots: { key: string; label: string; starts_at: string; ends_at: string; full: boolean }[];
    deliveryFee: number;
    store: { id: number; name: string } | null;
    /** Los medios de la tienda de la sede sin pasarela (Medios de pago): un pedido de mostrador se paga al recibir. */
    paymentMethods: { value: number; label: string; kind: string }[];
    /** La opción «Factura electrónica»; null si la empresa no factura. */
    einvoice: { document_types: FiscalOption[]; person_types: FiscalOption[]; responsibilities: FiscalOption[] } | null;
}

interface Line {
    /** Un servicio va tal cual el maestro: se alistan sus artículos al preparar el pedido. */
    kind: 'product' | 'service';
    key: string;
    product_id: number | null;
    service_id: number | null;
    includes?: ServiceOption['includes'];
    name: string;
    unit: string;
    price: number;
    quantity: number;
    substitution_policy: string;
}

const POLICIES = [
    { value: 'call', label: 'Llamarme antes' },
    { value: 'replace', label: 'Reemplazar por otro similar' },
    { value: 'remove', label: 'Quitar del pedido' },
];

export default function OrderForm({ customers, products, services, slots, deliveryFee, store, paymentMethods, einvoice }: OrderFormProps) {
    const [lines, setLines] = useState<Line[]>([]);
    const [search, setSearch] = useState('');
    const [invoiceRequested, setInvoiceRequested] = useState(false);
    const [invoice, setInvoice] = useState<InvoiceForm>(() => invoiceForm(null));

    const { data, setData, processing, errors: formErrors } = useForm({
        customer_id: '' as number | string,
        delivery_address: '',
        delivery_notes: '',
        delivery_slot_start: '',
        delivery_slot_end: '',
        payment_method_id: (paymentMethods[0]?.value ?? '') as number | string,
        delivery_fee: deliveryFee,
        items: [] as { product_id: number | null; service_id: number | null; quantity: number; substitution_policy: string }[],
    });

    // El formulario se manda con `router.post`: los errores del servidor llegan por la página.
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const errors = { ...pageErrors, ...formErrors } as typeof formErrors;
    const invoiceFieldErrors = invoiceErrors(pageErrors);
    const customerFiscal = (value: number | string) => customers.find((customer) => String(customer.value) === String(value))?.fiscal ?? null;

    const toggleInvoice = (checked: boolean) => {
        setInvoiceRequested(checked);

        // Al encenderla se prellena con la ficha del cliente elegido.
        if (checked) {
            setInvoice(invoiceForm(customerFiscal(data.customer_id)));
        }
    };

    const subtotal = useMemo(() => lines.reduce((sum, line) => sum + Math.round(line.quantity * line.price), 0), [lines]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        if (!term) {
            return products.slice(0, 12);
        }

        return products.filter((product) => product.label.toLowerCase().includes(term) || product.sku.toLowerCase().includes(term)).slice(0, 12);
    }, [products, search]);

    const filteredServices = useMemo(() => {
        const term = search.trim().toLowerCase();

        return services.filter((service) => !term || service.label.toLowerCase().includes(term)).slice(0, 6);
    }, [services, search]);

    const addProduct = (product: ProductOption) => {
        const key = `p-${product.value}`;

        setLines((current) => {
            if (current.some((line) => line.key === key)) {
                return current.map((line) => (line.key === key ? { ...line, quantity: line.quantity + 1 } : line));
            }

            return [
                ...current,
                { kind: 'product', key, product_id: product.value, service_id: null, name: product.label, unit: product.unit, price: product.price, quantity: 1, substitution_policy: 'call' },
            ];
        });
    };

    const addService = (service: ServiceOption) => {
        const key = `s-${service.value}`;

        setLines((current) => {
            if (current.some((line) => line.key === key)) {
                return current.map((line) => (line.key === key ? { ...line, quantity: line.quantity + 1 } : line));
            }

            return [
                ...current,
                { kind: 'service', key, product_id: null, service_id: service.value, includes: service.includes, name: service.label, unit: 'unit', price: service.price, quantity: 1, substitution_policy: 'call' },
            ];
        });
    };

    const updateLine = (key: string, field: 'quantity' | 'substitution_policy', value: number | string) => {
        setLines((current) => current.map((line) => (line.key === key ? { ...line, [field]: value } : line)));
    };

    const chooseCustomer = (value: string) => {
        setData('customer_id', value);
        const found = customers.find((customer) => String(customer.value) === value);

        if (invoiceRequested) {
            setInvoice(invoiceForm(found?.fiscal ?? null));
        }

        if (found) {
            setData((current) => ({
                ...current,
                customer_id: value,
                delivery_address: found.address || current.delivery_address,
                delivery_notes: found.notes ?? current.delivery_notes,
            }));
        }
    };

    const chooseSlot = (key: string) => {
        const slot = slots.find((item) => item.key === key);

        setData((current) => ({
            ...current,
            delivery_slot_start: slot?.starts_at ?? '',
            delivery_slot_end: slot?.ends_at ?? '',
        }));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        router.post(
            route('orders.store'),
            {
                ...data,
                items: lines.map((line) => ({
                    product_id: line.product_id,
                    service_id: line.service_id,
                    quantity: line.quantity,
                    substitution_policy: line.substitution_policy,
                })),
                // Sin la opción, los datos de facturación no viajan: sale a consumidor final.
                ...(einvoice && invoiceRequested ? { invoice_requested: true, invoice: { ...invoice } } : {}),
            },
            { preserveScroll: true },
        );
    };

    return (
        <AppLayout title="Nuevo pedido">
            <PageHeader
                title="Nuevo pedido desde el mostrador"
                description={store ? `Se alista en la sede ${store.name}.` : undefined}
                actions={
                    <ButtonLink href={route('orders.index')} variant="secondary" icon={<ArrowLeftIcon size={16} />}>
                        Volver
                    </ButtonLink>
                }
            />

            <form onSubmit={submit} className="grid gap-4 lg:grid-cols-[1fr_360px]">
                <div className="flex flex-col gap-4">
                    <Card>
                        <CardHeader title="Artículos" description="Busca y agrega lo que pidió el cliente." />
                        <SearchInput
                            placeholder="Nombre o SKU del artículo"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            containerClassName="mb-3"
                        />

                        <div className="mb-4 flex flex-wrap gap-1.5">
                            {filteredServices.map((service) => (
                                <button
                                    key={`s-${service.value}`}
                                    type="button"
                                    onClick={() => addService(service)}
                                    className="flex items-center gap-2 rounded-control border border-dashed border-[var(--accent)]/60 bg-[var(--surface-2)] px-2.5 py-1.5 text-[0.78125rem] transition-colors hover:border-[var(--accent)]"
                                >
                                    <PlusIcon size={13} />
                                    {service.label}
                                    <span className="rounded-chip bg-[var(--accent-soft)] px-1 text-[0.6875rem] text-[var(--accent)]">Servicio</span>
                                    <span className="font-mono text-[0.71875rem] text-[var(--muted)] tabular">{money(service.price)}</span>
                                </button>
                            ))}
                            {filtered.map((product) => (
                                <button
                                    key={product.value}
                                    type="button"
                                    onClick={() => addProduct(product)}
                                    className="flex items-center gap-2 rounded-control border border-[var(--line)] bg-[var(--surface-2)] px-2.5 py-1.5 text-[0.78125rem] transition-colors hover:border-[var(--accent)]"
                                >
                                    <PlusIcon size={13} />
                                    {product.label}
                                    <span className="font-mono text-[0.71875rem] text-[var(--muted)] tabular">{money(product.price)}</span>
                                </button>
                            ))}
                        </div>

                        {lines.length === 0 ? (
                            <EmptyState title="El pedido está vacío" description="Agrega artículos desde el buscador." />
                        ) : (
                            <Table className="border-0">
                                <THead>
                                    <TR>
                                        <TH>Artículo</TH>
                                        <TH align="right">Cantidad</TH>
                                        <TH>Si falta</TH>
                                        <TH align="right">Subtotal</TH>
                                        <TH />
                                    </TR>
                                </THead>
                                <TBody>
                                    {lines.map((line) => (
                                        <TR key={line.key}>
                                            <TD>
                                                <p className="text-[0.84375rem] font-medium">{line.name}</p>
                                                <p className="font-mono text-[0.71875rem] text-[var(--muted)] tabular">{money(line.price)} c/u</p>
                                                {line.kind === 'service' && (line.includes ?? []).length > 0 && (
                                                    <p className="text-[0.71875rem] text-[var(--muted)]">Incluye: {(line.includes ?? []).map((part) => part.name).join(', ')}</p>
                                                )}
                                            </TD>
                                            <TD align="right">
                                                <input
                                                    type="number"
                                                    min={line.kind === 'service' ? 1 : 0.001}
                                                    step={line.kind === 'service' ? '1' : '0.001'}
                                                    value={line.quantity}
                                                    onChange={(event) => updateLine(line.key, 'quantity', Number(event.target.value))}
                                                    className="h-10 w-24 rounded-control border border-[var(--line)] bg-[var(--surface)] px-2 text-right font-mono text-[0.8125rem] tabular focus:border-[var(--accent)] focus:outline-none"
                                                />
                                                <span className="ml-1 text-[0.71875rem] text-[var(--muted)]">{UNIT_SHORT[line.unit] ?? ''}</span>
                                            </TD>
                                            <TD>
                                                {line.kind === 'service' ? (
                                                    <span className="text-[0.75rem] text-[var(--muted)]">Se alista por artículo</span>
                                                ) : (
                                                <select
                                                    value={line.substitution_policy}
                                                    onChange={(event) => updateLine(line.key, 'substitution_policy', event.target.value)}
                                                    className="h-10 rounded-control border border-[var(--line)] bg-[var(--surface)] px-2 text-[0.78125rem] focus:border-[var(--accent)] focus:outline-none"
                                                >
                                                    {POLICIES.map((policy) => (
                                                        <option key={policy.value} value={policy.value}>
                                                            {policy.label}
                                                        </option>
                                                    ))}
                                                </select>
                                                )}
                                            </TD>
                                            <TD align="right" className="whitespace-nowrap font-mono text-[0.8125rem] tabular">
                                                {money(Math.round(line.quantity * line.price))}
                                            </TD>
                                            <TD align="right">
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon={<TrashIcon size={15} />}
                                                    onClick={() => setLines((current) => current.filter((item) => item.key !== line.key))}
                                                />
                                            </TD>
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                        )}
                        {errors.items && <p className="mt-2 text-[0.78125rem] font-medium text-[var(--danger)]">{errors.items}</p>}
                    </Card>

                    {einvoice && (
                        <Card>
                            <CardHeader title="Factura electrónica" description="Si no se pide, la venta del pedido sale a consumidor final." />
                            <Toggle
                                checked={invoiceRequested}
                                onChange={toggleInvoice}
                                label="Factura a nombre del cliente o de su empresa"
                                hint="Se emite al entregar el pedido, con estos datos. No cambia la ficha del cliente."
                            />
                            {invoiceRequested && (
                                <div className="mt-4">
                                    <InvoiceDataForm
                                        value={invoice}
                                        onChange={setInvoice}
                                        errors={invoiceFieldErrors}
                                        documentTypes={einvoice.document_types}
                                        personTypes={einvoice.person_types}
                                        responsibilities={einvoice.responsibilities}
                                    />
                                </div>
                            )}
                        </Card>
                    )}
                </div>

                <div className="flex flex-col gap-4">
                    <Card>
                        <CardHeader title="Cliente y entrega" />
                        <div className="flex flex-col gap-4">
                            <Select
                                label="Cliente"
                                required
                                options={customers}
                                placeholder="Elige el cliente"
                                value={data.customer_id}
                                onChange={(event) => chooseCustomer(event.target.value)}
                                error={errors.customer_id}
                            />
                            <Input
                                label="Dirección de entrega"
                                required
                                value={data.delivery_address}
                                onChange={(event) => setData('delivery_address', event.target.value)}
                                error={errors.delivery_address}
                            />
                            <Textarea
                                label="Indicaciones"
                                value={data.delivery_notes}
                                onChange={(event) => setData('delivery_notes', event.target.value)}
                                error={errors.delivery_notes}
                            />
                            <Select
                                label="Franja de entrega"
                                options={slots
                                    .filter((slot) => !slot.full)
                                    .map((slot) => ({ value: slot.key, label: slot.label }))}
                                placeholder={slots.length === 0 ? 'La sede no maneja franjas' : 'Sin franja'}
                                disabled={slots.length === 0}
                                onChange={(event) => chooseSlot(event.target.value)}
                                error={errors.delivery_slot_start}
                            />
                            <Select
                                label="Medio de pago"
                                required
                                options={paymentMethods.map((method) => ({ value: method.value, label: method.label }))}
                                placeholder={paymentMethods.length === 0 ? 'Ningún medio sirve en esta sede' : undefined}
                                value={data.payment_method_id}
                                onChange={(event) => setData('payment_method_id', event.target.value === '' ? '' : Number(event.target.value))}
                                error={errors.payment_method_id}
                                hint={paymentMethods.length === 0 ? 'Enciende uno para la tienda en línea en Medios de pago.' : undefined}
                            />
                            <Input
                                label="Costo del domicilio"
                                type="number"
                                min={0}
                                value={data.delivery_fee}
                                onChange={(event) => setData('delivery_fee', Number(event.target.value))}
                                error={errors.delivery_fee}
                                prefix="$"
                            />
                        </div>

                        <div className="mt-4 rounded-control border border-[var(--line)] bg-[var(--surface-2)] p-3">
                            <div className="flex items-center justify-between text-[0.8125rem]">
                                <span className="text-[var(--muted)]">Artículos</span>
                                <span className="font-mono tabular">{number(lines.length)}</span>
                            </div>
                            <div className="mt-1 flex items-center justify-between text-[0.8125rem]">
                                <span className="text-[var(--muted)]">Subtotal</span>
                                <span className="font-mono tabular">{money(subtotal)}</span>
                            </div>
                            <div className="mt-1 flex items-center justify-between border-t border-[var(--line)] pt-2">
                                <span className="text-[0.875rem] font-semibold">Total</span>
                                <span className="font-mono text-[1.1875rem] font-semibold text-[var(--accent)] tabular">{money(subtotal + data.delivery_fee)}</span>
                            </div>
                        </div>

                        <Button type="submit" size="lg" block className="mt-4" loading={processing} disabled={lines.length === 0}>
                            Crear el pedido
                        </Button>
                    </Card>
                </div>
            </form>
        </AppLayout>
    );
}
