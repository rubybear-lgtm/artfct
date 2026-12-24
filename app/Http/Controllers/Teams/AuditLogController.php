<?php

namespace App\Http\Controllers\Teams;

use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\PlanGate;
use App\Services\Billing\PlanGateException;
use App\Services\Governance\SiemExportService;
use App\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only view of a team's audit trail, newest first, for governance
 * admins, plus the plan-gated JSON Lines export. Rows are append-only;
 * nothing here writes except the export's own audit entry.
 */
class AuditLogController extends Controller
{
    public function index(Request $request, Team $team): Response
    {
        $this->authorizeAdmin($request, $team);

        $filters = $request->validate([
            'type' => ['nullable', 'string'],
            'actor' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $type = AuditEventType::tryFrom((string) ($filters['type'] ?? ''));

        $paginator = AuditEvent::query()
            ->where('team_id', $team->id)
            ->when($type, fn ($query) => $query->where('event_type', $type))
            ->when($filters['actor'] ?? null, fn ($query, $actor) => $this->isStaffActor($actor)
                ? $query->where(fn ($staff) => $staff->where('actor', 'staff')->orWhere('actor', 'like', 'staff:%'))
                : $query->where('actor', $actor))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', $to.' 23:59:59'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $names = $this->actorNames($paginator->getCollection()->pluck('actor')->unique());

        $events = $paginator->through(fn (AuditEvent $event): array => [
            'id' => $event->id,
            'type' => $event->event_type->value,
            'typeLabel' => $event->event_type->label(),
            'actor' => $this->isStaffActor($event->actor) ? 'staff' : $event->actor,
            'actorName' => $names[$event->actor] ?? $event->actor,
            'target' => $event->target,
            'reason' => $event->reason,
            'outcome' => $event->outcome,
            'ip' => $event->ip,
            'at' => $event->created_at->toIso8601String(),
        ]);

        $members = $this->personPicker($team);

        return Inertia::render('teams/audit', [
            'team' => ['slug' => $team->slug, 'name' => $team->name],
            'events' => $events,
            'types' => array_values(array_map(fn (AuditEventType $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ], array_filter(AuditEventType::cases(), fn (AuditEventType $case): bool => ! $case->isInternalOnly()))),
            'members' => $members,
            'total' => $paginator->total(),
            'filters' => [
                'type' => $type?->value,
                'actor' => $filters['actor'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'canExport' => PlanGate::hasFeature($team, 'siem_export'),
        ]);
    }

    public function export(Request $request, Team $team, SiemExportService $export): StreamedResponse
    {
        $this->authorizeAdmin($request, $team);

        try {
            $jsonl = $export->export($team, (string) $request->user()->id, (string) ClientIp::for($request), (string) $request->userAgent());
        } catch (PlanGateException $exception) {
            abort(403, $exception->getMessage());
        }

        return response()->streamDownload(
            fn () => print ($jsonl),
            "{$team->slug}-audit.jsonl",
            ['Content-Type' => 'application/x-ndjson'],
        );
    }

    private function authorizeAdmin(Request $request, Team $team): void
    {
        abort_unless($request->user()->belongsToTeam($team), 404);
        Gate::authorize('manageGovernance', $team);
    }

    /**
     * Names for the Person filter: current members plus anyone numeric who
     * acted on this team but has since left. Removing a member must not erase
     * their events from the filter, and a departed user keeps their name (a
     * deleted row still reads "deleted user"). Sorted by name.
     *
     * @return Collection<int, array{id: string, name: string}>
     */
    private function personPicker(Team $team): Collection
    {
        $actorIds = AuditEvent::query()
            ->where('team_id', $team->id)
            ->distinct()
            ->pluck('actor')
            ->filter(fn (string $actor): bool => ctype_digit($actor));

        $memberIds = $team->members()
            ->pluck('users.id')
            ->map(fn (int $id): string => (string) $id);

        /** @var Collection<int, string> $ids */
        $ids = $memberIds->merge($actorIds)->map(fn (int|string $id): string => (string) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $users = User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'email', 'is_bot'])
            ->keyBy(fn (User $user): string => (string) $user->id);

        $entries = $ids->map(function (string $id) use ($users): array {
            /** @var User|null $user */
            $user = $users->get($id);

            return [
                'id' => $id,
                'name' => $user !== null ? $user->name : (string) __('deleted user'),
                'email' => $user?->email,
                'isBot' => $user?->isBot() ?? false,
            ];
        });

        $nameCounts = $entries->countBy('name');

        $labeled = $entries->map(function (array $entry) use ($nameCounts): array {
            $label = $entry['name'];

            if (($nameCounts[$label] ?? 0) > 1) {
                if ($entry['isBot']) {
                    $label = "{$label} (bot)";
                } elseif (is_string($entry['email']) && $entry['email'] !== '') {
                    $label = "{$label} ({$entry['email']})";
                } else {
                    $label = "{$label} (#{$entry['id']})";
                }
            }

            return [
                'id' => $entry['id'],
                'name' => $label,
            ];
        });

        $labelCounts = $labeled->countBy('name');

        return $labeled
            ->map(function (array $entry) use ($labelCounts): array {
                if (($labelCounts[$entry['name']] ?? 0) > 1) {
                    $entry['name'] = "{$entry['name']} (#{$entry['id']})";
                }

                return $entry;
            })
            ->unique('name')
            ->sortBy('name')
            ->values();
    }

    /**
     * Operator events are stored with a `staff:{user_id}` actor (spec 17).
     * The tenant sees them as one anonymous party, never the individual.
     */
    private function isStaffActor(string $actor): bool
    {
        return $actor === 'staff' || str_starts_with($actor, 'staff:');
    }

    /**
     * Actor strings are user ids for people; `staff:*` actors are shown as
     * "artfct staff" without naming the individual; anything else (`cli`,
     * `slack:unfurl`) is shown as is, and ids of deleted users read
     * "deleted user".
     *
     * @param  Collection<int, string>  $actors
     * @return array<string, string>
     */
    private function actorNames($actors): array
    {
        $ids = $actors->filter(fn (string $actor): bool => ctype_digit($actor))->values();
        $users = User::query()->whereIn('id', $ids)->pluck('name', 'id');

        $names = $ids->mapWithKeys(fn (string $id): array => [
            $id => (string) ($users[(int) $id] ?? __('deleted user')),
        ])->all();

        foreach ($actors as $actor) {
            if ($this->isStaffActor($actor)) {
                $names[$actor] = __('artfct staff');
            }
        }

        return $names;
    }
}
