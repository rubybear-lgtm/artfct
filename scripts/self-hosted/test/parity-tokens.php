<?php

/**
 * Prints the storage suite's organizations and tokens as NAME=value lines.
 * `artfct tinker` runs it inside the web container, after synthetic:seed.
 */

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use App\Services\Billing\OrgLimitsWriter;

$first = Team::where('slug', 'zz-mcp-e2e')->firstOrFail();
$second = Team::where('slug', 'zz-mcp-e2e-b')->firstOrFail();

$join = function (Team $team, string $email, TeamRole $role): User {
    $user = User::firstOrCreate(['email' => $email], ['name' => $email, 'password' => Str::random(40)]);
    $team->memberships()->firstOrCreate(['user_id' => $user->id], ['role' => $role]);

    return $user;
};
$admin = $join($first, 'admin@northwind.example', TeamRole::Admin);
$join($second, $admin->email, TeamRole::Admin);
$member = $join($first, 'e2e-member@example.test', TeamRole::Member);
$member2 = $join($first, 'e2e-member2@example.test', TeamRole::Member);

foreach ([$first, $second] as $team) {
    OrgLimitsWriter::default()->push($team) || throw new RuntimeException("limits push failed for {$team->slug}");
}

$mint = fn (Team $team, User $user, TeamRole $role, ?array $scopes = null): string => OrgJwtService::default()->mint($team, $user, $role, 3600, $scopes)['token'];

foreach ([
    'TOKEN' => $mint($first, $admin, TeamRole::Admin),
    'READ_TOKEN' => $mint($first, $admin, TeamRole::Viewer, ['artifacts:read']),
    'DEPLOY_TOKEN' => $mint($first, $admin, TeamRole::Member, ['artifacts:deploy']),
    'MEMBER_TOKEN' => $mint($first, $member, TeamRole::Member),
    'MEMBER2_TOKEN' => $mint($first, $member2, TeamRole::Member),
    'OTHER_ORG_TOKEN' => $mint($second, $admin, TeamRole::Admin),
] as $name => $value) {
    echo "ARTFCT_INTEGRATION_$name=$value\n";
}
