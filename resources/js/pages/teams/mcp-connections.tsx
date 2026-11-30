import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Activity,
    Cable,
    Check,
    CheckCircle2,
    Clock3,
    Copy,
    ShieldCheck,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';

import LocalDate, { LocalNumber } from '@/components/local-date';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PageHeader } from '@/components/ui/page-header';
import { Table, TableCell, TableHead, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { docs } from '@/routes';
import teamRoutes from '@/routes/teams';
import type { SharedProps } from '@/types/shared';

interface Connection {
    id: string;
    name: string;
    clientName: string;
    clientVersion: string | null;
    transport: string;
    scopes: string[];
    createdAt: string | null;
    lastUsedAt: string | null;
    expiresAt: string | null;
    revokedAt: string | null;
    createdBy: string | null;
    canRevoke: boolean;
}

interface Activity {
    tool: string;
    clientName: string | null;
    outcome: string;
    latencyMs: number;
    createdAt: string | null;
    requestId: string | null;
}

interface UsageByTool {
    tool: string;
    calls: number;
    successfulCalls: number;
    failedCalls: number;
    averageLatencyMs: number;
}

interface Usage {
    periodDays: number;
    since: string;
    calls: number;
    successfulCalls: number;
    failedCalls: number;
    successRate: number;
    averageLatencyMs: number;
    byTool: UsageByTool[];
}

interface Props {
    team: { slug: string; name: string };
    mcpEndpoint: string;
    oauthMetadataUrl: string;
    connections: Connection[];
    activity: Activity[];
    usage: Usage;
    scopeOptions: string[];
    scopeLabels: Record<string, string>;
    defaultScopes: string[];
}

function statusFor(connection: Connection): 'active' | 'expired' | 'revoked' {
    if (connection.revokedAt) {
        return 'revoked';
    }

    if (
        connection.expiresAt &&
        new Date(connection.expiresAt).getTime() <= Date.now()
    ) {
        return 'expired';
    }

    return 'active';
}

const statusVariant = {
    active: 'success',
    expired: 'warning',
    revoked: 'destructive',
} as const;

export default function McpConnections({
    team,
    mcpEndpoint,
    oauthMetadataUrl,
    connections,
    activity,
    usage,
    scopeOptions,
    scopeLabels,
    defaultScopes,
}: Props) {
    const labelForScope = (scope: string): string =>
        scopeLabels[scope] ?? scope;
    const unifiedRail =
        usePage<SharedProps>().props.features?.['unified-rail'] === true;
    const transports = [
        ...new Set(connections.map((connection) => connection.transport)),
    ];
    const activeConnectionCount = connections.filter(
        (connection) => statusFor(connection) === 'active',
    ).length;
    const inactiveConnectionCount = connections.length - activeConnectionCount;

    const [copied, setCopied] = useState<string | null>(null);
    const [showAllTools, setShowAllTools] = useState(false);
    const visibleTools =
        unifiedRail && !showAllTools ? usage.byTool.slice(0, 6) : usage.byTool;
    const [pendingRevokeId, setPendingRevokeId] = useState<string | null>(null);
    const [pendingReauthorizeId, setPendingReauthorizeId] = useState<
        string | null
    >(null);
    const createForm = useForm({
        client_name: 'My AI tool',
        scopes: defaultScopes,
    });

    const copy = (value: string, key: string) => {
        if (!navigator.clipboard) {
            return;
        }

        void navigator.clipboard
            .writeText(value)
            .then(() => {
                setCopied(key);
                window.setTimeout(() => setCopied(null), 1500);
            })
            .catch(() => undefined);
    };

    const revoke = (connection: Connection) => {
        setPendingRevokeId(null);
        router.delete(
            teamRoutes.mcpConnections.destroy.url({
                team: team.slug,
                connection: connection.id,
            }),
        );
    };

    const reauthorize = (connection: Connection) => {
        setPendingReauthorizeId(null);
        router.post(
            teamRoutes.mcpConnections.reauthorize.url({
                team: team.slug,
                connection: connection.id,
            }),
        );
    };

    const submitCreate = (event: FormEvent) => {
        event.preventDefault();
        createForm.post(
            teamRoutes.mcpConnections.store.url({ team: team.slug }),
            {
                preserveScroll: true,
                onSuccess: () => createForm.reset(),
            },
        );
    };

    const toggleScope = (scope: string, checked: boolean) => {
        createForm.setData(
            'scopes',
            checked
                ? [...createForm.data.scopes, scope]
                : createForm.data.scopes.filter((item) => item !== scope),
        );
    };

    return (
        <>
            <Head title="AI tool connections" />
            <PageHeader
                eyebrow={team.name}
                title="AI tool connections"
                description="Connect the AI tools your team uses so they can share to this team and find what it has shared."
            />

            <div className="flex flex-col gap-6">
                <Alert className="flex items-start gap-3">
                    <ShieldCheck className="mt-0.5 size-4 shrink-0" />
                    <p>
                        Revoke a connection when an AI tool is lost, retired, or
                        no longer needs access. The connection metadata remains
                        available for audit purposes.
                    </p>
                </Alert>

                <Card
                    id={unifiedRail ? 'setup' : undefined}
                    className={unifiedRail ? 'scroll-mt-20' : undefined}
                >
                    <CardHeader>
                        <CardTitle>Connect an AI tool</CardTitle>
                        <CardDescription>
                            Add this address to your AI tool and approve the
                            sign-in in your browser. Nothing needs to be
                            installed and no key is copied.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4 md:grid-cols-2">
                        <div className="rounded-lg border p-4">
                            <p className="font-medium">Your Artfct address</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                The setup guide has the exact steps for Claude
                                Code, Codex, OpenCode and Antigravity.
                            </p>
                            <code className="mt-3 block rounded-md bg-muted p-3 font-mono text-xs break-all">
                                {mcpEndpoint}
                            </code>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="mt-3"
                                onClick={() => copy(mcpEndpoint, 'endpoint')}
                            >
                                {copied === 'endpoint' ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                                {copied === 'endpoint'
                                    ? 'Copied'
                                    : 'Copy address'}
                            </Button>
                        </div>
                        <div
                            id={unifiedRail ? 'permissions' : undefined}
                            className={`rounded-lg border border-dashed p-4 ${unifiedRail ? 'scroll-mt-20' : ''}`}
                        >
                            <p className="font-medium">What each tool can do</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Each tool asks for these permissions when
                                someone signs in: start with only what the AI
                                tool needs; access can be revoked below.
                            </p>
                            <div className="mt-3 flex flex-wrap gap-2">
                                {[
                                    'artifacts:read',
                                    'artifacts:deploy',
                                    'collections:read',
                                    'usage:read',
                                ].map((scope) => (
                                    <Badge key={scope} variant="outline">
                                        {labelForScope(scope)}
                                    </Badge>
                                ))}
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-3 md:col-span-2">
                            <Button asChild>
                                <Link href={`${docs.url()}#mcp`}>
                                    Open setup guide
                                </Link>
                            </Button>
                            <span className="text-xs text-muted-foreground">
                                Access is limited to this team and can be
                                revoked below.
                            </span>
                        </div>
                        <details className="rounded-lg border p-4 text-xs text-muted-foreground md:col-span-2">
                            <summary className="cursor-pointer font-medium text-foreground">
                                Technical details
                            </summary>
                            <p className="mt-3">
                                OAuth discovery:{' '}
                                <a
                                    href={oauthMetadataUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="break-all underline underline-offset-2"
                                >
                                    {oauthMetadataUrl}
                                </a>
                            </p>
                            {transports.length > 0 && (
                                <p className="mt-2">
                                    Connection transport:{' '}
                                    {transports.join(', ')}
                                </p>
                            )}
                        </details>
                    </CardContent>
                </Card>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Card>
                        <CardContent className="flex items-start justify-between gap-4 pt-5">
                            <div>
                                <p className="text-sm text-muted-foreground">
                                    Tool calls
                                </p>
                                <p className="mt-1 text-2xl font-semibold">
                                    <LocalNumber value={usage.calls} />
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Last {usage.periodDays} days
                                </p>
                            </div>
                            <Activity className="size-5 text-muted-foreground" />
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="flex items-start justify-between gap-4 pt-5">
                            <div>
                                <p className="text-sm text-muted-foreground">
                                    Success rate
                                </p>
                                <p className="mt-1 text-2xl font-semibold">
                                    {usage.successRate}%
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    <LocalNumber
                                        value={usage.successfulCalls}
                                    />{' '}
                                    successful
                                </p>
                            </div>
                            <CheckCircle2 className="size-5 text-muted-foreground" />
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="flex items-start justify-between gap-4 pt-5">
                            <div>
                                <p className="text-sm text-muted-foreground">
                                    Errors
                                </p>
                                <p className="mt-1 text-2xl font-semibold">
                                    <LocalNumber value={usage.failedCalls} />
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Across all tools
                                </p>
                            </div>
                            <ShieldCheck className="size-5 text-muted-foreground" />
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="flex items-start justify-between gap-4 pt-5">
                            <div>
                                <p className="text-sm text-muted-foreground">
                                    Average latency
                                </p>
                                <p className="mt-1 text-2xl font-semibold">
                                    {usage.averageLatencyMs} ms
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Completed tool calls
                                </p>
                            </div>
                            <Clock3 className="size-5 text-muted-foreground" />
                        </CardContent>
                    </Card>
                </div>

                {usage.byTool.length > 0 && (
                    <Card
                        id={unifiedRail ? 'usage' : undefined}
                        className={unifiedRail ? 'scroll-mt-20' : undefined}
                    >
                        <CardHeader>
                            <CardTitle>Usage by tool</CardTitle>
                            <CardDescription>
                                A rolling view of how connected AI tools use
                                artfct.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="overflow-x-auto">
                                <Table>
                                    <thead>
                                        <tr>
                                            <TableHead>Tool</TableHead>
                                            <TableHead>Calls</TableHead>
                                            <TableHead>Success rate</TableHead>
                                            <TableHead>
                                                Average latency
                                            </TableHead>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleTools.map((tool) => (
                                            <TableRow key={tool.tool}>
                                                <TableCell className="font-mono text-xs">
                                                    {tool.tool}
                                                </TableCell>
                                                <TableCell>
                                                    <LocalNumber
                                                        value={tool.calls}
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    {tool.calls === 0
                                                        ? '0%'
                                                        : `${((tool.successfulCalls / tool.calls) * 100).toFixed(1)}%`}
                                                </TableCell>
                                                <TableCell>
                                                    {tool.averageLatencyMs} ms
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </tbody>
                                </Table>
                            </div>
                            {unifiedRail && usage.byTool.length > 6 && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="mt-3"
                                    onClick={() =>
                                        setShowAllTools((value) => !value)
                                    }
                                >
                                    {showAllTools
                                        ? 'Show less'
                                        : `Show all ${usage.byTool.length}`}
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                )}

                <Card
                    id={unifiedRail ? 'manual-setup' : undefined}
                    className={unifiedRail ? 'scroll-mt-20' : undefined}
                >
                    <CardHeader>
                        <CardTitle>Set up a tool manually</CardTitle>
                        <CardDescription>
                            Only needed if your AI tool can't sign in on its
                            own.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submitCreate}
                            className="flex flex-col gap-4"
                        >
                            <div className="flex max-w-sm flex-col gap-1.5">
                                <Label htmlFor="client-name">Tool name</Label>
                                <Input
                                    id="client-name"
                                    name="client_name"
                                    value={createForm.data.client_name}
                                    onChange={(event) =>
                                        createForm.setData(
                                            'client_name',
                                            event.target.value,
                                        )
                                    }
                                />
                                {createForm.errors.client_name && (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {createForm.errors.client_name}
                                    </p>
                                )}
                            </div>
                            <fieldset className="flex flex-col gap-2">
                                <legend className="text-sm font-medium">
                                    Permissions
                                </legend>
                                <div className="flex flex-wrap gap-x-6 gap-y-2">
                                    {scopeOptions.map((scope) => (
                                        <label
                                            key={scope}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <input
                                                type="checkbox"
                                                name="scopes"
                                                value={scope}
                                                checked={createForm.data.scopes.includes(
                                                    scope,
                                                )}
                                                onChange={(event) =>
                                                    toggleScope(
                                                        scope,
                                                        event.target.checked,
                                                    )
                                                }
                                                className="size-4 accent-primary"
                                            />
                                            <span className="text-xs">
                                                {labelForScope(scope)}
                                            </span>
                                        </label>
                                    ))}
                                </div>
                                {createForm.errors.scopes && (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {createForm.errors.scopes}
                                    </p>
                                )}
                            </fieldset>
                            <div>
                                <Button
                                    type="submit"
                                    disabled={createForm.processing}
                                >
                                    {createForm.processing
                                        ? 'Starting...'
                                        : 'Start connection'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card
                    id={unifiedRail ? 'connected-tools' : undefined}
                    className={unifiedRail ? 'scroll-mt-20' : undefined}
                >
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <Cable className="size-5" />
                            Connected AI tools
                        </CardTitle>
                        <CardDescription>
                            {connections.length === 0
                                ? 'No AI tools connected yet.'
                                : inactiveConnectionCount === 0
                                  ? `${activeConnectionCount} active connection${activeConnectionCount === 1 ? '' : 's'}`
                                  : `${activeConnectionCount} active · ${connections.length} total (${inactiveConnectionCount} revoked or expired)`}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {connections.length === 0 ? (
                            <EmptyState
                                title="Nothing connected"
                                description="Follow the steps above to connect your first one."
                            >
                                <Button
                                    asChild
                                    variant="outline"
                                    className="mt-4"
                                >
                                    <Link href={`${docs.url()}#mcp`}>
                                        Open setup guide
                                    </Link>
                                </Button>
                            </EmptyState>
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <thead>
                                        <tr>
                                            <TableHead>AI tool</TableHead>
                                            <TableHead>Permissions</TableHead>
                                            <TableHead>Last used</TableHead>
                                            <TableHead>Status</TableHead>
                                            <TableHead />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {connections.map((connection) => {
                                            const status =
                                                statusFor(connection);

                                            return (
                                                <TableRow key={connection.id}>
                                                    <TableCell className="min-w-0">
                                                        <div className="font-medium break-words">
                                                            {connection.name}
                                                        </div>
                                                        <div className="text-xs break-words text-muted-foreground">
                                                            {
                                                                connection.clientName
                                                            }
                                                            {connection.clientVersion
                                                                ? ` ${connection.clientVersion}`
                                                                : ''}
                                                            {connection.createdBy
                                                                ? ` · ${connection.createdBy}`
                                                                : ''}
                                                        </div>
                                                        {status !==
                                                            'active' && (
                                                            <p className="mt-2 text-xs text-muted-foreground">
                                                                Reconnect from
                                                                your AI tool to
                                                                sign in again.
                                                            </p>
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex max-w-64 flex-wrap gap-1">
                                                            {connection.scopes.map(
                                                                (scope) => (
                                                                    <Badge
                                                                        key={
                                                                            scope
                                                                        }
                                                                        variant="outline"
                                                                    >
                                                                        {labelForScope(
                                                                            scope,
                                                                        )}
                                                                    </Badge>
                                                                ),
                                                            )}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-sm whitespace-nowrap">
                                                        <LocalDate
                                                            value={
                                                                connection.lastUsedAt
                                                            }
                                                            options={{
                                                                dateStyle:
                                                                    'medium',
                                                                timeStyle:
                                                                    'short',
                                                            }}
                                                            time
                                                            fallback="Never"
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <Badge
                                                                variant={
                                                                    statusVariant[
                                                                        status
                                                                    ]
                                                                }
                                                            >
                                                                {status}
                                                            </Badge>
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <div className="flex justify-end gap-2">
                                                            {status ===
                                                                'active' &&
                                                                connection.canRevoke && (
                                                                    <>
                                                                        {pendingReauthorizeId ===
                                                                        connection.id ? (
                                                                            <>
                                                                                <Button
                                                                                    variant="ghost"
                                                                                    size="sm"
                                                                                    onClick={() =>
                                                                                        setPendingReauthorizeId(
                                                                                            null,
                                                                                        )
                                                                                    }
                                                                                >
                                                                                    Cancel
                                                                                </Button>
                                                                                <Button
                                                                                    variant="outline"
                                                                                    size="sm"
                                                                                    onClick={() =>
                                                                                        reauthorize(
                                                                                            connection,
                                                                                        )
                                                                                    }
                                                                                >
                                                                                    Confirm
                                                                                    reauthorize?
                                                                                </Button>
                                                                            </>
                                                                        ) : (
                                                                            <Button
                                                                                variant="ghost"
                                                                                size="sm"
                                                                                onClick={() =>
                                                                                    setPendingReauthorizeId(
                                                                                        connection.id,
                                                                                    )
                                                                                }
                                                                            >
                                                                                Reauthorize
                                                                            </Button>
                                                                        )}
                                                                        {pendingRevokeId ===
                                                                        connection.id ? (
                                                                            <>
                                                                                <Button
                                                                                    variant="ghost"
                                                                                    size="sm"
                                                                                    onClick={() =>
                                                                                        setPendingRevokeId(
                                                                                            null,
                                                                                        )
                                                                                    }
                                                                                >
                                                                                    Cancel
                                                                                </Button>
                                                                                <Button
                                                                                    variant="destructive"
                                                                                    size="sm"
                                                                                    onClick={() =>
                                                                                        revoke(
                                                                                            connection,
                                                                                        )
                                                                                    }
                                                                                >
                                                                                    Confirm
                                                                                    revoke?
                                                                                </Button>
                                                                            </>
                                                                        ) : (
                                                                            <Button
                                                                                variant="ghost"
                                                                                size="sm"
                                                                                onClick={() =>
                                                                                    setPendingRevokeId(
                                                                                        connection.id,
                                                                                    )
                                                                                }
                                                                            >
                                                                                Revoke
                                                                            </Button>
                                                                        )}
                                                                    </>
                                                                )}
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </tbody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card
                    id={unifiedRail ? 'recent-activity' : undefined}
                    className={unifiedRail ? 'scroll-mt-20' : undefined}
                >
                    <CardHeader>
                        <CardTitle>Recent activity</CardTitle>
                        <CardDescription>
                            Tool calls are recorded without storing prompts,
                            HTML, or credentials.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {activity.length === 0 ? (
                            <EmptyState title="No activity from AI tools yet." />
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <thead>
                                        <tr>
                                            <TableHead>Tool</TableHead>
                                            <TableHead>AI tool</TableHead>
                                            <TableHead>Result</TableHead>
                                            <TableHead>Latency</TableHead>
                                            <TableHead>When</TableHead>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {activity.map((entry, index) => (
                                            <TableRow
                                                key={`${entry.requestId ?? entry.tool}-${index}`}
                                            >
                                                <TableCell className="font-mono text-xs break-all">
                                                    {entry.tool}
                                                </TableCell>
                                                <TableCell>
                                                    {entry.clientName ??
                                                        'Unknown tool'}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant={
                                                            entry.outcome ===
                                                            'success'
                                                                ? 'success'
                                                                : 'destructive'
                                                        }
                                                    >
                                                        {entry.outcome}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-sm">
                                                    {entry.latencyMs} ms
                                                </TableCell>
                                                <TableCell className="text-sm whitespace-nowrap">
                                                    <LocalDate
                                                        value={entry.createdAt}
                                                        options={{
                                                            dateStyle: 'medium',
                                                            timeStyle: 'short',
                                                        }}
                                                        time
                                                        fallback="Never"
                                                    />
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </tbody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

function ConnectionsRailContext() {
    const { usage } = usePage<SharedProps & { usage: { byTool: unknown[] } }>()
        .props;
    const anchors = [
        { id: 'setup', label: 'Setup' },
        { id: 'permissions', label: 'Permissions' },
        ...(usage.byTool.length > 0 ? [{ id: 'usage', label: 'Usage' }] : []),
        { id: 'manual-setup', label: 'Manual setup' },
        { id: 'connected-tools', label: 'Connected AI tools' },
        { id: 'recent-activity', label: 'Recent activity' },
    ];

    return (
        <nav aria-label="On this page" className="flex flex-col gap-0.5">
            <p className="px-2.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">
                On this page
            </p>
            {anchors.map((anchor) => (
                <a
                    key={anchor.id}
                    href={`#${anchor.id}`}
                    className="rounded-md px-2.5 py-1.5 text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                >
                    {anchor.label}
                </a>
            ))}
        </nav>
    );
}

function McpConnectionsLayout({ page }: { page: React.ReactNode }) {
    const { features } = usePage<SharedProps>().props;
    const unifiedRail = features?.['unified-rail'] === true;

    return (
        <AppLayout
            railContext={unifiedRail ? <ConnectionsRailContext /> : undefined}
        >
            {page}
        </AppLayout>
    );
}

McpConnections.layout = (page: React.ReactNode) => (
    <McpConnectionsLayout page={page} />
);
