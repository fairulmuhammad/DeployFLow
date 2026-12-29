import { Head, Link, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import AuthLayout from '../../Layouts/AuthLayout';

interface VerifyEmailProps {
    status?: string | null;
}

export default function VerifyEmail({ status }: VerifyEmailProps) {
    const { post, processing } = useForm({});

    const resend = () => {
        post('/email/verification-notification');
    };

    return (
        <AuthLayout
            title="Verify your email address"
            description="We sent a signed link to your inbox. Open it to activate your account."
        >
            <Head title="Verify your email address" />

            {status && (
                <div className="mb-4">
                    <Alert tone="success">{status}</Alert>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-4">
                <Button type="button" onClick={resend} disabled={processing}>
                    {processing ? 'Sending…' : 'Resend verification link'}
                </Button>

                <Link
                    href="/logout"
                    method="post"
                    as="button"
                    className="text-sm font-medium text-muted underline-offset-4 hover:text-accent hover:underline"
                >
                    Log out
                </Link>
            </div>
        </AuthLayout>
    );
}
