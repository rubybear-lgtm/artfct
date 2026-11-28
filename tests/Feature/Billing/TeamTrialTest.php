<?php

use App\Actions\Teams\CreateTeam;
use App\Contracts\AnalyticsContract;
use App\Enums\BillingPrice;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\FakeAnalytics;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Billing\BillingContract;
use App\Services\Billing\BillingService;
use App\Services\Billing\FakeBilling;
use App\Services\Billing\PlanGate;
use App\Services\Billing\PlanGateException;
use App\Services\Billing\TeamTrialService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test',
        'analytics.environment' => 'local',
        'services.worker.base_url' => 'https://worker.test',
        'services.worker.limits_write_secret' => 's',
        'services.stripe.secret' => 'sk_test_x',
    ]);
    Http::fake(['worker.test/*' => Http::response(['ok' => true])]);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $analytics->reset();
});

/**
 * A trial started before RUB-498, when Stripe ran it. These are still in
 * flight at release, so their expiry stays covered.
 */
function legacyStripeTrialTeam(): Team
{
    $team = Team::factory()->create(['plan' => Plan::Free, 'is_personal' => false]);

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $subscriptionId = 'sub_trial_legacy_'.$team->id;
    $trialEnd = now()->addDays(90);
    $billing->subscriptions[$subscriptionId] = [
        'team_slug' => $team->slug,
        'seat_count' => 1,
        'cancelled' => false,
        'status' => 'trialing',
        'trial_end' => $trialEnd->timestamp,
        'lookup_key' => BillingPrice::TeamMonthly->value,
    ];

    $team->forceFill([
        'plan' => Plan::Team,
        'stripe_customer_id' => 'cus_legacy_'.$team->id,
        'stripe_subscription_id' => $subscriptionId,
        'trial_started_at' => now(),
        'trial_ends_at' => $trialEnd,
    ])->save();

    return $team->fresh();
}

test('new_team_starting_team_gets_full_team_features_and_ninety_day_trial', function () {
    $this->freezeTime();
    $user = User::factory()->create();

    $team = app(CreateTeam::class)->handle($user, 'Trial Co');

    $team->refresh();
    expect($team->plan)->toBe(Plan::Team)
        ->and($team->trial_started_at)->not->toBeNull()
        ->and($team->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp)
        ->and($team->stripe_subscription_id)->toBeNull()
        ->and($team->stripe_customer_id)->toBeNull()
        ->and(PlanGate::hasTeamFeatures($team))->toBeTrue();

    expect(fn () => PlanGate::requireTeam($team, 'Search by description'))
        ->not->toThrow(PlanGateException::class);
    expect(fn () => PlanGate::requireTeam($team, 'Custom web address'))
        ->not->toThrow(PlanGateException::class);

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    expect($billing->subscriptions)->toBe([]);
});

test('at_trial_end_plus_one_second_team_is_free_features_upgrade_prompt_artifacts_intact_no_charge', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, 'Expires Co');
    $admin = memberOfTeam($team, TeamRole::Admin);

    $this->travelTo(now()->addDays(90)->addSecond());

    Artisan::call('billing:expire-trials');

    $team->refresh();
    expect($team->plan)->toBe(Plan::Free)
        ->and($team->stripe_subscription_id)->toBeNull()
        ->and(PlanGate::hasTeamFeatures($team))->toBeFalse();

    expect(fn () => PlanGate::requireTeam($team, 'Search by description'))
        ->toThrow(PlanGateException::class, "isn't available for this workspace");

    $response = test()->actingAs($admin)->get("/settings/teams/{$team->slug}/console");
    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->where('artifacts.0.id', '1234567890'));

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    expect($billing->charges)->toBe([])->and($billing->subscriptions)->toBe([]);
});

test('a_stripe_run_trial_from_before_rub_498_is_still_cancelled_with_no_charge_when_it_ends', function () {
    $this->freezeTime();
    $team = legacyStripeTrialTeam();
    $subscriptionId = $team->stripe_subscription_id;

    $this->travelTo(now()->addDays(90)->addSecond());
    Artisan::call('billing:expire-trials');

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    expect($team->fresh()->plan)->toBe(Plan::Free)
        ->and($team->fresh()->stripe_subscription_id)->toBeNull()
        ->and($billing->charges)->toBe([])
        ->and($billing->subscriptions[$subscriptionId]['status'] ?? null)->toBe('canceled');
});

