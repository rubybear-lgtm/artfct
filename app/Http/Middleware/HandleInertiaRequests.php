<?php

namespace App\Http\Middleware;

use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Models\Team;
use App\Services\Billing\PlanGate;
use App\Services\Billing\QuotaService;
use App\Services\Billing\TeamEntitlements;
use App\Services\Billing\TeamTrialService;
use App\Services\FeatureFlags;
use App\Support\SelfHosted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'teams' => fn () => $request->user()?->toUserTeams(includeCurrent: true) ?? [],
            'features' => function () use ($request): array {
                $team = $request->attributes->get('feature_team') ?? $request->route('team') ?? $request->route('current_team');

                // Team routes carry a raw slug unless the controller type-hints
                // the Team model (e.g. the dashboard): resolve it so
                // browser-exposed flags reach every team page.
                if (is_string($team)) {
                    $team = Team::where('slug', $team)->first();
                }

                return $team instanceof Team && $request->user()?->belongsToTeam($team)
                    ? app(FeatureFlags::class)->forBrowser($team)
                    : [];
            },
            // A cached read of the current team's quota so every page can show a
            // warning or over-quota banner; null when the Worker is unreachable.
            // Skipped on the standalone artifact viewer (ViewerLayout renders no
            // quota banner) so opening an artifact never waits on a quota read.
            'quota' => function () use ($request): ?array {
                if ($request->routeIs('artifacts.show', 'artifacts.version')) {
                    return null;
                }

                $team = $request->user()?->currentTeam;

                if ($team === null) {
                    return null;
                }

                try {
                    // Versioned because the cached payload gained the storage
                    // and artifacts dimensions: the database store keeps
                    // entries written by a previous deploy for up to a minute,
                    // and the layout reads quota.storage.used without a
                    // fallback. Flexible caching serves stale immediately after
                    // 60s and refreshes after the response is sent.
                    return Cache::flexible("quota-banner:v2:{$team->id}", [60, 300], function () use ($team): array {
                        $status = app(QuotaService::class)->status($team);

                        return [
                            'warning' => $status->anyWarning(),
                            'exceeded' => $status->anyExceeded(),
                            'storage' => [
                                'used' => $status->storageBytes,
                                'limit' => $status->storageLimitBytes,
                                'percent' => $status->storagePercent,
                                'warning' => $status->storageWarning,
                                'exceeded' => $status->storageExceeded,
                            ],
                            'artifacts' => [
                                'used' => $status->artifactsThisPeriod,
                                'limit' => $status->artifactsLimit,
                                'percent' => $status->artifactsPercent,
                                'warning' => $status->artifactsWarning,
                                'exceeded' => $status->artifactsExceeded,
                            ],
                        ];
                    });
                } catch (\Throwable) {
                    return null;
                }
            },
            'currentTeam' => function () use ($request) {
                $team = $request->user()?->currentTeam;

                if ($team === null) {
                    return null;
                }

                $entitlements = TeamEntitlements::resolve($team, $request->user());
                $onTrial = app(TeamTrialService::class)->isActive($team);

                $trialDaysLeft = null;
                if ($onTrial && $team->trial_ends_at !== null) {
                    $trialDaysLeft = max(0, (int) ceil(now()->diffInDays($team->trial_ends_at, absolute: false)));
                }

                return [
                    'id' => $team->id,
                    'slug' => $team->slug,
                    'name' => $team->name,
                    'plan' => ($team->plan ?? Plan::Free)->value,
                    'planTier' => $entitlements->planTier,
                    'paymentStatus' => ($team->payment_status ?? PaymentStatus::Active)->value,
                    'isPersonal' => (bool) $team->is_personal,
                    'isOwner' => $team->owner_user_id !== null && $team->owner_user_id === $request->user()->id,
                    'role' => $entitlements->role?->value,
                    'isAdmin' => $entitlements->can(TeamEntitlements::VIEW_ADMIN),
                    'onTrial' => $onTrial,
                    'trialPlan' => $onTrial ? ($team->plan ?? Plan::Free)->value : null,
                    'trialDaysLeft' => $trialDaysLeft,
                    'trialEndsAt' => $onTrial ? $team->trial_ends_at?->toIso8601String() : null,
                ];
            },
            'entitlements' => function () use ($request): ?array {
                $team = $request->user()?->currentTeam;
                $user = $request->user();

                if ($team === null || $user === null) {
                    return null;
                }

                return TeamEntitlements::resolve($team, $user)->toArray();
            },
            'selfHosted' => SelfHosted::isSelfHosted(),
            'regulatedMode' => SelfHosted::isRegulatedMode(),
            'license' => fn (): ?array => SelfHosted::isSelfHosted() ? PlanGate::licenseState()->toInertiaArray() : null,
            // Public PostHog browser config only. The key is a project token;
            // with enabled false the client must stay a no-op.
            'analytics' => SelfHosted::telemetryDisabled()
                ? [
                    'enabled' => false,
                    'apiKey' => '',
                    'host' => '',
                    'environment' => '',
                ]
                : [
                    'enabled' => (bool) config('analytics.enabled')
                        && is_string(config('analytics.api_key'))
                        && config('analytics.api_key') !== '',
                    'apiKey' => config('analytics.enabled') ? config('analytics.api_key') : null,
                    'host' => config('analytics.host'),
                    'environment' => config('analytics.environment'),
                ],
        ];
    }
}
