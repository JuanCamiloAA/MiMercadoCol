import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, CheckCircleIcon } from '@phosphor-icons/react';
import { type ComponentProps, type CSSProperties, type ReactNode, useEffect, useState } from 'react';
import { BrandMark } from '@/components/brand/BrandMark';
import { BrandStyle } from '@/components/brand/BrandStyle';
import { Input } from '@/components/ui/Field';
import { ThemeToggle } from '@/components/ui/ThemeToggle';
import { useFlash } from '@/hooks/use-flash';
import { useSurface } from '@/hooks/use-surface';
import { type ThemePreference, useTheme } from '@/hooks/use-theme';
import { panelSurface } from '@/lib/brand';
import { cn } from '@/lib/cn';
import type { BrandProps, PageProps } from '@/types';

interface AuthLayoutProps {
    title: string;
    heading: string;
    subheading?: string;
    children: ReactNode;
    footer?: ReactNode;
}

const ZONE = 'America/Bogota';

/**
 * Pantallas de ingreso: el panel de la marca (toldo, logo y saludo de la hora) y, al lado, el
 * formulario. En el celular el panel queda arriba y el formulario sube encima como una hoja.
 * Llevan la marca de la única empresa activa; con varias, la de la plataforma.
 */
export default function AuthLayout({ title, heading, subheading, children, footer }: AuthLayoutProps) {
    const { brand, auth } = usePage<PageProps>().props;
    const surface = panelSurface(brand ?? null);

    useTheme(surface.default_theme, !surface.allow_theme_toggle);
    useSurface('panel');
    useFlash();

    const name = brand?.display_name ?? 'La Canasta';
    const signature = brand?.tagline ? `${name} · ${brand.tagline}` : name;
    // Quien ya entró (cambio de contraseña) no tiene a qué volver en la landing.
    const landing = auth.user ? null : route('home');
    const theme = surface.allow_theme_toggle ? surface.default_theme : null;
    const panelStyle = { '--auth-brand': brand?.theme_color } as CSSProperties;

    return (
        <div className="flex min-h-dvh flex-col bg-[var(--surface)] lg:grid lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
            <Head title={title} />
            <BrandStyle />

            <div data-auth-panel style={panelStyle} className="relative flex flex-col pb-9 lg:min-h-dvh lg:pb-0">
                <div aria-hidden="true" className="auth-awning-shadow">
                    <div className="auth-awning" />
                </div>

                <div className="px-3 pt-1 sm:px-6 lg:hidden">
                    <AuthUtilities landing={landing} theme={theme} />
                </div>

                <div className="flex flex-1 flex-col gap-3.5 px-5 pt-1.5 sm:px-8 lg:gap-0 lg:px-12 lg:pt-12 lg:pb-12 xl:px-16 2xl:px-20">
                    <PanelLogo brand={brand ?? null} name={name} />
                    {/* En el computador el saludo se asienta abajo, con la firma, y deja aire bajo el toldo. */}
                    <div className="lg:mt-auto">
                        <Greeting />
                        <p className="mt-12 hidden border-t border-[var(--line)] pt-5 text-[0.8125rem] text-[var(--muted)] lg:block">{signature}</p>
                    </div>
                </div>
            </div>

            <main className="relative -mt-5 flex flex-1 flex-col rounded-t-sheet bg-[var(--surface)] lg:mt-0 lg:rounded-none">
                <div className="hidden px-8 pt-6 lg:block xl:px-12">
                    <AuthUtilities landing={landing} theme={theme} />
                </div>

                {/* En el celular el formulario va arriba, cerca del pulgar y del teclado; con espacio, al centro. */}
                <div className="flex flex-1 justify-center px-5 pt-7 pb-10 sm:items-center sm:px-8 lg:py-12">
                    <div className="w-full max-w-[24rem]">
                        <h1 className="text-[1.625rem] leading-[1.15] text-balance text-[var(--text)] lg:text-[2rem]">{heading}</h1>
                        {subheading && <p className="mt-2 text-[0.9375rem] text-[var(--muted)]">{subheading}</p>}

                        <div className="mt-6 lg:mt-7">{children}</div>

                        {footer && <div className="mt-6 text-[0.8125rem] text-[var(--muted)]">{footer}</div>}
                    </div>
                </div>

                <p className="px-5 pb-6 text-center text-[0.75rem] text-[var(--muted)] lg:hidden">{signature}</p>
            </main>
        </div>
    );
}

/** Los campos del ingreso: 44 px para el dedo (también se entra desde la caja) y letra de 16 px para que el celular no acerque la pantalla al tocarlos. */
export function AuthInput({ className, ...props }: ComponentProps<typeof Input>) {
    return <Input big className={cn('text-base', className)} {...props} />;
}

