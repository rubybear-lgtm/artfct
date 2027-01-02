<?php

namespace App\Services\Artifacts;

use App\Contracts\ArtifactDirectory;
use App\Models\Team;
use App\Models\User;

/**
 * The artifact a signed-in member may see, and the team it belongs to (RUB-438).
 *
 * The artifact viewer and the review page both resolve access through this, so
 * neither can disagree about who may open a page. Current team is tried first;
 * a team the caller is not in is never asked about.
 */
final class SignedInArtifactLookup
{
    public function __construct(private readonly ArtifactDirectory $artifacts) {}

    /**
     * @return array{0: Team, 1: array<string, mixed>}|null
     */
    public function find(User $user, string $artifactId): ?array
    {
        $teams = $user->teams()->orderBy('teams.id')->get();

        if ($user->current_team_id !== null) {
            $currentTeamId = $user->current_team_id;
            $teams = $teams->sortBy(fn (Team $team): int => $team->id === $currentTeamId ? 0 : 1)->values();
        }

        foreach ($teams as $team) {
            $artifact = $this->artifacts->getArtifact($team->slug, $artifactId);

            // A deleted/revoked artifact must 404 for a signed-in member the
            // same way a missing id does (RUB-515).
            if ($artifact !== null && ($artifact['revoked_at'] ?? null) === null) {
                return [$team, $artifact];
            }
        }

        return null;
    }
}
