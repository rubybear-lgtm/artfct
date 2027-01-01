export interface PendingInvitation {
    code: string;
    inviterName: string;
    team: { name: string; slug: string };
}

export interface SetupProgress {
    invitedTeammates: boolean;
    createdToken: boolean;
    connectedMcp: boolean;
    choseAPlan: boolean;
}

export interface HomeFilters {
    q: string;
    collection: string;
    since: string;
    review: '' | HomeReviewStatus;
    scope: 'team' | 'mine';
}

/** The review label of a page at its current version (RUB-717). */
export type HomeReviewStatus =
    | 'open'
    | 'approved'
    | 'changes_requested'
    | 'unreviewed';

export interface HomeReviewApproval {
    name: string | null;
    version: number;
    approved_at: string;
}

/** A result's review data. Null when the viewer may not open the page. */
export interface HomeSearchReview {
    status: HomeReviewStatus;
    note: string | null;
    approved_version: number | null;
    approvals: HomeReviewApproval[];
}

export interface HomeSearchResult {
    id: string;
    title: string;
    description: string | null;
    openUrl: string;
    snippet: string;
    agent: string | null;
    canonical: boolean;
    version: number | null;
    textVersion: number | null;
    review: HomeSearchReview | null;
}

export interface HomeRecentArtifact {
    id: string;
    title: string;
    description: string | null;
    createdAt: string;
    authorName: string | null;
    agent: string | null;
    openUrl: string;
    /** Session-authenticated preview route; null for a revoked artifact. */
    previewUrl: string | null;
    revoked: boolean;
}

export interface HomeCollection {
    id: number;
    name: string;
    canonical: boolean;
    artifactCount: number;
}

export interface HomeFilterCollection {
    name: string;
    canonical: boolean;
}

export interface HomeData {
    team: { slug: string; name: string };
    indexingEnabled: boolean;
    canOpenArtifacts: boolean;
    filters: HomeFilters;
    searched: boolean;
    results: HomeSearchResult[];
    searchError: string | null;
    recent: HomeRecentArtifact[];
    recentError: string | null;
    collections: HomeCollection[];
    collectionCount: number;
    filterCollections: HomeFilterCollection[];
}

export interface DashboardProps {
    pendingInvitations: PendingInvitation[];
    setup: SetupProgress | null;
    home: HomeData | null;
}
