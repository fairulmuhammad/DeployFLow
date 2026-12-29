import type { FormEvent } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { cardClass, cardPaddingClass } from '../../lib/ui';
import type { SharedProps } from '../../types';

interface ProfileProps {
    mustVerifyEmail: boolean;
}

export default function Profile({ mustVerifyEmail }: ProfileProps) {
    const { auth } = usePage<SharedProps>().props;
    const user = auth.user;

    const profileForm = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
    });

    const passwordForm = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const resendForm = useForm({});

    const submitProfile = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        profileForm.patch('/settings/profile', { preserveScroll: true });
    };

    const submitPassword = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        passwordForm.patch('/settings/profile', {
            preserveScroll: true,
            onSuccess: () => passwordForm.reset(),
            onError: () => passwordForm.reset('password', 'password_confirmation'),
        });
    };

    return (
        <AppLayout title="Profile" description="Update your account details and password.">
            <Head title="Profile" />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="user" className="h-4 w-4 text-muted" />
                        Account
                    </h2>

                    {mustVerifyEmail && (
                        <div className="mt-4">
                            {user?.email_verified_at ? (
                                <Alert tone="success">
                                    <span className="flex items-center gap-1.5">
                                        <Icon name="check" className="h-4 w-4" strokeWidth={2} />
                                        Your email address is verified.
                                    </span>
                                </Alert>
                            ) : (
                                <Alert tone="warning">
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <span>Your email address is not verified.</span>

                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => resendForm.post('/email/verification-notification')}
                                            disabled={resendForm.processing}
                                        >
                                            {resendForm.processing ? 'Sending…' : 'Resend verification link'}
                                        </Button>
                                    </div>
                                </Alert>
                            )}
                        </div>
                    )}

                    <form onSubmit={submitProfile} className="mt-5 max-w-xl space-y-4">
                        <FormField label="Name" htmlFor="name" error={profileForm.errors.name}>
                            <TextInput
                                id="name"
                                type="text"
                                name="name"
                                value={profileForm.data.name}
                                autoComplete="name"
                                required
                                onChange={(event) => profileForm.setData('name', event.target.value)}
                            />
                        </FormField>

                        <FormField
                            label="Email address"
                            htmlFor="email"
                            error={profileForm.errors.email}
                            help="Changing this address requires verifying it again."
                        >
                            <TextInput
                                id="email"
                                type="email"
                                name="email"
                                value={profileForm.data.email}
                                autoComplete="email"
                                required
                                onChange={(event) => profileForm.setData('email', event.target.value)}
                            />
                        </FormField>

                        <div className="flex justify-end">
                            <Button type="submit" disabled={profileForm.processing}>
                                {profileForm.processing ? 'Saving…' : 'Save account'}
                            </Button>
                        </div>
                    </form>
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="lock" className="h-4 w-4 text-muted" />
                        Password
                    </h2>
                    <p className="mt-1.5 text-sm text-muted">
                        Use at least 12 characters. You will stay signed in on this device.
                    </p>

                    <form onSubmit={submitPassword} className="mt-5 max-w-xl space-y-4">
                        <FormField
                            label="Current password"
                            htmlFor="current_password"
                            error={passwordForm.errors.current_password}
                        >
                            <TextInput
                                id="current_password"
                                type="password"
                                name="current_password"
                                value={passwordForm.data.current_password}
                                autoComplete="current-password"
                                onChange={(event) => passwordForm.setData('current_password', event.target.value)}
                            />
                        </FormField>

                        <FormField label="New password" htmlFor="password" error={passwordForm.errors.password}>
                            <TextInput
                                id="password"
                                type="password"
                                name="password"
                                value={passwordForm.data.password}
                                autoComplete="new-password"
                                onChange={(event) => passwordForm.setData('password', event.target.value)}
                            />
                        </FormField>

                        <FormField
                            label="Confirm new password"
                            htmlFor="password_confirmation"
                            error={passwordForm.errors.password_confirmation}
                        >
                            <TextInput
                                id="password_confirmation"
                                type="password"
                                name="password_confirmation"
                                value={passwordForm.data.password_confirmation}
                                autoComplete="new-password"
                                onChange={(event) =>
                                    passwordForm.setData('password_confirmation', event.target.value)
                                }
                            />
                        </FormField>

                        <div className="flex justify-end">
                            <Button type="submit" disabled={passwordForm.processing}>
                                {passwordForm.processing ? 'Updating…' : 'Update password'}
                            </Button>
                        </div>
                    </form>
                </section>
            </div>
        </AppLayout>
    );
}
