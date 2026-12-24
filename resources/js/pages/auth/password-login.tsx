import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';

import PasswordLoginController from '@/actions/App/Http/Controllers/Auth/PasswordLoginController';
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
import sso from '@/routes/sso';

interface Props {
    ssoTeams: { name: string; slug: string }[];
}

/**
 * Sign-in for a self-hosted deployment without WorkOS (RUB-692).
 */
export default function PasswordLogin({ ssoTeams }: Props) {
    const ssoError = usePage().props.errors.sso;
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(PasswordLoginController.url(), {
            onError: () => reset('password'),
        });
    };

    return (
        <>
            <Head title="Log in" />
            <Card>
                <CardHeader>
                    <CardTitle className="text-xl">
                        Continue to Artfct
                    </CardTitle>
                    {ssoTeams.length > 0 && (
                        <CardDescription>
                            Use your organization&apos;s single sign-on, or a
                            password if you have one.
                        </CardDescription>
                    )}
                </CardHeader>
                <CardContent className="flex flex-col gap-5">
                    {ssoError && (
                        <Alert variant="destructive">{ssoError}</Alert>
                    )}
                    {ssoTeams.length > 0 && (
                        <div className="flex flex-col gap-2 border-b border-border pb-5">
                            {ssoTeams.map((team) => (
                                <Button key={team.slug} asChild>
                                    <a
                                        href={sso.login.url({
                                            team: team.slug,
                                        })}
                                    >
                                        <span className="truncate">
                                            Continue with {team.name}
                                        </span>
                                    </a>
                                </Button>
                            ))}
                        </div>
                    )}
                    <form className="flex flex-col gap-3" onSubmit={submit}>
                        <FormField
                            id="email"
                            label="Email"
                            type="email"
                            autoComplete="username"
                            required
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            error={errors.email}
                        />
                        <FormField
                            id="password"
                            label="Password"
                            type="password"
                            autoComplete="current-password"
                            required
                            value={data.password}
                            onChange={(e) =>
                                setData('password', e.target.value)
                            }
                            error={errors.password}
                        />
                        <Button
                            type="submit"
                            variant={
                                ssoTeams.length > 0 ? 'outline' : 'default'
                            }
                            disabled={processing}
                        >
                            Log in with password
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </>
    );
}

PasswordLogin.layout = (page: React.ReactNode) => (
    <AuthLayout>{page}</AuthLayout>
);
