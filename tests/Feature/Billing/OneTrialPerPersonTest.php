<?php

use App\Actions\Teams\CreateTeam;
use App\Contracts\AnalyticsContract;
use App\Enums\BillingPrice;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\TrialEndingSoon;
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
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * RUB-498: one 90-day trial per person, run by Artfct with no Stripe call.
 */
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
    Notification::fake();

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $analytics->reset();
});

function signedUpPerson(string $email = 'person@example.com'): User
{
    $user = User::factory()->create(['email' => $email]);
    app(CreateTeam::class)->handle($user, "{$user->name}'s Team", isPersonal: true);

    return $user->fresh();
}

function expectNoStripeTraffic(): void
{
    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    expect($billing->subscriptions)->toBe([])->and($billing->checkoutSessions)->toBe([]);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'stripe.com'));
}

test('signup_shows_the_question_and_just_me_starts_only_a_pro_trial_on_the_personal_workspace', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();

    test()->actingAs($user)->get(route('welcome.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome')->where('trialDays', 90));

    test()->actingAs($user)->post(route('welcome.store'), ['choice' => 'me'])
        ->assertRedirect(route('dashboard', ['current_team' => $personal->slug]));

    $personal->refresh();
    expect($personal->plan)->toBe(Plan::Pro)
        ->and($personal->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp)
        ->and($personal->stripe_customer_id)->toBeNull()
        ->and($personal->stripe_subscription_id)->toBeNull()
        ->and($user->fresh()->trial_claimed_at)->not->toBeNull()
        ->and($user->teams()->count())->toBe(1)
        ->and(PlanGate::hasTeamFeatures($personal))->toBeTrue();
    expectNoStripeTraffic();
});

test('signup_my_team_creates_a_team_with_a_team_trial_and_leaves_the_personal_workspace_free', function () {
    $this->freezeTime();
    $user = signedUpPerson();

    test()->actingAs($user)->post(route('welcome.store'), ['choice' => 'team', 'team_name' => 'Northwind Analytics'])
        ->assertRedirect();

    $team = Team::query()->where('name', 'Northwind Analytics')->firstOrFail();
    expect($team->plan)->toBe(Plan::Team)
        ->and($team->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp)
        ->and($team->stripe_customer_id)->toBeNull()
        ->and($team->stripe_subscription_id)->toBeNull()
        ->and($user->personalTeam()->plan)->toBe(Plan::Free)
        ->and($user->personalTeam()->trial_ends_at)->toBeNull();
    expectNoStripeTraffic();
});

test('signup_team_choice_requires_a_team_name', function () {
    $user = signedUpPerson();

    test()->actingAs($user)->post(route('welcome.store'), ['choice' => 'team'])
        ->assertSessionHasErrors('team_name');

    expect($user->fresh()->trial_claimed_at)->toBeNull();
});

test('the_question_is_not_shown_again_once_the_trial_was_used', function () {
    $user = signedUpPerson();
    test()->actingAs($user)->post(route('welcome.store'), ['choice' => 'me']);

    test()->actingAs($user)->get(route('welcome.show'))->assertRedirect();
    test()->actingAs($user)->post(route('welcome.store'), ['choice' => 'team', 'team_name' => 'Second Try'])->assertRedirect();

    expect(Team::query()->where('name', 'Second Try')->exists())->toBeFalse();
});

test('a_trial_gives_ninety_days_of_features_with_no_stripe_customer', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();

    expect(app(TeamTrialService::class)->start($personal, $user, 'signup'))->toBeTrue();

    $personal->refresh();
    expect(PlanGate::hasTeamFeatures($personal))->toBeTrue()
        ->and(PlanGate::hasBotAccess($personal))->toBeTrue()
        ->and(app(TeamTrialService::class)->daysLeft($personal))->toBe(90)
        ->and($personal->stripe_customer_id)->toBeNull();
    expect(fn () => PlanGate::requireTeam($personal, 'Search by description'))->not->toThrow(PlanGateException::class);
    expectNoStripeTraffic();
});