test('expire_does_not_cancel_subscription_converted_to_active_after_card_added', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $team = legacyStripeTrialTeam();
    $subscriptionId = $team->stripe_subscription_id;
    expect($subscriptionId)->not->toBeNull();

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $billing->convertTrialToActive($subscriptionId);

    $this->travelTo(now()->addDays(90)->addSecond());

    $expired = app(TeamTrialService::class)->expireIfDue($team->fresh());

    $team->refresh();
    expect($expired)->toBeFalse()
        ->and($team->plan)->toBe(Plan::Team)
        ->and($team->stripe_subscription_id)->toBe($subscriptionId)
        ->and($team->trial_ends_at)->toBeNull()
        ->and(PlanGate::hasTeamFeatures($team))->toBeTrue()
        ->and($billing->subscriptions[$subscriptionId]['status'] ?? null)->toBe('active')
        ->and($billing->subscriptions[$subscriptionId]['cancelled'] ?? false)->toBeFalse();
});

test('expire_preserves_past_due_converted_trial_without_free_drop', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $team = legacyStripeTrialTeam();
    $subscriptionId = $team->stripe_subscription_id;
    expect($subscriptionId)->not->toBeNull();

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $billing->convertTrialToActive($subscriptionId);
    $billing->subscriptions[$subscriptionId]['status'] = 'past_due';

    $this->travelTo(now()->addDays(90)->addSecond());

    $expired = app(TeamTrialService::class)->expireIfDue($team->fresh());

    $team->refresh();
    expect($expired)->toBeFalse()
        ->and($team->plan)->toBe(Plan::Team)
        ->and($team->payment_status->value)->toBe('past_due')
        ->and($team->stripe_subscription_id)->toBe($subscriptionId)
        ->and($team->trial_ends_at)->toBeNull()
        ->and($billing->subscriptions[$subscriptionId]['cancelled'] ?? false)->toBeFalse();
});

test('trial_cannot_be_restarted_after_it_ends', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, 'One Shot Co');
    $startedAt = $team->fresh()->trial_started_at;

    $this->travelTo(now()->addDays(90)->addSecond());
    Artisan::call('billing:expire-trials');

    $again = app(TeamTrialService::class)->start($team->fresh(), $user, 'web');

    expect($again)->toBeFalse()
        ->and($team->fresh()->plan)->toBe(Plan::Free)
        ->and($team->fresh()->trial_started_at?->equalTo($startedAt))->toBeTrue()
        ->and($team->fresh()->trial_ends_at?->isPast())->toBeTrue();
});

test('upgrading_mid_trial_through_paid_checkout_clears_trial_state', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, 'Convert Co');
    expect($team->fresh()->trial_ends_at)->not->toBeNull();

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $paidSub = $billing->completeCheckout($team, BillingPrice::TeamMonthly);
    app(BillingService::class)->applyCheckoutCompleted($team->fresh(), $paidSub, Plan::Team);

    $team->refresh();
    expect($team->plan)->toBe(Plan::Team)
        ->and($team->stripe_subscription_id)->toBe($paidSub)
        ->and($team->trial_ends_at)->toBeNull()
        ->and($team->trial_started_at)->not->toBeNull()
        ->and(PlanGate::hasTeamFeatures($team))->toBeTrue();
});

