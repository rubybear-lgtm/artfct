import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';

import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';

interface Team {
    id: string;
    name: string;
    slug: string;
}

interface BotOption {
    id: number;
    name: string;
}

interface RequestedScope {
    value: string;
    label: string;
    risk: ScopeRisk;
}

type ScopeRisk = 'read' | 'write' | 'destructive';

type IdentityMode = 'human' | 'create' | 'link';

interface Props {
    clientId: string;
    clientName: string;
    userName: string;
    redirectUri: string;
    scope: string;
    requestedScopes: RequestedScope[];
    state: string | null;
    codeChallenge: string;
    codeChallengeMethod: string;
    resource: string | null;
    consentToken: string;
    csrfToken: string;
    team: Team | null;
    requiresTeamChoice: boolean;
    teams: Team[];
    canInstallAsBot: boolean;
    bots: BotOption[];
    connectedBots: BotOption[];
    lastUsedBotId: number | null;
    preselectedBotMode: IdentityMode;
    preselectedBotId: number | null;
}

const riskLabels: Record<Exclude<ScopeRisk, 'read'>, string> = {
    write: 'Can modify',
    destructive: 'Destructive',
};

function initialBotId(
    preselectedBotId: number | null,
    connectedBots: BotOption[],
    bots: BotOption[],
): string {
    if (preselectedBotId !== null) {
        return String(preselectedBotId);
    }

    if (connectedBots[0] !== undefined) {
        return String(connectedBots[0].id);
    }

    if (bots[0] !== undefined) {
        return String(bots[0].id);
    }

    return '';
}

/**
 * Remount when the authorization request identity changes. Inertia reuses this
 * page component across /oauth/authorize visits that only differ by query
 * string; local state such as the selected team would otherwise carry over
 * from the abandoned request (RUB-510).
 */
export default function Authorize(props: Props) {
    return <AuthorizeForm key={props.consentToken} {...props} />;
}

/**
 * Consent must use a normal HTML form POST, not Inertia's XHR.
 *
 * Approve responds with a cross-origin redirect to the AI tool. Inertia turns
 * that into a 409 + X-Inertia-Location visit that writes sessionStorage before
 * navigating; in some embedded browsers (Cursor's OAuth window) that write
 * throws and the visit silently does nothing, so Allow access never leaves
 * this page (RUB-510). A native form gets a real 302 the browser follows.
 */