test('nobody_gets_a_second_trial_after_it_ends_or_after_making_or_converting_a_workspace', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');

    $this->travelTo(now()->addDays(91));
    Artisan::call('billing:expire-trials');
    expect($personal->fresh()->plan)->toBe(Plan::Free);

    expect(app(TeamTrialService::class)->start($personal->fresh(), $user, 'web'))->toBeFalse();

    $created = app(CreateTeam::class)->handle($user, 'After Trial Co');
    expect($created->fresh()->plan)->toBe(Plan::Free)->and($created->fresh()->trial_ends_at)->toBeNull();

    $another = signedUpPerson('other@example.com');
    $anotherPersonal = $another->personalTeam();
    test()->actingAs($another)->post(route('teams.upgrade', $anotherPersonal), ['name' => 'Converted Co']);
    $converted = $anotherPersonal->fresh();
    expect($converted->plan)->toBe(Plan::Team);

    // They used their trial on the conversion, so creating yet another team gets nothing.
    $third = app(CreateTeam::class)->handle($another, 'Third Co');
    expect($third->fresh()->plan)->toBe(Plan::Free);
});

test('making_a_team_during_a_pro_trial_moves_the_clock_and_the_new_personal_workspace_is_free', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');
    $endsAt = $personal->fresh()->trial_ends_at;

    $this->travelTo(now()->addDays(30));

    $team = app(CreateTeam::class)->handle($user, 'Moved Clock Co');

    $team->refresh();
    $personal->refresh();
    expect($team->plan)->toBe(Plan::Team)
        ->and($team->trial_ends_at?->equalTo($endsAt))->toBeTrue()
        ->and(app(TeamTrialService::class)->daysLeft($team))->toBe(60)
        ->and($personal->plan)->toBe(Plan::Free)
        ->and($personal->trial_ends_at)->toBeNull()
        ->and(PlanGate::hasTeamFeatures($personal))->toBeFalse();
    expectNoStripeTraffic();
});

test('a_stale_copy_of_the_personal_workspace_cannot_move_the_clock_a_second_time', function () {
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');
    $staleCopy = $personal->fresh();

    $first = app(CreateTeam::class)->handle($user, 'First Co');
    $second = app(CreateTeam::class)->handle($user, 'Second Co');

    expect(app(TeamTrialService::class)->moveClock($staleCopy, $second->fresh()))->toBeFalse()
        ->and($first->fresh()->plan)->toBe(Plan::Team)
        ->and($second->fresh()->plan)->toBe(Plan::Free)
        ->and($second->fresh()->trial_ends_at)->toBeNull()
        ->and($personal->fresh()->plan)->toBe(Plan::Free);
});

test('a_stale_copy_cannot_convert_a_workspace_whose_trial_already_moved_to_a_team', function () {
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');
    $staleCopy = $personal->fresh();

    $team = app(CreateTeam::class)->handle($user, 'Moved First Co');

    app(TeamTrialService::class)->convertRunningTrialToTeam($staleCopy);

    expect($personal->fresh()->plan)->toBe(Plan::Free)
        ->and($personal->fresh()->trial_ends_at)->toBeNull()
        ->and($team->fresh()->plan)->toBe(Plan::Team)
        ->and($team->fresh()->trial_ends_at)->not->toBeNull();
});

test('converting_a_personal_workspace_on_a_pro_trial_moves_the_remaining_days_to_the_team', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');
    $endsAt = $personal->fresh()->trial_ends_at;
    $this->travelTo(now()->addDays(10));

    test()->actingAs($user)->post(route('teams.upgrade', $personal), ['name' => 'Converted Co'])
        ->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]));

    $converted = $personal->fresh();
    $freshPersonal = $user->fresh()->personalTeam();
    expect($converted->is_personal)->toBeFalse()
        ->and($converted->plan)->toBe(Plan::Team)
        ->and($converted->trial_ends_at?->equalTo($endsAt))->toBeTrue()
        ->and($freshPersonal->id)->not->toBe($converted->id)
        ->and($freshPersonal->plan)->toBe(Plan::Free)
        ->and($freshPersonal->trial_ends_at)->toBeNull();
});