test('existing_free_teams_get_a_trial_at_migration_time_and_migration_is_idempotent', function () {
    $this->freezeTime();
    $freeOwner = User::factory()->create();
    $free = Team::factory()->create(['plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $freeOwner->id]);
    $paidOwner = User::factory()->create();
    $paid = Team::factory()->create([
        'plan' => Plan::Team,
        'stripe_subscription_id' => 'sub_paid',
        'stripe_customer_id' => 'cus_paid',
        'owner_user_id' => $paidOwner->id,
    ]);

    Artisan::call('billing:grant-trials', ['--existing' => true]);
    Artisan::call('billing:grant-trials', ['--existing' => true]);

    $free->refresh();
    expect($free->plan)->toBe(Plan::Team)
        ->and($free->trial_started_at)->not->toBeNull()
        ->and($free->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp)
        ->and($free->stripe_subscription_id)->toBeNull()
        ->and($paid->fresh()->trial_started_at)->toBeNull();
});

test('trial_started_and_trial_ended_posthog_events_fire_with_listed_props', function () {
    $this->freezeTime();
    config([
        'analytics.internal.team_slugs' => [],
        'analytics.internal.user_ids' => [],
        'analytics.internal.email_domains' => [],
    ]);
    $user = User::factory()->create(['email' => 'someone@example.com']);

    $team = app(CreateTeam::class)->handle($user, 'Analytics Co');

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $started = $analytics->eventsNamed(ProductAnalytics::TRIAL_STARTED);
    expect($started)->toHaveCount(1);
    $props = $started[0]['properties'];
    expect($props)->toHaveKeys(['team_id', 'plan', 'source', 'actor_is_bot', 'is_internal', 'trial_days_left'])
        ->and($props['team_id'])->toBe($team->id)
        ->and($props['plan'])->toBe(Plan::Team->value)
        ->and($props['source'])->toBe('web')
        ->and($props['actor_is_bot'])->toBeFalse()
        ->and($props['is_internal'])->toBeFalse()
        ->and($props['trial_days_left'])->toBe(90)
        ->and($props)->not->toHaveKey('email')
        ->and($props)->not->toHaveKey('query');

    $analytics->reset();
    $this->travelTo(now()->addDays(90)->addSecond());
    Artisan::call('billing:expire-trials');

    $ended = $analytics->eventsNamed(ProductAnalytics::TRIAL_ENDED);
    expect($ended)->toHaveCount(1);
    $endProps = $ended[0]['properties'];
    expect($endProps)->toHaveKeys(['team_id', 'plan', 'source', 'actor_is_bot', 'is_internal'])
        ->and($endProps['plan'])->toBe(Plan::Team->value)
        ->and($endProps)->not->toHaveKey('email');
});

test('marketing_copy_describes_the_ninety_day_trial_and_flat_pricing', function () {
    $landing = file_get_contents(resource_path('js/pages/landing.tsx'));
    $chrome = file_get_contents(resource_path('js/components/site-chrome.tsx'));
    $terms = file_get_contents(resource_path('js/pages/legal/terms.tsx'));

    expect($chrome)->toContain('Start your 90-day free trial')
        ->and($landing)->toContain('Free for 90 days, no card needed')
        ->and($landing)->toContain('$49/month for up to 10 people, bots free')
        ->and($landing)->toContain('$5/month')
        ->and($landing)->toContain('2 months free')
        ->and($landing)->toContain('Contact us')
        ->and($landing)->toContain('AI bot teammates')
        ->and($landing)->not->toContain('everything except search by description')
        ->and($landing)->not->toContain("Team pricing isn't published yet")
        ->and($landing)->not->toContain('Billed per person')
        ->and($terms)->toContain('90-day')
        ->and($terms)->toContain('Free');
});

test('personal_teams_do_not_auto_start_a_stripe_trial', function () {
    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, "{$user->name}'s Team", isPersonal: true);

    expect($team->fresh()->plan)->toBe(Plan::Free)
        ->and($team->fresh()->trial_started_at)->toBeNull()
        ->and($team->fresh()->stripe_subscription_id)->toBeNull();
});

test('free_plan_rejects_search_by_description_with_upgrade_prompt', function () {
    $team = Team::factory()->create(['plan' => Plan::Free]);

    expect(fn () => PlanGate::requireTeam($team, 'Search by description'))
        ->toThrow(PlanGateException::class, "isn't available for this workspace");
});

test('upgrading_a_personal_team_after_the_trial_was_used_flashes_a_plain_toast_and_stays_free', function () {
    $user = User::factory()->create(['trial_claimed_at' => now()->subYear()]);
    $personal = app(CreateTeam::class)->handle($user, "{$user->name}'s Team", isPersonal: true);

    test()->actingAs($user)
        ->post(route('teams.upgrade', $personal), ['name' => 'Composio Review'])
        ->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]))
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Your workspace is now a team.',
        ]);

    $personal->refresh();
    expect($personal->is_personal)->toBeFalse()
        ->and($personal->plan)->toBe(Plan::Free)
        ->and($personal->trial_started_at)->toBeNull()
        ->and($personal->stripe_subscription_id)->toBeNull();
});