/** El aviso de la sesión arriba del formulario: contraseña cambiada, enlace enviado. */
export function AuthStatus({ children }: { children: ReactNode }) {
    return (
        <div
            role="status"
            className="mb-5 flex items-start gap-2.5 rounded-control border border-[var(--accent)]/30 bg-[var(--accent-soft)] px-3 py-2.5 text-[0.8125rem] leading-snug text-[var(--accent)]"
        >
            <CheckCircleIcon size={18} weight="fill" aria-hidden="true" className="mt-px shrink-0" />
            <span>{children}</span>
        </div>
    );
}

/** «Volver al inicio» (la landing) y el interruptor de tema, si la empresa lo deja a la vista. */
function AuthUtilities({ landing, theme }: { landing: string | null; theme: ThemePreference | null }) {
    return (
        <div className="flex min-h-11 items-center justify-between gap-3">
            {landing ? (
                // Enlace normal, no de Inertia: la landing es de la plataforma y se carga entera, igual
                // que su botón de ingreso trae hasta aquí.
                <a
                    href={landing}
                    className="group -ml-1 inline-flex h-10 items-center gap-2 rounded-control px-2.5 text-[0.875rem] font-medium text-[var(--muted)] transition-colors hover:bg-[var(--surface-2)] hover:text-[var(--text)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)]"
                >
                    <ArrowLeftIcon
                        size={16}
                        weight="bold"
                        aria-hidden="true"
                        className="transition-transform duration-150 group-hover:-translate-x-0.5 motion-reduce:transition-none"
                    />
                    Volver al inicio
                </a>
            ) : (
                <span />
            )}
            {theme && <ThemeToggle fallback={theme} />}
        </div>
    );
}

/**
 * Sobre el fondo hondo va el logo para fondo oscuro. Si solo hay el claro, va en su letrero blanco,
 * como el aviso de la tienda, para que se lea aunque sus letras sean oscuras.
 */
function PanelLogo({ brand, name }: { brand: BrandProps | null; name: string }) {
    if (brand?.logo_dark_url) {
        return (
            <img
                src={brand.logo_dark_url}
                alt={name}
                className="h-8 w-auto max-w-[13rem] self-start object-contain object-left lg:h-12 lg:max-w-[17rem]"
            />
        );
    }

    if (brand?.logo_light_url) {
        return (
            <span className="self-start rounded-control bg-white px-3.5 py-2.5 shadow-[0_4px_16px_rgb(0_0_0/0.2)]">
                <img src={brand.logo_light_url} alt={name} className="h-7 w-auto max-w-[12rem] object-contain lg:h-9" />
            </span>
        );
    }

    return (
        <span className="flex items-center gap-3 self-start">
            <BrandMark className="size-10 rounded-control lg:size-12" iconClassName="size-6 lg:size-7" />
            <span className="font-display text-[1.25rem] font-bold tracking-[-0.015em] lg:text-[1.5rem]">{name}</span>
        </span>
    );
}

/** El saludo y la fecha de Bogotá, como el aviso de «abierto» de la mañana. Se pone al día cada medio minuto. */
function Greeting() {
    const now = useNow(30_000);
    const day = new Intl.DateTimeFormat('es-CO', { weekday: 'long', day: 'numeric', month: 'long', timeZone: ZONE }).format(now);
    const time = new Intl.DateTimeFormat('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: ZONE }).format(now);

    return (
        <div>
            <p className="font-display text-[1.625rem] leading-[1.02] font-bold tracking-[-0.025em] text-balance lg:text-[3.5rem] xl:text-[4.25rem] 2xl:text-[5rem]">
                {greetingFor(now)}.
            </p>
            <p className="mt-1.5 text-[0.875rem] text-[var(--muted)] lg:mt-4 lg:text-[1.0625rem]">
                {day.charAt(0).toUpperCase() + day.slice(1)} ·{' '}
                <time dateTime={now.toISOString()} className="tabular-nums">
                    {time}
                </time>
            </p>
        </div>
    );
}

function greetingFor(date: Date): string {
    const hour = Number(new Intl.DateTimeFormat('es-CO', { hour: 'numeric', hourCycle: 'h23', timeZone: ZONE }).format(date));

    if (hour >= 5 && hour < 12) {
        return 'Buenos días';
    }

    return hour >= 12 && hour < 19 ? 'Buenas tardes' : 'Buenas noches';
}

function useNow(everyMs: number): Date {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), everyMs);

        return () => window.clearInterval(timer);
    }, [everyMs]);

    return now;
}
