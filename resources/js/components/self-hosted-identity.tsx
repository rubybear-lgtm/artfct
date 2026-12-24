import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

import AuthenticationController from '@/actions/App/Http/Controllers/Teams/AuthenticationController';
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
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Label } from '@/components/ui/label';

const CONNECTION_TYPES = {
    saml_url: 'SAML metadata URL',
    saml_xml: 'SAML metadata file contents',
    oidc: 'OpenID Connect',
};

type ConnectionType = keyof typeof CONNECTION_TYPES;

/**
 * The self-hosted ways to connect an identity provider (RUB-692).
 */
export function SelfHostedConnectionForm({ team }: { team: string }) {
    const form = useForm({
        type: 'saml_url' as ConnectionType,
        metadata_url: '',
        metadata_xml: '',
        client_id: '',
        client_secret: '',
    });
    const { data, setData, errors } = form;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(AuthenticationController.storeConnection.url({ team }), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <form onSubmit={submit} className="flex min-w-0 flex-col gap-3">
            <div className="flex flex-col gap-1.5">
                <Label htmlFor="type">Connect with</Label>
                <select
                    id="type"
                    className="h-9 rounded-lg border border-border bg-transparent px-3 text-sm focus-visible:outline-2 focus-visible:outline-ring max-md:min-h-[44px] max-md:text-base"
                    value={data.type}
                    onChange={(e) =>
                        setData('type', e.target.value as ConnectionType)
                    }
                >
                    {Object.entries(CONNECTION_TYPES).map(([value, label]) => (
                        <option key={value} value={value}>
                            {label}
                        </option>
                    ))}
                </select>
            </div>
            {data.type === 'saml_xml' ? (
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor="metadata_xml">Metadata XML</Label>
                    <textarea
                        id="metadata_xml"
                        rows={6}
                        required
                        spellCheck={false}
                        className="w-full rounded-lg border border-border bg-transparent px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-ring max-md:text-base"
                        value={data.metadata_xml}
                        onChange={(e) =>
                            setData('metadata_xml', e.target.value)
                        }
                    />
                    {errors.metadata_xml && (
                        <p role="alert" className="text-sm text-destructive">
                            {errors.metadata_xml}
                        </p>
                    )}
                </div>
            ) : (
                <FormField
                    id="metadata_url"
                    label={
                        data.type === 'oidc' ? 'Discovery URL' : 'Metadata URL'
                    }
                    type="url"
                    required
                    placeholder={
                        data.type === 'oidc'
                            ? 'https://idp.example.com/.well-known/openid-configuration'
                            : 'https://idp.example.com/metadata'
                    }
                    value={data.metadata_url}
                    onChange={(e) => setData('metadata_url', e.target.value)}
                    error={errors.metadata_url}
                />
            )}
            {data.type === 'oidc' && (
                <>
                    <FormField
                        id="client_id"
                        label="Client ID"
                        autoComplete="off"
                        required
                        value={data.client_id}
                        onChange={(e) => setData('client_id', e.target.value)}
                        error={errors.client_id}
                    />
                    <FormField
                        id="client_secret"
                        label="Client secret"
                        type="password"
                        autoComplete="off"
                        required
                        value={data.client_secret}
                        onChange={(e) =>
                            setData('client_secret', e.target.value)
                        }
                        error={errors.client_secret}
                    />
                </>
            )}
            <Button
                type="submit"
                variant="outline"
                className="self-start"
                disabled={form.processing}
            >
                Connect
            </Button>
        </form>
    );
}

/**
 * Directory sync (SCIM): the identity provider adds and removes people.
 */
export function DirectoryCard({
    team,
    directories,
    canCreate,
}: {
    team: string;
    directories: { name: string; endpoint: string }[] | null;
    canCreate: boolean;
}) {
    const { flash, props } = usePage();
    const [confirmingRemove, setConfirmingRemove] = useState(false);
    const created = flash?.scimDirectory;
    const error = props.errors.directory;

    return (
        <Card>
            <CardHeader>
                <CardTitle>Directory sync</CardTitle>
                <CardDescription>
                    Your identity provider adds people to this organization, and
                    removing them there ends their access here (SCIM).
                </CardDescription>
            </CardHeader>
            <CardContent className="flex min-w-0 flex-col gap-4 text-sm">
                {created && (
                    <Alert role="status" className="flex flex-col gap-2">
                        <p>
                            Paste these into your identity provider. The token
                            is shown only once.
                        </p>
                        <dl className="flex min-w-0 flex-col gap-2">
                            <div>
                                <dt className="text-muted-foreground">
                                    SCIM address
                                </dt>
                                <dd className="break-all">
                                    {created.endpoint}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Token</dt>
                                <dd className="break-all">{created.secret}</dd>
                            </div>
                        </dl>
                    </Alert>
                )}
                {directories === null ? (
                    <p className="text-muted-foreground">
                        Directory status is unavailable right now.
                    </p>
                ) : directories.length === 0 ? (
                    <>
                        <EmptyState title="No directory is connected." />
                        {canCreate && (
                            <Button
                                variant="outline"
                                className="self-start"
                                onClick={() =>
                                    router.post(
                                        AuthenticationController.storeDirectory.url(
                                            { team },
                                        ),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Create directory
                            </Button>
                        )}
                    </>
                ) : (
                    <>
                        {!created &&
                            directories.map((directory) => (
                                <p
                                    key={directory.endpoint}
                                    className="break-all"
                                >
                                    {directory.endpoint}
                                </p>
                            ))}
                        <Button
                            variant="ghost"
                            size="sm"
                            className="self-start"
                            onClick={() => setConfirmingRemove(true)}
                        >
                            Remove directory
                        </Button>
                    </>
                )}
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
            </CardContent>
            <ConfirmDialog
                open={confirmingRemove}
                onOpenChange={setConfirmingRemove}
                title="Remove directory sync?"
                description="Your identity provider will no longer add or remove people here. Everyone who has access now keeps it."
                confirmLabel="Remove directory"
                onConfirm={() =>
                    router.delete(
                        AuthenticationController.destroyDirectory.url({ team }),
                        {
                            preserveScroll: true,
                            onFinish: () => setConfirmingRemove(false),
                        },
                    )
                }
            />
        </Card>
    );
}
