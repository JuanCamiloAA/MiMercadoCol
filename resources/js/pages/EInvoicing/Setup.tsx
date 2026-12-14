import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Badge, PageHeader, Tabs } from '@/components/ui/Misc';
import AppLayout from '@/layouts/AppLayout';
import { MODULE_STATUS_TONE, isPlatformIssuer } from '@/lib/einvoicing';
import { usePermission } from '@/lib/permissions';
import EInvoicingTabs from '@/pages/EInvoicing/components/EInvoicingTabs';
import CompanyTab from '@/pages/EInvoicing/setup/CompanyTab';
import MappingsTab from '@/pages/EInvoicing/setup/MappingsTab';
import NumberingTab from '@/pages/EInvoicing/setup/NumberingTab';
import ProviderTab from '@/pages/EInvoicing/setup/ProviderTab';
import RulesTab from '@/pages/EInvoicing/setup/RulesTab';
import TestsTab from '@/pages/EInvoicing/setup/TestsTab';
import type { SetupProps, SetupTab } from '@/pages/EInvoicing/setup/types';
import type { PageProps } from '@/types';

/**
 * Facturación electrónica › Configuración. «Equivalencias» solo sale si el conector en uso las pide,
 * y «Pruebas» solo para quien puede enviarlas.
 */
export default function EInvoicingSetup(props: SetupProps) {
    const { can } = usePermission();
    const { errors } = usePage<PageProps>().props;
    // La plataforma como emisor no tiene caja ni ventas: sin «Reglas» (factura o POS, topes).
    const platform = isPlatformIssuer();

    const tabs: { value: SetupTab; label: string }[] = [
        { value: 'company', label: platform ? 'Plataforma' : 'Empresa' },
        { value: 'provider', label: 'Proveedor' },
        { value: 'numbering', label: 'Numeración' },
        ...(props.mappings.length > 0 ? [{ value: 'mappings' as const, label: 'Equivalencias' }] : []),
        ...(platform ? [] : [{ value: 'rules' as const, label: 'Reglas' }]),
        ...(can('einvoicing.setup.test') ? [{ value: 'tests' as const, label: 'Pruebas' }] : []),
    ];

    const [active, setActive] = useState<SetupTab>(tabs.some((tab) => tab.value === props.tab) ? props.tab : 'company');

    const change = (tab: SetupTab) => {
        setActive(tab);
        // La pestaña queda en la dirección: al guardar, el servidor vuelve a esta misma.
        const url = new URL(window.location.href);
        url.searchParams.set('tab', tab);
        window.history.replaceState(window.history.state, '', url.toString());
    };

    return (
        <AppLayout title="Configuración de facturación electrónica">
            <PageHeader
                title="Facturación electrónica"
                description={
                    platform
                        ? 'La plataforma como emisor de sus facturas de membresía: sus datos fiscales, el proveedor y la numeración.'
                        : 'Los datos del emisor, tu proveedor, la numeración y las reglas.'
                }
                actions={<Badge tone={MODULE_STATUS_TONE[props.profile.status]}>{props.profile.status_label}</Badge>}
            />

            <EInvoicingTabs active="setup" started />

            <Tabs tabs={tabs} active={active} onChange={change} className="mb-5" />

            {(errors.account || errors.status) && (
                <div className="mb-4 rounded-card border border-[var(--danger)]/40 bg-[var(--danger-soft)] px-4 py-3 text-[0.8125rem] text-[var(--danger)]">
                    {errors.account ?? errors.status}
                </div>
            )}

            {active === 'company' && <CompanyTab company={props.company} profile={props.profile} catalog={props.catalog} />}
            {active === 'provider' && <ProviderTab providers={props.providers} accounts={props.accounts} catalog={props.catalog} capabilityLabels={props.capabilityLabels} />}
            {active === 'numbering' && <NumberingTab ranges={props.ranges} catalog={props.catalog} stores={props.stores} registers={props.registers} numbering={props.numbering} />}
            {active === 'mappings' && <MappingsTab mappings={props.mappings} />}
            {active === 'rules' && !platform && <RulesTab rules={props.rules} />}
            {active === 'tests' && <TestsTab tests={props.tests} catalog={props.catalog} />}
        </AppLayout>
    );
}
