import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRightIcon, CheckCircleIcon, CircleIcon, InvoiceIcon, WarningCircleIcon, WarningIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Card, CardHeader, StatCard } from '@/components/ui/Card';
import { Badge, PageHeader } from '@/components/ui/Misc';
import { ConfirmDialog } from '@/components/ui/Modal';
import AppLayout from '@/layouts/AppLayout';
import { MODULE_STATUS_TONE, fiscalRoute, isPlatformIssuer } from '@/lib/einvoicing';
import { dateTime } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import EInvoicingTabs from '@/pages/EInvoicing/components/EInvoicingTabs';
import type { PageProps } from '@/types';

interface Profile {
    status: 'off' | 'setup' | 'live';
    status_label: string;
    activated_at: string | null;
    status_changed_at: string | null;
}

interface ChecklistItem {
    key: string;
    label: string;
    ok: boolean;
    blocking: boolean;
    hint: string | null;
    link: string | null;
}

interface Alert {
    key: string;
    tone: 'danger' | 'warn';
    message: string;
    link: string | null;
}

interface Account {
    provider_label: string;
    environment_label: string;
    label: string | null;
}

interface Props {
    profile: Profile | null;
    planAllows: boolean;
    checklist: ChecklistItem[];
    account: Account | null;
    today: { accepted: number; open: number; problems: number } | null;
    alerts: Alert[];
}

/**
 * Facturación electrónica › Resumen. Sin empezar: qué es y el botón «Empezar». En preparación: la
 * lista de lo que falta, cada cosa con su enlace. Activa: cómo va el día y las alertas.
 */