function AuthorizeForm({
    clientId,
    clientName,
    userName,
    redirectUri,
    scope,
    requestedScopes,
    state,
    codeChallenge,
    codeChallengeMethod,
    resource,
    consentToken,
    csrfToken,
    team,
    requiresTeamChoice,
    teams,
    canInstallAsBot,
    bots,
    connectedBots,
    lastUsedBotId,
    preselectedBotMode,
    preselectedBotId,
}: Props) {
    const redirectHost = (() => {
        try {
            return new URL(redirectUri).host || redirectUri;
        } catch {
            return redirectUri;
        }
    })();

    const [selectedTeam, setSelectedTeam] = useState(
        requiresTeamChoice ? '' : (team?.slug ?? ''),
    );
    // A2: server sends preselectedBotMode/Id (link + last-used when any
    // connected bots exist). Never auto-approve — user still clicks Allow.
    const [identityMode, setIdentityMode] =
        useState<IdentityMode>(preselectedBotMode);
    const [botName, setBotName] = useState('');
    const [botId, setBotId] = useState(() =>
        initialBotId(preselectedBotId ?? lastUsedBotId, connectedBots, bots),
    );
    const selectedTeamName =
        teams.find((candidate) => candidate.slug === selectedTeam)?.name ??
        team?.name;

    const pageErrors = usePage().props.errors ?? {};
    const errorEntries = Object.entries(pageErrors).flatMap(
        ([field, message]) =>
            typeof message === 'string' ? ([[field, message]] as const) : [],
    );

    const connectingAsBot =
        canInstallAsBot &&
        (identityMode === 'create' || identityMode === 'link');

    const trimmedBotName = botName.trim();
    const createReusesExisting =
        identityMode === 'create' &&
        trimmedBotName !== '' &&
        bots.some((bot) => bot.name === trimmedBotName);

    const scopesByRisk = (risk: ScopeRisk) =>
        requestedScopes.filter(
            (requestedScope) => requestedScope.risk === risk,
        );
    const readScopes = scopesByRisk('read');
    const writeScopes = scopesByRisk('write');
    const destructiveScopes = scopesByRisk('destructive');

    const optionCardClass =
        'flex cursor-pointer flex-col gap-1 rounded-lg border border-border bg-paper p-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-tint has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring';

    return (
        <>
            <Head title="Connect an AI tool" />
            <Card className="grid overflow-hidden lg:grid-cols-[18.75rem_1fr]">
                <aside className="flex flex-col gap-5 border-b border-border p-6 lg:border-r lg:border-b-0">
                    <div className="flex flex-col gap-2">
                        <div className="text-xs font-semibold tracking-[0.08em] text-primary uppercase">
                            Connection request
                        </div>
                        <h2 className="font-serif text-2xl leading-tight tracking-tight">
                            {selectedTeam === ''
                                ? `${clientName} wants to connect`
                                : `${clientName} wants to connect to ${selectedTeamName}`}
                        </h2>
                    </div>
                    <dl className="grid grid-cols-2 gap-x-4 gap-y-4 text-sm lg:grid-cols-1">
                        <div className="min-w-0">
                            <dt className="text-xs text-muted-foreground">
                                App
                            </dt>
                            <dd className="mt-0.5 font-medium break-words">
                                {clientName}
                            </dd>
                            {clientId !== clientName && (
                                <dd
                                    className="mt-0.5 truncate text-xs text-muted-foreground"
                                    title={clientId}
                                >
                                    {clientId}
                                </dd>
                            )}
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs text-muted-foreground">
                                Signed in as
                            </dt>
                            <dd className="mt-0.5 font-medium break-words">
                                {userName}
                            </dd>
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs text-muted-foreground">
                                Returns to
                            </dt>
                            <dd className="mt-0.5 font-medium break-all">
                                {redirectHost}
                            </dd>
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs text-muted-foreground">
                                Workspace
                            </dt>
                            <dd className="mt-0.5 font-medium break-words">
                                {selectedTeam === ''
                                    ? 'Choose below'
                                    : selectedTeamName}
                            </dd>
                        </div>
                    </dl>
                    <p className="text-sm text-muted-foreground lg:mt-auto">
                        {selectedTeam === ''
                            ? "It will be able to do the things listed with the workspace's shared work. Only continue if you started this from your AI tool."
                            : "It will be able to do the things listed with your team's shared work. Only continue if you started this from your AI tool."}
                    </p>
                </aside>

                <form
                    method="post"
                    action="/oauth/authorize"
                    className="flex min-w-0 flex-col gap-6 p-6"
                >
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="client_id" value={clientId} />
                    <input
                        type="hidden"
                        name="redirect_uri"
                        value={redirectUri}
                    />
                    <input type="hidden" name="response_type" value="code" />
                    <input type="hidden" name="scope" value={scope} />
                    {resource !== null && (
                        <input type="hidden" name="resource" value={resource} />
                    )}
                    <input type="hidden" name="state" value={state ?? ''} />
                    <input
                        type="hidden"
                        name="code_challenge"
                        value={codeChallenge}
                    />
                    <input
                        type="hidden"
                        name="code_challenge_method"
                        value={codeChallengeMethod}
                    />
                    <input
                        type="hidden"
                        name="consent_token"
                        value={consentToken}
                    />
                    {teams.length <= 1 && (
                        <input type="hidden" name="team" value={selectedTeam} />
                    )}

                    {teams.length > 1 && (
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="team">Workspace</Label>
                            <select
                                id="team"
                                name="team"
                                className="h-10 rounded-md border bg-background px-3 text-sm"
                                value={selectedTeam}
                                onChange={(event) =>
                                    setSelectedTeam(event.target.value)
                                }
                                required
                            >
                                <option value="">Select a workspace…</option>
                                {teams.map((candidate) => (
                                    <option
                                        key={candidate.slug}
                                        value={candidate.slug}
                                    >
                                        {candidate.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    {canInstallAsBot && (
                        <fieldset
                            className="flex min-w-0 flex-col gap-3"
                            data-testid="bot-install-options"
                        >
                            <legend className="mb-2 text-sm font-medium">
                                Connect as
                            </legend>

                            {connectedBots.length > 0 && (
                                <div
                                    className="rounded-md border border-dashed p-3 text-sm"
                                    data-testid="connected-bots-list"
                                >
                                    <div className="font-medium">
                                        Already connected through this app
                                    </div>
                                    <ul className="mt-2 list-disc space-y-1 pl-5 text-muted-foreground">
                                        {connectedBots.map((bot) => (
                                            <li key={bot.id}>{bot.name}</li>
                                        ))}
                                    </ul>
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        {connectedBots.length === 1
                                            ? 'Reconnecting reuses that bot unless you create a new bot teammate below.'
                                            : 'Choose which bot identity this connection should use. Nothing is approved until you allow access.'}
                                    </p>
                                </div>
                            )}

                            <div
                                className={
                                    bots.length > 0
                                        ? 'grid gap-2 sm:grid-cols-3'
                                        : 'grid gap-2 sm:grid-cols-2'
                                }
                            >
                                <label className={optionCardClass}>
                                    <span className="flex items-center gap-2 font-semibold">
                                        <input
                                            type="radio"
                                            name="bot_mode"
                                            value="human"
                                            className="accent-primary"
                                            checked={identityMode === 'human'}
                                            onChange={() =>
                                                setIdentityMode('human')
                                            }
                                            data-testid="bot-mode-human"
                                        />
                                        Yourself
                                    </span>
                                    <span className="text-muted-foreground">
                                        Actions are attributed to {userName}.
                                    </span>
                                </label>
                                <label className={optionCardClass}>
                                    <span className="flex items-center gap-2 font-semibold">
                                        <input
                                            type="radio"
                                            name="bot_mode"
                                            value="create"
                                            className="accent-primary"
                                            checked={identityMode === 'create'}
                                            onChange={() =>
                                                setIdentityMode('create')
                                            }
                                            data-testid="bot-mode-create"
                                        />
                                        A new bot teammate
                                    </span>
                                    <span className="text-muted-foreground">
                                        Free seat, no email. A new name creates
                                        a new identity on this app; an existing
                                        bot name reuses that bot.
                                    </span>
                                </label>
                                {bots.length > 0 && (
                                    <label className={optionCardClass}>
                                        <span className="flex items-center gap-2 font-semibold">
                                            <input
                                                type="radio"
                                                name="bot_mode"
                                                value="link"
                                                className="accent-primary"
                                                checked={
                                                    identityMode === 'link'
                                                }
                                                onChange={() =>
                                                    setIdentityMode('link')
                                                }
                                                data-testid="bot-mode-link"
                                            />
                                            An existing bot teammate
                                        </span>
                                        <span className="text-muted-foreground">
                                            Link this app to a bot already on
                                            the team without replacing other
                                            bots on the same app.
                                        </span>
                                    </label>
                                )}
                            </div>

                            {identityMode === 'create' && (
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor="bot_name">Bot name</Label>
                                    <Input
                                        id="bot_name"
                                        name="bot_name"
                                        placeholder="Grok Bot"
                                        value={botName}
                                        onChange={(event) =>
                                            setBotName(event.target.value)
                                        }
                                        required
                                        maxLength={80}
                                        data-testid="bot-name-input"
                                    />
                                    <p
                                        className="text-xs text-muted-foreground"
                                        data-testid="create-identity-hint"
                                    >
                                        {createReusesExisting
                                            ? `This reuses the existing bot named ${trimmedBotName}.`
                                            : 'This will create a new bot identity for this app.'}
                                    </p>
                                </div>
                            )}
                            {identityMode === 'link' && bots.length > 0 && (
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor="bot_id">Bot</Label>
                                    <select
                                        id="bot_id"
                                        name="bot_id"
                                        className="h-10 rounded-md border bg-background px-3 text-sm"
                                        value={botId}
                                        onChange={(event) =>
                                            setBotId(event.target.value)
                                        }
                                        required
                                        data-testid="bot-link-select"
                                    >
                                        {bots.map((bot) => (
                                            <option key={bot.id} value={bot.id}>
                                                {bot.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}
                        </fieldset>
                    )}

                    {!canInstallAsBot && (
                        <input type="hidden" name="bot_mode" value="human" />
                    )}

                    <section className="flex flex-col gap-3">
                        <h2 className="text-sm font-medium">What it can do</h2>
                        {(readScopes.length > 0 || writeScopes.length > 0) && (
                            <div className="grid gap-x-8 gap-y-4 sm:grid-cols-2">
                                {readScopes.length > 0 && (
                                    <ScopeGroup
                                        title="See"
                                        scopes={readScopes}
                                    />
                                )}
                                {writeScopes.length > 0 && (
                                    <ScopeGroup
                                        title="Change"
                                        scopes={writeScopes}
                                        badge={riskLabels.write}
                                    />
                                )}
                            </div>
                        )}
                        {destructiveScopes.map((requestedScope) => (
                            <div
                                key={requestedScope.value}
                                data-testid="scope-risk-destructive"
                                className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 rounded-md border-l-2 border-destructive bg-destructive/10 px-3 py-2.5 text-sm"
                            >
                                <span className="min-w-0 break-words">
                                    <span className="font-medium text-destructive">
                                        {requestedScope.label}
                                    </span>
                                    <span className="block text-xs text-destructive">
                                        Can permanently delete artifacts.
                                    </span>
                                </span>
                                <Badge
                                    className="shrink-0"
                                    variant="destructive"
                                >
                                    {riskLabels.destructive}
                                </Badge>
                            </div>
                        ))}
                    </section>

                    {errorEntries.length > 0 && (
                        <Alert
                            variant="destructive"
                            className="flex flex-col gap-1"
                        >
                            {errorEntries.map(([field, message]) => (
                                <p key={field}>{message}</p>
                            ))}
                        </Alert>
                    )}

                    <div className="flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-center">
                        <p className="text-xs text-muted-foreground sm:mr-auto">
                            {connectingAsBot
                                ? 'The connection will act as that bot, not as you. You can disconnect it any time in AI tool connections.'
                                : 'You can disconnect it any time in AI tool connections.'}
                        </p>
                        <Button
                            type="submit"
                            name="decision"
                            value="deny"
                            variant="outline"
                            formNoValidate
                        >
                            Cancel
                        </Button>
                        <Button type="submit" name="decision" value="approve">
                            Allow access
                        </Button>
                    </div>
                </form>
            </Card>
        </>
    );
}

function ScopeGroup({
    title,
    scopes,
    badge,
}: {
    title: string;
    scopes: RequestedScope[];
    badge?: string;
}) {
    return (
        <div className="min-w-0">
            <div className="mb-1 flex items-center justify-between gap-2 text-sm">
                <h3 className="font-semibold">{title}</h3>
                {badge !== undefined && (
                    <Badge variant="warning">{badge}</Badge>
                )}
            </div>
            <ul className="text-sm">
                {scopes.map((requestedScope) => (
                    <li
                        key={requestedScope.value}
                        data-testid={`scope-risk-${requestedScope.risk}`}
                        className="border-t border-border py-1.5 break-words text-muted-foreground first:border-t-0"
                    >
                        {requestedScope.label}
                    </li>
                ))}
            </ul>
        </div>
    );
}

Authorize.layout = (page: React.ReactNode) => (
    <AuthLayout wide>{page}</AuthLayout>
);
