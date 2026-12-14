import { Link } from '@inertiajs/react';
import { cn } from '@/lib/cn';
import { fiscalRoute } from '@/lib/einvoicing';
import { usePermission } from '@/lib/permissions';

const TABS = [
    { key: 'overview', label: 'Resumen', route: 'einvoicing.index', permission: 'einvoicing.index.view' },
    { key: 'setup', label: 'Configuración', route: 'einvoicing.setup', permission: 'einvoicing.setup.view' },
    { key: 'documents', label: 'Documentos', route: 'einvoicing.documents.index', permission: 'einvoicing.documents.view' },
] as const;

export type EInvoicingTab = (typeof TABS)[number]['key'] | 'providers';

/**
 * Las secciones del módulo. «Configuración» sale solo cuando la empresa ya empezó (sin fila no hay
 * nada que configurar), y cada una solo con su permiso.
 *
 * En la plataforma son las mismas pantallas con la plataforma como emisor de sus facturas de
 * membresía, más «Conectores» (lo que pueden usar las empresas y el emisor).
 */
export default function EInvoicingTabs({ active, started }: { active: EInvoicingTab; started: boolean }) {
    const { can } = usePermission();
    const platform = Boolean(route().current('platform.einvoicing.*'));
    const visible = TABS.filter((tab) => can(tab.permission) && (tab.key !== 'setup' || started)).map((tab) => ({
        key: tab.key as EInvoicingTab,
        label: platform && tab.key === 'overview' ? 'Facturación de la plataforma' : tab.label,
        href: platform ? route(`platform.einvoicing.issuer.${tab.route.replace(/^einvoicing\./, '')}`) : fiscalRoute(tab.route),
    }));

    if (platform && can('platform.einvoicing.view')) {
        visible.unshift({ key: 'providers', label: 'Conectores', href: route('platform.einvoicing.index') });
    }

    if (visible.length < 2) {
        return null;
    }

    return (
        <nav className="mb-5 flex flex-wrap items-center gap-1 border-b border-[var(--line)]" aria-label="Secciones de facturación electrónica">
            {visible.map((tab) => (
                <Link
                    key={tab.key}
                    href={tab.href}
                    preserveScroll
                    className={cn(
                        '-mb-px flex items-center gap-2 border-b-2 px-3 py-2.5 text-[0.8125rem] font-medium transition-colors',
                        active === tab.key ? 'border-[var(--accent)] text-[var(--accent)]' : 'border-transparent text-[var(--muted)] hover:text-[var(--text)]',
                    )}
                >
                    {tab.label}
                </Link>
            ))}
        </nav>
    );
}