export default function EInvoicingIndex({ profile, planAllows, checklist, account, today, alerts }: Props) {
    const { can } = usePermission();
    const { errors } = usePage<PageProps>().props;
    // La plataforma como emisor de sus facturas de membresía: las mismas pantallas, otro texto.
    const platform = isPlatformIssuer();
    const canActivate = can('einvoicing.index.activate');
    const [turningOff, setTurningOff] = useState(false);
    const [busy, setBusy] = useState(false);

    const start = () => router.post(fiscalRoute('einvoicing.start'), {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const move = (status: 'live' | 'off' | 'setup') =>
        router.patch(
            fiscalRoute('einvoicing.status'),
            { status },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    setTurningOff(false);
                },
            },
        );

    const blocking = checklist.filter((item) => item.blocking && !item.ok).length;

    return (
        <AppLayout title="Facturación electrónica">
            <PageHeader
                title="Facturación electrónica"
                description={
                    platform
                        ? 'Las facturas de membresía y sus notas crédito salen como documento electrónico validado por la DIAN, por medio del proveedor tecnológico de la plataforma.'
                        : 'Opcional. Cada venta puede salir como documento electrónico validado por la DIAN, por medio de tu proveedor tecnológico.'
                }
                actions={profile ? <Badge tone={MODULE_STATUS_TONE[profile.status]}>{profile.status_label}</Badge> : undefined}
            />

            <EInvoicingTabs active="overview" started={profile !== null} />

            {!planAllows && !platform && (
                <div className="mb-4 rounded-card border border-[var(--warn)]/40 bg-[var(--warn-soft)] px-4 py-3 text-[0.8125rem] text-[var(--warn)]">
                    El plan de esta empresa no incluye la facturación electrónica: aunque quede activa, las ventas no emiten documento.
                </div>
            )}

            {errors.status && (
                <div className="mb-4 rounded-card border border-[var(--danger)]/40 bg-[var(--danger-soft)] px-4 py-3 text-[0.8125rem] text-[var(--danger)]">{errors.status}</div>
            )}

            {profile === null && (
                <Card className="max-w-3xl">
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-start">
                        <span className="grid size-12 shrink-0 place-items-center rounded-card bg-[var(--accent-soft)] text-[var(--accent)]">
                            <InvoiceIcon size={26} />
                        </span>
                        <div className="flex-1">
                            {platform ? (
                                <>
                                    <h2 className="text-[1.125rem] font-semibold">Factura electrónicamente las membresías</h2>
                                    <p className="mt-2 text-[0.875rem] leading-relaxed text-[var(--muted)]">
                                        Si la activas, cada factura de membresía sale como factura electrónica a nombre de la plataforma, y cada retiro con nota
                                        crédito sale como nota crédito electrónica que la referencia. El sistema le entrega cada documento al proveedor tecnológico, y
                                        él lo valida con la DIAN.
                                    </p>
                                    <p className="mt-2 text-[0.875rem] leading-relaxed text-[var(--muted)]">
                                        Necesitas una cuenta con un proveedor tecnológico, la resolución de numeración de la plataforma y sus datos fiscales. Mientras
                                        esté apagada, las facturas de membresía se siguen generando, sin documento electrónico.
                                    </p>
                                </>
                            ) : (
                                <>
                                    <h2 className="text-[1.125rem] font-semibold">Factura electrónicamente desde el sistema</h2>
                                    <p className="mt-2 text-[0.875rem] leading-relaxed text-[var(--muted)]">
                                        Es opcional. Si la activas, cada venta de la caja sale como documento equivalente electrónico POS (o como factura cuando el
                                        cliente la pide), y las devoluciones y anulaciones salen como notas. El sistema le entrega cada documento a tu proveedor
                                        tecnológico, y él lo valida con la DIAN.
                                    </p>
                                    <p className="mt-2 text-[0.875rem] leading-relaxed text-[var(--muted)]">
                                        Necesitas una cuenta con un proveedor tecnológico, tu resolución de numeración y los datos fiscales de la empresa. Si ya
                                        facturas con otro sistema, déjala apagada: nada cambia.
                                    </p>
                                </>
                            )}
                            {canActivate && (
                                <Button className="mt-4" onClick={start} loading={busy} icon={<ArrowRightIcon size={16} />}>
                                    Empezar
                                </Button>
                            )}
                        </div>
                    </div>
                </Card>
            )}

            {profile?.status === 'off' && (
                <Card className="max-w-3xl">
                    <CardHeader
                        title="La facturación electrónica está apagada"
                        description={
                            platform
                                ? 'Las facturas de membresía se siguen generando, sin documento electrónico. Lo que ya estaba numerado se sigue enviando. Al retomarla, todo lo configurado sigue ahí.'
                                : 'Las ventas salen como siempre, sin documento electrónico. Lo que ya estaba numerado se sigue enviando. Al retomarla, todo lo configurado sigue ahí.'
                        }
                    />
                    {canActivate && (
                        <Button className="mt-4" onClick={start} loading={busy}>
                            Retomar
                        </Button>
                    )}
                </Card>
            )}

            {profile?.status === 'setup' && (
                <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                    <Card>
                        <CardHeader
                            title="Lo que falta para activarla"
                            description={
                                platform
                                    ? 'Mientras tanto las facturas de membresía salen sin documento electrónico. Cuando la lista esté completa, actívala y las nuevas lo emitirán.'
                                    : 'Mientras tanto nada cambia en tus ventas. Cuando la lista esté completa, actívala y las ventas nuevas emitirán su documento.'
                            }
                        />
                        <ul className="mt-4 divide-y divide-[var(--line)]">
                            {checklist.map((item) => (
                                <li key={item.key} className="flex items-start gap-3 py-3">
                                    {item.ok ? (
                                        <CheckCircleIcon size={20} weight="fill" className="mt-0.5 shrink-0 text-[var(--accent)]" />
                                    ) : item.blocking ? (
                                        <CircleIcon size={20} className="mt-0.5 shrink-0 text-[var(--muted)]" />
                                    ) : (
                                        <WarningIcon size={20} weight="fill" className="mt-0.5 shrink-0 text-[var(--warn)]" />
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[0.875rem] font-medium">{item.label}</p>
                                        {item.hint && !item.ok && <p className="mt-0.5 text-[0.8125rem] text-[var(--muted)]">{item.hint}</p>}
                                    </div>
                                    {item.link && !item.ok && (
                                        <Link href={item.link} className="shrink-0 text-[0.8125rem] font-medium text-[var(--accent)] hover:underline">
                                            Resolver
                                        </Link>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </Card>

                    <Card>
                        <CardHeader title="Activar" />
                        <p className="mt-2 text-[0.8125rem] leading-relaxed text-[var(--muted)]">
                            {blocking === 0
                                ? platform
                                    ? 'Todo está listo. Desde que la actives, cada factura de membresía nueva emite su documento electrónico.'
                                    : 'Todo está listo. Desde que la actives, cada venta nueva emite su documento electrónico.'
                                : `Faltan ${blocking} requisito${blocking === 1 ? '' : 's'} para poder activarla.`}
                        </p>
                        {canActivate && (
                            <div className="mt-4 flex flex-wrap gap-2">
                                <Button onClick={() => move('live')} loading={busy} disabled={blocking > 0}>
                                    Activar
                                </Button>
                                <Button variant="secondary" onClick={() => move('off')} disabled={busy}>
                                    Dejarla apagada
                                </Button>
                            </div>
                        )}
                        {can('einvoicing.setup.view') && (
                            <ButtonLink href={fiscalRoute('einvoicing.setup')} variant="ghost" size="sm" className="mt-3">
                                Ir a la configuración
                            </ButtonLink>
                        )}
                    </Card>
                </div>
            )}

            {profile?.status === 'live' && (
                <div className="flex flex-col gap-4">
                    <Card>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p className="text-[0.875rem] font-semibold">Activa desde {profile.activated_at ? dateTime(profile.activated_at) : '—'}</p>
                                <p className="mt-1 text-[0.8125rem] text-[var(--muted)]">
                                    {account ? `${account.label || account.provider_label} · ${account.environment_label}` : 'Sin cuenta de producción en uso.'}
                                </p>
                            </div>
                            {canActivate && (
                                <Button variant="outline" onClick={() => setTurningOff(true)}>
                                    Apagar
                                </Button>
                            )}
                        </div>
                    </Card>

                    {today && (
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Link href={fiscalRoute('einvoicing.documents.index', { status: 'accepted' })}>
                                <StatCard label="Aceptados hoy" value={today.accepted} tone="accent" caption="Validados por la DIAN" />
                            </Link>
                            <Link href={fiscalRoute('einvoicing.documents.index', { status: 'open' })}>
                                <StatCard label="En proceso" value={today.open} tone="neutral" caption="Esperando respuesta" />
                            </Link>
                            <Link href={fiscalRoute('einvoicing.documents.index', { status: 'problems' })}>
                                <StatCard label="Con problemas" value={today.problems} tone={today.problems > 0 ? 'danger' : 'neutral'} caption="Rechazados o con fallas" />
                            </Link>
                        </div>
                    )}
                </div>
            )}

            {profile && alerts.length > 0 && (
                <Card className="mt-4">
                    <CardHeader title="Alertas" />
                    <ul className="mt-3 flex flex-col gap-2">
                        {alerts.map((alert) => (
                            <li
                                key={alert.key}
                                className={`flex items-center justify-between gap-3 rounded-control border px-3 py-2 text-[0.8125rem] ${
                                    alert.tone === 'danger' ? 'border-[var(--danger)]/30 bg-[var(--danger-soft)]' : 'border-[var(--warn)]/30 bg-[var(--warn-soft)]'
                                }`}
                            >
                                <span className="flex items-center gap-2">
                                    <WarningCircleIcon size={16} weight="fill" className={alert.tone === 'danger' ? 'text-[var(--danger)]' : 'text-[var(--warn)]'} />
                                    {alert.message}
                                </span>
                                {alert.link && (
                                    <Link href={alert.link} className="shrink-0 font-medium hover:underline">
                                        Ver
                                    </Link>
                                )}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            <ConfirmDialog
                open={turningOff}
                onClose={() => setTurningOff(false)}
                onConfirm={() => move('off')}
                loading={busy}
                title="Apagar la facturación electrónica"
                message={`${platform ? 'Las facturas de membresía nuevas' : 'Las ventas nuevas'} dejan de emitir documento electrónico desde ya. Lo que ya está numerado se sigue enviando al proveedor. Puedes retomarla cuando quieras sin perder la configuración.`}
                confirmLabel="Apagarla"
            />
        </AppLayout>
    );
}
