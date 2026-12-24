<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SelfHostedSetupRequest;
use App\Services\SelfHosted\FirstRunSetup;
use App\Services\SelfHosted\LocalSignIn;
use App\Support\SelfHosted;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * First-run setup of a self-hosted deployment without WorkOS (RUB-692). It
 * answers 404 everywhere else and sends people to sign-in once it is done.
 */
class SelfHostedSetupController extends Controller
{
    public function show(FirstRunSetup $setup): Response|RedirectResponse
    {
        abort_unless(SelfHosted::usesLocalSignIn(), 404);

        if (! $setup->isPending()) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/setup', ['tokenConfigured' => $setup->hasUsableToken()]);
    }

    public function store(SelfHostedSetupRequest $request, FirstRunSetup $setup, LocalSignIn $signIn): SymfonyResponse
    {
        if (! $setup->isPending()) {
            return redirect()->route('login');
        }

        $validated = $request->validated();

        if (! $setup->accepts($validated['setup_token'])) {
            throw ValidationException::withMessages(['setup_token' => __('That setup token is not right. Use the value of ARTFCT_SETUP_TOKEN from your deployment.')]);
        }

        $user = $setup->complete($validated['name'], $validated['email'], $validated['password'], $validated['organization']);

        if ($user === null) {
            return redirect()->route('login');
        }

        Auth::login($user);

        return $signIn->start($request, $user);
    }
}
