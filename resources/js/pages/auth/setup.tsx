import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

import SelfHostedSetupController from '@/actions/App/Http/Controllers/Auth/SelfHostedSetupController';
import { FormField } from '@/components/form-field';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import AuthLayout from '@/layouts/auth-layout';

/**
 * First-run setup of a self-hosted deployment (RUB-692). It runs once.
 */
export default function Setup({
    tokenConfigured,
}: {
    tokenConfigured: boolean;
}) {
    const { data, setData, post, processing, errors } = useForm({
        setup_token: '',
        organization: '',
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
    });

    const field = (name: keyof typeof data) => ({
        id: name,
        required: true,
        value: data[name],
        onChange: (event: React.ChangeEvent<HTMLInputElement>) =>
            setData(name, event.target.value),
        error: errors[name],
    });

    return (
        <>
            <Head title="Set up Artfct" />
            <Card>
                <CardHeader>
                    <CardTitle className="text-xl">Set up Artfct</CardTitle>
                    <CardDescription>
                        Create the first admin and organization. You can connect
                        your identity provider after this.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {tokenConfigured ? (
                        <form
                            className="flex flex-col gap-4"
                            onSubmit={(event: FormEvent) => {
                                event.preventDefault();
                                post(SelfHostedSetupController.store.url());
                            }}
                        >
                            <FormField
                                {...field('setup_token')}
                                label="Setup token"
                                type="password"
                                autoComplete="off"
                                hint="The ARTFCT_SETUP_TOKEN value from your deployment."
                            />
                            <FormField
                                {...field('organization')}
                                label="Organization name"
                                autoComplete="organization"
                                hint="Your web address is made from this name and stays the same if you rename it later."
                            />
                            <FormField
                                {...field('name')}
                                label="Your name"
                                autoComplete="name"
                            />
                            <FormField
                                {...field('email')}
                                label="Email"
                                type="email"
                                autoComplete="username"
                                hint="Use the address your identity provider knows you by."
                            />
                            <FormField
                                {...field('password')}
                                label="Password"
                                type="password"
                                autoComplete="new-password"
                                hint="At least 12 characters."
                            />
                            <FormField
                                {...field('password_confirmation')}
                                label="Password again"
                                type="password"
                                autoComplete="new-password"
                            />
                            <Button type="submit" disabled={processing}>
                                Create admin account
                            </Button>
                        </form>
                    ) : (
                        <Alert variant="warning" role="status">
                            Set ARTFCT_SETUP_TOKEN to a random value of at least
                            16 characters, restart Artfct, then reload this
                            page.
                        </Alert>
                    )}
                </CardContent>
            </Card>
        </>
    );
}

Setup.layout = (page: React.ReactNode) => <AuthLayout>{page}</AuthLayout>;
