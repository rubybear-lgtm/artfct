import { Search } from 'lucide-react';
import { useMemo, useState } from 'react';

import LocalDate from '@/components/local-date';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';

export interface ConnectedTool {
    id: string;
    name: string;
    clientName: string;
    clientVersion: string | null;
    scopes: string[];
    createdAt: string | null;
    lastUsedAt: string | null;
    expiresAt: string | null;
    revokedAt: string | null;
    createdBy: string | null;
    canRevoke: boolean;
}

type ConnectionStatus = 'active' | 'expired' | 'revoked';
type StatusFilter = 'all' | 'active' | 'inactive';

export const connectionPageSize = 10;
const largeListThreshold = 10;

export function connectionStatus(connection: ConnectedTool): ConnectionStatus {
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

/**
 * Turns a raw MCP client name such as "Bun/1.4.5 MCP" or "Codex MCP" into the
 * label people recognise: the transport suffix and runtime version are noise.
 */
export function toolLabel(clientName: string): string {
    const cleaned = clientName
        .replace(/\s+MCP$/i, '')
        .replace(/\/[\w.+-]+/g, '')
        .trim();

    return cleaned === '' ? 'Unknown tool' : cleaned;
}

const statusVariant = {
    active: 'success',
    expired: 'warning',
    revoked: 'destructive',
} as const;

interface Props {
    connections: ConnectedTool[];
    labelForScope: (scope: string) => string;
    pendingRevokeId: string | null;
    pendingReauthorizeId: string | null;
    onPendingRevoke: (id: string | null) => void;
    onPendingReauthorize: (id: string | null) => void;
    onRevoke: (connection: ConnectedTool) => void;
    onReauthorize: (connection: ConnectedTool) => void;
}

export default function ConnectedToolsList({
    connections,
    labelForScope,
    pendingRevokeId,
    pendingReauthorizeId,
    onPendingRevoke,
    onPendingReauthorize,
    onRevoke,
    onReauthorize,
}: Props) {
    const isLarge = connections.length > largeListThreshold;
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState<StatusFilter>(
        isLarge ? 'active' : 'all',
    );
    const [page, setPage] = useState(1);
    const [openPermissions, setOpenPermissions] = useState<Set<string>>(
        new Set(),
    );

    const filtered = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return connections
            .filter((connection) => {
                const status = connectionStatus(connection);

                if (statusFilter === 'active' && status !== 'active') {
                    return false;
                }

                if (statusFilter === 'inactive' && status === 'active') {
                    return false;
                }

                return (
                    needle === '' ||
                    `${connection.name} ${connection.clientName} ${connection.createdBy ?? ''}`
                        .toLowerCase()
                        .includes(needle)
                );
            })
            .sort(
                (a, b) =>
                    toolLabel(a.clientName).localeCompare(
                        toolLabel(b.clientName),
                    ) || (b.lastUsedAt ?? '').localeCompare(a.lastUsedAt ?? ''),
            );
    }, [connections, query, statusFilter]);

    const pageCount = Math.max(
        1,
        Math.ceil(filtered.length / connectionPageSize),
    );
    const currentPage = Math.min(page, pageCount);
    const visible = filtered.slice(
        (currentPage - 1) * connectionPageSize,
        currentPage * connectionPageSize,
    );
    const hasInactiveShown = visible.some(
        (connection) => connectionStatus(connection) !== 'active',
    );

    const togglePermissions = (id: string) => {
        setOpenPermissions((current) => {
            const next = new Set(current);

            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    };

    const clearFilters = () => {
        setQuery('');
        setStatusFilter('all');
        setPage(1);
    };

    return (
        <div data-testid="connected-tools-list">
            {connections.length > 5 && (
                <div className="mb-4 flex flex-col gap-2 sm:flex-row">
                    <div className="relative flex-1">
                        <Search
                            aria-hidden="true"
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            type="search"
                            aria-label="Search connected AI tools"
                            placeholder="Search by name, tool or person"
                            value={query}
                            onChange={(event) => {
                                setQuery(event.target.value);
                                setPage(1);
                            }}
                            className="pl-9"
                        />
                    </div>
                    <select
                        name="status"
                        aria-label="Filter by status"
                        value={statusFilter}
                        onChange={(event) => {
                            setStatusFilter(event.target.value as StatusFilter);
                            setPage(1);
                        }}
                        className="h-9 rounded-lg border border-border bg-transparent px-3 text-sm focus-visible:outline-2 focus-visible:outline-ring max-md:min-h-[44px] max-md:text-base"
                    >
                        <option value="all">All connections</option>
                        <option value="active">Active</option>
                        <option value="inactive">Revoked or expired</option>
                    </select>
                </div>
            )}

            {filtered.length === 0 ? (
                <EmptyState
                    title="No connections match"
                    description="Try a different search or status."
                >
                    <Button
                        variant="outline"
                        className="mt-4"
                        onClick={clearFilters}
                    >
                        Clear filters
                    </Button>
                </EmptyState>
            ) : (
                <>
                    {hasInactiveShown && (
                        <p className="mb-3 text-sm text-muted-foreground">
                            Reconnect from your AI tool to sign in again.
                        </p>
                    )}
                    <ul className="divide-y divide-border border-y border-border">
                        {visible.map((connection, index) => {
                            const status = connectionStatus(connection);
                            const label = toolLabel(connection.clientName);
                            const startsGroup =
                                index === 0 ||
                                toolLabel(visible[index - 1].clientName) !==
                                    label;
                            const permissionsOpen = openPermissions.has(
                                connection.id,
                            );

                            return (
                                <li key={connection.id}>
                                    {startsGroup && (
                                        <h3 className="bg-muted/50 px-3 py-1.5 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                            {label}
                                        </h3>
                                    )}
                                    <div
                                        data-testid="connection-row"
                                        className="flex flex-col gap-3 px-3 py-4 sm:flex-row sm:items-start sm:justify-between"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-medium break-words">
                                                    {connection.name ===
                                                    connection.clientName
                                                        ? label
                                                        : connection.name}
                                                </span>
                                                <Badge
                                                    variant={
                                                        statusVariant[status]
                                                    }
                                                >
                                                    {status}
                                                </Badge>
                                            </div>
                                            <div className="mt-1 text-xs break-words text-muted-foreground">
                                                {label}
                                                {connection.clientVersion
                                                    ? ` ${connection.clientVersion}`
                                                    : ''}
                                                {connection.createdBy
                                                    ? ` · ${connection.createdBy}`
                                                    : ''}
                                                {' · Last used '}
                                                <LocalDate
                                                    value={
                                                        connection.lastUsedAt
                                                    }
                                                    options={{
                                                        dateStyle: 'medium',
                                                        timeStyle: 'short',
                                                    }}
                                                    time
                                                    fallback="never"
                                                />
                                            </div>
                                            {connection.scopes.length > 0 && (
                                                <div className="mt-2">
                                                    <button
                                                        type="button"
                                                        aria-expanded={
                                                            permissionsOpen
                                                        }
                                                        onClick={() =>
                                                            togglePermissions(
                                                                connection.id,
                                                            )
                                                        }
                                                        className="text-xs underline underline-offset-4 hover:text-foreground max-md:min-h-[44px]"
                                                    >
                                                        {connection.scopes
                                                            .length === 1
                                                            ? '1 permission'
                                                            : `${connection.scopes.length} permissions`}
                                                        {permissionsOpen
                                                            ? ' (hide)'
                                                            : ' (show)'}
                                                    </button>
                                                    {permissionsOpen && (
                                                        <div className="mt-2 flex flex-wrap gap-1">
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
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                        {status === 'active' &&
                                            connection.canRevoke && (
                                                <div className="flex flex-wrap gap-2 max-sm:-ml-3 sm:justify-end">
                                                    {pendingReauthorizeId ===
                                                    connection.id ? (
                                                        <>
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() =>
                                                                    onPendingReauthorize(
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
                                                                    onReauthorize(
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
                                                            title="Sign this tool out and require it to connect again"
                                                            onClick={() =>
                                                                onPendingReauthorize(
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
                                                                    onPendingRevoke(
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
                                                                    onRevoke(
                                                                        connection,
                                                                    )
                                                                }
                                                            >
                                                                Confirm revoke?
                                                            </Button>
                                                        </>
                                                    ) : (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                onPendingRevoke(
                                                                    connection.id,
                                                                )
                                                            }
                                                        >
                                                            Revoke
                                                        </Button>
                                                    )}
                                                </div>
                                            )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    {pageCount > 1 && (
                        <nav
                            aria-label="Connections pages"
                            className="mt-4 flex items-center justify-between text-sm"
                        >
                            <span className="text-muted-foreground">
                                Page {currentPage} of {pageCount} ·{' '}
                                {filtered.length} connections
                            </span>
                            <div className="flex gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={currentPage === 1}
                                    onClick={() => setPage(currentPage - 1)}
                                >
                                    Previous
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={currentPage === pageCount}
                                    onClick={() => setPage(currentPage + 1)}
                                >
                                    Next
                                </Button>
                            </div>
                        </nav>
                    )}
                </>
            )}
        </div>
    );
}
