import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { Card, CardHeader } from '@/components/ui/Card';
import { Input, Select, Toggle } from '@/components/ui/Field';
import { money, number } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import type { RulesData } from './types';

/** Pestaña «Reglas»: los ajustes `einvoicing.*` de la empresa. */
export default function RulesTab({ rules }: { rules: RulesData }) {
    const { can } = usePermission();
    const canEdit = can('einvoicing.setup.edit');
    const form = useForm({
        einvoicing: {
            pos_document: rules.values.pos_document,
            invoice_threshold_uvt: String(rules.values.invoice_threshold_uvt ?? 0),
            pos_wait_seconds: String(rules.values.pos_wait_seconds ?? 4),
            email_buyer: Boolean(rules.values.email_buyer),
            delivery_code: rules.values.delivery_code ?? 'DOMICILIO',
        },
    });
    const errors = form.errors as Record<string, string | undefined>;
    const set = <K extends keyof typeof form.data.einvoicing>(key: K, value: (typeof form.data.einvoicing)[K]) =>
        form.setData('einvoicing', { ...form.data.einvoicing, [key]: value });

    const uvts = Number(form.data.einvoicing.invoice_threshold_uvt || 0);
    const threshold = rules.uvt_value && uvts > 0 ? uvts * rules.uvt_value : null;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route('einvoicing.rules.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit}>
            <Card className="max-w-3xl">
                <CardHeader title="Reglas" description="Qué sale de la caja, desde cuándo se factura y qué recibe el cliente." />
                <fieldset disabled={!canEdit} className="mt-4 grid gap-4">
                    <Select
                        label="Qué sale de la caja cuando nadie pide factura"
                        options={[
                            { value: 'pos', label: 'Documento equivalente electrónico POS' },
                            { value: 'invoice', label: 'Factura electrónica a consumidor final' },
                        ]}
                        value={form.data.einvoicing.pos_document}
                        onChange={(event) => set('pos_document', event.target.value as 'pos' | 'invoice')}
                        error={errors['einvoicing.pos_document']}
                    />
                    <Input
                        label="Facturar desde (UVT)"
                        inputMode="numeric"
                        value={form.data.einvoicing.invoice_threshold_uvt}
                        onChange={(event) => set('invoice_threshold_uvt', event.target.value.replace(/\D/g, ''))}
                        error={errors['einvoicing.invoice_threshold_uvt']}
                        hint={
                            uvts === 0
                                ? 'En cero no hay tope: la caja factura solo cuando el cliente lo pide o la venta es a crédito.'
                                : rules.uvt_value
                                  ? `Con la UVT de ${rules.uvt_year ?? 'este año'} (${money(rules.uvt_value)}), las ventas desde ${money(threshold)} salen como factura.`
                                  : 'La plataforma todavía no ha cargado el valor de la UVT: el tope no se aplica hasta entonces.'
                        }
                    />
                    <Input
                        label="Espera de la caja (segundos)"
                        inputMode="numeric"
                        value={form.data.einvoicing.pos_wait_seconds}
                        onChange={(event) => set('pos_wait_seconds', event.target.value.replace(/\D/g, ''))}
                        error={errors['einvoicing.pos_wait_seconds']}
                        hint={`Cuánto espera la caja la respuesta antes de imprimir. De 0 a 15. Hoy: ${number(Number(form.data.einvoicing.pos_wait_seconds || 0))} s.`}
                    />
                    <Toggle
                        checked={form.data.einvoicing.email_buyer}
                        onChange={(checked) => set('email_buyer', checked)}
                        label="Enviar el documento al correo del cliente"
                        hint="Solo cuando la factura va a su nombre y tiene correo. Al consumidor final no se le envía."
                        disabled={!canEdit}
                    />
                    <Input
                        label="Código de la línea de domicilio"
                        maxLength={60}
                        value={form.data.einvoicing.delivery_code}
                        onChange={(event) => set('delivery_code', event.target.value)}
                        error={errors['einvoicing.delivery_code']}
                        hint="El domicilio no es un artículo: este es el código con que sale en el documento."
                    />
                </fieldset>
                {canEdit && (
                    <div className="mt-5 flex justify-end">
                        <Button type="submit" loading={form.processing}>
                            Guardar
                        </Button>
                    </div>
                )}
            </Card>
        </form>
    );
}