test('creating_a_team_after_the_trial_was_used_flashes_a_plain_toast_and_stays_free', function () {
    $user = User::factory()->create(['trial_claimed_at' => now()->subYear()]);
    app(CreateTeam::class)->handle($user, "{$user->name}'s Team", isPersonal: true);

    $response = test()->actingAs($user)
        ->post(route('teams.store'), ['name' => 'Used Trial Co']);

    $team = Team::query()->where('name', 'Used Trial Co')->firstOrFail();

    $response->assertRedirect(route('teams.edit', ['team' => $team->slug]))
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Team created.',
        ]);

    expect($team->plan)->toBe(Plan::Free)
        ->and($team->trial_started_at)->toBeNull()
        ->and($team->stripe_subscription_id)->toBeNull();
});

test('grant_trials_command_supports_dry_run_and_team_filter', function () {
    $this->freezeTime();
    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();
    $first = Team::factory()->create(['name' => 'First Free', 'slug' => 'first-free', 'plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $firstOwner->id]);
    $second = Team::factory()->create(['name' => 'Second Free', 'slug' => 'second-free', 'plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $secondOwner->id]);

    test()->artisan('billing:grant-trials', ['--existing' => true, '--dry-run' => true])
        ->expectsOutputToContain('Found 2 eligible person(s).')
        ->expectsOutputToContain("user #{$firstOwner->id} -> Team trial on #{$first->id} first-free")
        ->expectsOutputToContain("user #{$secondOwner->id} -> Team trial on #{$second->id} second-free")
        ->assertSuccessful();

    expect($first->fresh()->trial_started_at)->toBeNull()
        ->and($second->fresh()->trial_started_at)->toBeNull();

    test()->artisan('billing:grant-trials', ['--existing' => true, '--team' => [(string) $first->id]])
        ->expectsOutputToContain('Granted 1 of 1 eligible trial(s).')
        ->assertSuccessful();

    expect($first->fresh()->plan)->toBe(Plan::Team)
        ->and($first->fresh()->trial_started_at)->not->toBeNull()
        ->and($second->fresh()->plan)->toBe(Plan::Free)
        ->and($second->fresh()->trial_started_at)->toBeNull();
});

test('grant_trials_command_rejects_empty_team_filter_instead_of_backfilling_all_teams', function () {
    $team = Team::factory()->create(['name' => 'Untouched Free', 'plan' => Plan::Free, 'is_personal' => false]);

    test()->artisan('billing:grant-trials', ['--existing' => true, '--team' => ['   ']])
        ->expectsOutputToContain('Provide at least one non-empty --team value.')
        ->assertFailed();

    expect($team->fresh()->plan)->toBe(Plan::Free)
        ->and($team->fresh()->trial_started_at)->toBeNull();
});

test('upgrading_and_creating_teams_flash_success_toasts_when_trial_starts', function () {
    $user = User::factory()->create();
    $personal = app(CreateTeam::class)->handle($user, "{$user->name}'s Team", isPersonal: true);

    test()->actingAs($user)
        ->post(route('teams.upgrade', $personal), ['name' => 'Trial Success Co'])
        ->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]))
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Your workspace is now a team. Your 90-day Team trial is running.',
        ]);

    $response = test()->actingAs($user)
        ->post(route('teams.store'), ['name' => 'Second Trial Co']);

    $created = Team::query()->where('name', 'Second Trial Co')->firstOrFail();

    $response->assertRedirect(route('teams.edit', ['team' => $created->slug]))
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Team created.',
        ]);
});
