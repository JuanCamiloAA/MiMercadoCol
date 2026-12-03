import { Link, useForm, usePage } from '@inertiajs/react';
import { EyeIcon, EyeSlashIcon } from '@phosphor-icons/react';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Checkbox } from '@/components/ui/Field';
import AuthLayout, { AuthInput, AuthStatus } from '@/layouts/AuthLayout';
import { cn } from '@/lib/cn';
import type { PageProps } from '@/types';

type LoginMode = 'email' | 'document';

const MODES: { value: LoginMode; label: string }[] = [
    { value: 'email', label: 'Correo' },
    { value: 'document', label: 'Documento' },
];

interface LoginProps {
    canResetPassword: boolean;
    status: string | null;
}

export default function Login({ canResetPassword, status }: LoginProps) {
    const [showPassword, setShowPassword] = useState(false);
    const brandName = usePage<PageProps>().props.brand?.display_name ?? 'La Canasta';

    const { data, setData, post, processing, errors, reset } = useForm({
        login_mode: 'email' as LoginMode,
        email: '',
        document: '',
        password: '',
        remember: false as boolean,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    const switchMode = (mode: LoginMode) => {
        setData((current) => ({ ...current, login_mode: mode }));
    };

    return (
        <AuthLayout title="Entrar" heading={`Entrar a ${brandName}`} subheading="Usa tu correo o tu documento para ingresar">
            {status && <AuthStatus>{status}</AuthStatus>}

            <div role="group" aria-label="Entrar con" className="relative mb-5 grid grid-cols-2 rounded-control bg-[var(--surface-2)] p-1">
                {/* La pastilla se desliza a la opción elegida: el cambio se ve, no salta. */}
                <span
                    aria-hidden="true"
                    className={cn(
                        'absolute inset-y-1 left-1 w-[calc(50%-0.25rem)] rounded-chip bg-[var(--surface)] shadow-sm transition-transform duration-200 ease-out motion-reduce:transition-none',
                        data.login_mode === 'document' && 'translate-x-full',
                    )}
                />
                {MODES.map((mode) => (
                    <button
                        key={mode.value}
                        type="button"
                        aria-pressed={data.login_mode === mode.value}
                        onClick={() => switchMode(mode.value)}
                        className={cn(
                            'relative h-9 rounded-chip text-[0.8125rem] font-medium transition-colors',
                            'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)]',
                            data.login_mode === mode.value ? 'text-[var(--text)]' : 'text-[var(--muted)] hover:text-[var(--text)]',
                        )}
                    >
                        {mode.label}
                    </button>
                ))}
            </div>

            <form onSubmit={submit} className="flex flex-col gap-4">
                {data.login_mode === 'email' ? (
                    <AuthInput
                        label="Correo electrónico"
                        type="email"
                        autoComplete="username"
                        autoFocus
                        value={data.email}
                        onChange={(event) => setData('email', event.target.value)}
                        error={errors.email}
                        placeholder="nombre@empresa.com"
                    />
                ) : (
                    <AuthInput
                        label="Número de documento"
                        type="text"
                        inputMode="numeric"
                        autoComplete="username"
                        autoFocus
                        value={data.document}
                        onChange={(event) => setData('document', event.target.value)}
                        error={errors.document}
                        placeholder="1020304050"
                    />
                )}

                <div className="relative">
                    <AuthInput
                        label="Contraseña"
                        type={showPassword ? 'text' : 'password'}
                        autoComplete="current-password"
                        value={data.password}
                        onChange={(event) => setData('password', event.target.value)}
                        error={errors.password}
                        suffix={
                            <button
                                type="button"
                                onClick={() => setShowPassword((visible) => !visible)}
                                aria-label={showPassword ? 'Ocultar la contraseña' : 'Mostrar la contraseña'}
                                className="-mr-2 grid size-9 place-items-center rounded-chip text-[var(--muted)] transition-colors hover:bg-[var(--surface-2)] hover:text-[var(--text)] focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[var(--accent)]"
                            >
                                {showPassword ? <EyeSlashIcon size={18} /> : <EyeIcon size={18} />}
                            </button>
                        }
                    />
                    {/* Junto al campo, que es donde uno se da cuenta de que no la recuerda. Va después del
                        campo en el DOM para que Tab pase del correo a la contraseña. */}
                    {canResetPassword && (
                        <Link
                            href={route('password.request')}
                            className="absolute top-0 right-0 rounded-chip text-[0.8125rem] font-medium text-[var(--accent)] underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)]"
                        >
                            ¿Olvidaste tu contraseña?
                        </Link>
                    )}
                </div>

                <Checkbox label="Recordarme en este equipo" checked={data.remember} onChange={(event) => setData('remember', event.target.checked)} />

                <Button type="submit" size="lg" block loading={processing} className="mt-1">
                    Entrar
                </Button>
            </form>
        </AuthLayout>
    );
}
