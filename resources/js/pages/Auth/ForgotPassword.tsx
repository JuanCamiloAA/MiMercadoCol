import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import AuthLayout, { AuthInput, AuthStatus } from '@/layouts/AuthLayout';

interface ForgotPasswordProps {
    status: string | null;
}

export default function ForgotPassword({ status }: ForgotPasswordProps) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(route('password.email'));
    };

    return (
        <AuthLayout
            title="Recuperar la contraseña"
            heading="Recuperar la contraseña"
            subheading="Te enviamos un enlace al correo de tu cuenta"
            footer={
                <Link href={route('login')} className="font-medium text-[var(--accent)] hover:underline">
                    Volver a entrar
                </Link>
            }
        >
            {status && <AuthStatus>{status}</AuthStatus>}

            <form onSubmit={submit} className="flex flex-col gap-4">
                <AuthInput
                    label="Correo electrónico"
                    type="email"
                    autoComplete="email"
                    autoFocus
                    value={data.email}
                    onChange={(event) => setData('email', event.target.value)}
                    error={errors.email}
                    placeholder="nombre@empresa.com"
                />

                <Button type="submit" size="lg" block loading={processing}>
                    Enviar el enlace
                </Button>
            </form>
        </AuthLayout>
    );
}