test('a_paying_pro_user_who_makes_a_team_keeps_the_subscription_on_the_new_personal_workspace', function () {
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    $personal->forceFill([
        'plan' => Plan::Pro,
        'payment_status' => PaymentStatus::Active,
        'stripe_customer_id' => 'cus_pro',
        'stripe_subscription_id' => 'sub_pro',
        'seats_billed' => 1,
    ])->save();

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);

    test()->actingAs($user)->post(route('teams.upgrade', $personal), ['name' => 'Paid Pro Team']);

    $freshPersonal = $user->fresh()->personalTeam();
    expect($freshPersonal->id)->not->toBe($personal->id)
        ->and($freshPersonal->plan)->toBe(Plan::Pro)
        ->and($freshPersonal->stripe_customer_id)->toBe('cus_pro')
        ->and($freshPersonal->stripe_subscription_id)->toBe('sub_pro')
        ->and($personal->fresh()->stripe_subscription_id)->toBeNull()
        ->and($personal->fresh()->stripe_customer_id)->toBeNull()
        ->and($personal->fresh()->is_personal)->toBeFalse()
        ->and($billing->charges)->toBe([]);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'stripe.com'));
});

test('an_invited_teammate_starts_their_trial_from_the_button_on_their_personal_workspace', function () {
    $this->freezeTime();
    $owner = signedUpPerson('owner@example.com');
    $team = app(CreateTeam::class)->handle($owner, 'Inviting Co');
    $invited = signedUpPerson('invited@example.com');
    $team->memberships()->create(['user_id' => $invited->id, 'role' => TeamRole::Member]);
    $personal = $invited->personalTeam();

    test()->actingAs($invited)->get(route('teams.billing.show', ['team' => $personal->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('team.canStartTrial', true));

    test()->actingAs($invited)->post(route('teams.billing.trial', ['team' => $personal->slug]))
        ->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]));

    $personal->refresh();
    expect($personal->plan)->toBe(Plan::Pro)
        ->and($personal->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp);

    test()->actingAs($invited)->post(route('teams.billing.trial', ['team' => $personal->slug]))
        ->assertRedirect();
    expect($personal->fresh()->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp);
});

test('pro_can_be_bought_on_a_personal_workspace_and_team_cannot', function () {
    $user = signedUpPerson();
    $personal = $user->personalTeam();

    $response = test()->actingAs($user)->post(route('teams.billing.checkout', ['team' => $personal->slug]), ['plan' => 'pro', 'interval' => 'month'], ['X-Inertia' => 'true']);
    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))->toStartWith('https://checkout.stripe.test/');

    $rejected = test()->actingAs($user)->post(route('teams.billing.checkout', ['team' => $personal->slug]), ['plan' => 'team', 'interval' => 'month']);
    $rejected->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]));
});

test('a_card_during_a_trial_charges_at_once_and_ends_the_trial', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $subscriptionId = $billing->completeCheckout($personal, BillingPrice::ProMonthly);
    app(BillingService::class)->applyCheckoutCompleted($personal->fresh(), $subscriptionId, Plan::Pro);

    $personal->refresh();
    expect($personal->plan)->toBe(Plan::Pro)
        ->and($personal->stripe_subscription_id)->toBe($subscriptionId)
        ->and($personal->trial_ends_at)->toBeNull()
        ->and(app(TeamTrialService::class)->isActive($personal))->toBeFalse();

    // The paid plan survives the day the trial would have ended.
    $this->travelTo(now()->addDays(91));
    Artisan::call('billing:expire-trials');
    expect($personal->fresh()->plan)->toBe(Plan::Pro);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $ended = $analytics->eventsNamed(ProductAnalytics::TRIAL_ENDED);
    expect($ended)->toHaveCount(1)->and($ended[0]['properties']['plan'])->toBe(Plan::Pro->value);
});

