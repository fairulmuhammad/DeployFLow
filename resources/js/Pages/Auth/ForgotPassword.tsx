import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import AuthLayout from '../../Layouts/AuthLayout';

interface ForgotPasswordProps {
    status?: string | null;
}

export default function ForgotPassword({ status }: ForgotPasswordProps) {
    const { data, setData, post, processing, errors } = useForm({
        email: '',
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        post('/forgot-password');
    };

    return (
        <AuthLayout
            title="Reset your password"
            description="Enter your email address and we will send a single-use reset link."
        >
            <Head title="Reset your password" />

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

                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <Link
                        href="/login"
                        className="text-sm font-medium text-muted underline-offset-4 hover:text-accent hover:underline"
                    >
                        Back to sign in
                    </Link>

                    <Button type="submit" disabled={processing}>
                        {processing ? 'Sending…' : 'Send reset link'}
                    </Button>
                </div>
            </form>
        </AuthLayout>
    );
}
