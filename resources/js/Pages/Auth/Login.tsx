import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import AuthLayout from '../../Layouts/AuthLayout';

interface LoginProps {
    status?: string | null;
}

export default function Login({ status }: LoginProps) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        post('/login', {
            onFinish: () => reset('password'),
        });
    };

    return (
        <AuthLayout title="Sign in" description="Use your DeployFlow account to continue.">
            <Head title="Sign in" />

            {status && (
                <div className="mb-4">
                    <Alert tone="success">{status}</Alert>
                </div>
            )}

            <form onSubmit={submit} className="space-y-4">
                <FormField label="Email address" htmlFor="email" error={errors.email}>
                    <TextInput
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        autoComplete="email"
                        autoFocus
                        required
                        onChange={(event) => setData('email', event.target.value)}
                    />
                </FormField>

                <FormField label="Password" htmlFor="password" error={errors.password}>
                    <TextInput
                        id="password"
                        type="password"
                        name="password"
                        value={data.password}
                        autoComplete="current-password"
                        required
                        onChange={(event) => setData('password', event.target.value)}
                    />
                </FormField>

                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <Link
                        href="/forgot-password"
                        className="text-sm font-medium text-muted underline-offset-4 hover:text-accent hover:underline"
                    >
                        Forgot your password?
                    </Link>

                    <Button type="submit" disabled={processing}>
                        {processing ? 'Signing in…' : 'Sign in'}
                    </Button>
                </div>
            </form>

            <p className="mt-6 border-t border-default pt-5 text-sm text-muted">
                No account?{' '}
                <Link
                    href="/register"
                    className="font-medium text-accent underline-offset-4 hover:underline"
                >
                    Create one
                </Link>
                .
            </p>
        </AuthLayout>
    );
}