test('after_ninety_days_unpaid_the_workspace_is_free_paid_features_are_refused_and_artifacts_are_kept', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');

    $this->travelTo(now()->addDays(90)->addSecond());
    Artisan::call('billing:expire-trials');

    $personal->refresh();
    expect($personal->plan)->toBe(Plan::Free)
        ->and(PlanGate::hasTeamFeatures($personal))->toBeFalse();
    expect(fn () => PlanGate::requireTeam($personal, 'Search by description'))
        ->toThrow(PlanGateException::class, "isn't available for this workspace");

    test()->actingAs($user)->get("/settings/teams/{$personal->slug}/console")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('artifacts.0.id', '1234567890'));
    expectNoStripeTraffic();
});

test('the_release_command_grants_one_trial_to_existing_people_and_skips_comped_teams', function () {
    $this->freezeTime();
    $soloUser = signedUpPerson('solo@example.com');
    $teamOwner = signedUpPerson('owner@example.com');
    $team = Team::factory()->create(['plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $teamOwner->id]);
    $team->memberships()->create(['user_id' => $teamOwner->id, 'role' => TeamRole::Admin]);
    $comped = signedUpPerson('comped@example.com');
    $compedTeam = Team::factory()->create(['plan' => Plan::Team, 'is_personal' => false, 'owner_user_id' => $comped->id]);
    $compedTeam->memberships()->create(['user_id' => $comped->id, 'role' => TeamRole::Admin]);
    $alreadyTrialed = signedUpPerson('used@example.com');
    $alreadyTrialed->forceFill(['trial_claimed_at' => now()->subYear()])->save();

    test()->artisan('billing:grant-trials', ['--existing' => true, '--dry-run' => true])
        ->expectsOutputToContain('Found 2 eligible person(s).')
        ->assertSuccessful();
    expect($soloUser->personalTeam()->plan)->toBe(Plan::Free)->and($team->fresh()->plan)->toBe(Plan::Free);

    Artisan::call('billing:grant-trials', ['--existing' => true]);
    Artisan::call('billing:grant-trials', ['--existing' => true]);

    expect($soloUser->personalTeam()->fresh()->plan)->toBe(Plan::Pro)
        ->and($team->fresh()->plan)->toBe(Plan::Team)
        ->and($team->fresh()->trial_ends_at?->timestamp)->toBe(now()->addDays(90)->timestamp)
        ->and($teamOwner->personalTeam()->fresh()->plan)->toBe(Plan::Free)
        ->and($compedTeam->fresh()->trial_started_at)->toBeNull()
        ->and($comped->personalTeam()->fresh()->plan)->toBe(Plan::Free)
        ->and($alreadyTrialed->personalTeam()->fresh()->plan)->toBe(Plan::Free);
    expectNoStripeTraffic();
});

test('the_release_command_can_be_limited_to_the_owners_of_given_teams', function () {
    $ownerA = signedUpPerson('a@example.com');
    $ownerB = signedUpPerson('b@example.com');
    $teamA = Team::factory()->create(['slug' => 'team-a', 'plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $ownerA->id]);
    Team::factory()->create(['slug' => 'team-b', 'plan' => Plan::Free, 'is_personal' => false, 'owner_user_id' => $ownerB->id]);

    test()->artisan('billing:grant-trials', ['--existing' => true, '--team' => ['team-a']])
        ->expectsOutputToContain('Granted 1 of 1 eligible trial(s).')
        ->assertSuccessful();

    expect($teamA->fresh()->plan)->toBe(Plan::Team)
        ->and($ownerB->fresh()->trial_claimed_at)->toBeNull();

    test()->artisan('billing:grant-trials', ['--existing' => true, '--team' => ['   ']])
        ->expectsOutputToContain('Provide at least one non-empty --team value.')
        ->assertFailed();
});

test('days_left_and_the_end_reminder_work_for_both_plans', function (bool $isPersonal, string $planName) {
    $this->freezeTime();
    $user = signedUpPerson();
    $workspace = $isPersonal ? $user->personalTeam() : app(CreateTeam::class)->handle($user, 'Reminder Co');
    app(TeamTrialService::class)->start($workspace, $user, 'signup');
    $workspace->refresh();
    expect($workspace->trial_ends_at)->not->toBeNull();

    test()->actingAs($user)->get(route('dashboard', ['current_team' => $workspace->slug]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentTeam.onTrial', true)
            ->where('currentTeam.trialPlan', $workspace->plan->value)
            ->where('currentTeam.trialDaysLeft', 90));

    Artisan::call('billing:send-trial-reminders');
    Notification::assertNothingSent();

    $this->travelTo(now()->addDays(84));
    Artisan::call('billing:send-trial-reminders');
    Artisan::call('billing:send-trial-reminders');

    Notification::assertSentToTimes($user, TrialEndingSoon::class, 1);
    Notification::assertSentTo($user, TrialEndingSoon::class, function (TrialEndingSoon $notification) use ($user, $planName) {
        $mail = $notification->toMail($user);

        return str_contains($mail->subject, $planName) && $notification->daysLeft === 6;
    });
})->with([
    'pro on a personal workspace' => [true, 'Pro'],
    'team on a team' => [false, 'Team'],
]);

test('trial_started_and_trial_ended_events_carry_the_plan', function () {
    $this->freezeTime();
    $user = signedUpPerson();
    $personal = $user->personalTeam();

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);

    app(TeamTrialService::class)->start($personal, $user, 'signup');
    $started = $analytics->eventsNamed(ProductAnalytics::TRIAL_STARTED);
    expect($started)->toHaveCount(1)
        ->and($started[0]['properties']['plan'])->toBe('pro')
        ->and($started[0]['properties']['source'])->toBe('signup')
        ->and($started[0]['properties']['trial_days_left'])->toBe(90);

    $this->travelTo(now()->addDays(91));
    Artisan::call('billing:expire-trials');
    $ended = $analytics->eventsNamed(ProductAnalytics::TRIAL_ENDED);
    expect($ended)->toHaveCount(1)->and($ended[0]['properties']['plan'])->toBe('pro');
});

test('upgrade_buttons_explain_why_nothing_happened_while_stripe_cannot_charge', function () {
    $user = signedUpPerson();
    $personal = $user->personalTeam();
    app(TeamTrialService::class)->start($personal, $user, 'signup');

    /** @var FakeBilling $billing */
    $billing = app(BillingContract::class);
    $billing->failCheckoutWith = new RuntimeException('Your account cannot currently make live charges.');

    test()->actingAs($user)->post(route('teams.billing.checkout', ['team' => $personal->slug]), ['plan' => 'pro', 'interval' => 'month'])
        ->assertRedirect(route('teams.billing.show', ['team' => $personal->slug]))
        ->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => 'Payments are not switched on yet, so nothing was charged. Your trial and Free plan are unchanged. Try again soon.',
        ]);

    expect($personal->fresh()->plan)->toBe(Plan::Pro)->and($personal->fresh()->trial_ends_at)->not->toBeNull();
});

test('signup_pricing_billing_and_terms_copy_describe_the_one_trial_rules', function () {
    $read = fn (string $path): string => (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path($path)));
    $landing = $read('js/pages/landing.tsx');
    $chrome = $read('js/components/site-chrome.tsx');
    $terms = $read('js/pages/legal/terms.tsx');
    $welcome = $read('js/pages/welcome.tsx');
    $billing = $read('js/pages/teams/billing.tsx');

    expect($welcome)->toContain('Just me')->and($welcome)->toContain('My team')
        ->and($chrome)->toContain('Start your 90-day free trial')
        ->and($landing)->toContain('Try Pro free for 90 days')
        ->and($landing)->toContain('$5/month')->and($landing)->toContain('$49/month for up to 10 people')
        ->and($terms)->toContain('one 90-day free trial')->and($terms)->toContain('no second trial')
        ->and($billing)->toContain('Start my 90-day trial')
        ->and($billing)->toContain('charged right away');
});
