<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SelfHosted\LocalSignIn;
use App\Support\SelfHosted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Email and password sign-in for a self-hosted deployment without WorkOS
 * (RUB-692). Every refusal reads the same, so it cannot be used to find out
 * which accounts exist, are deactivated or have a password.
 */
class PasswordLoginController extends Controller
{
    public function __invoke(Request $request, LocalSignIn $signIn): Response
    {
        abort_unless(SelfHosted::usesLocalSignIn(), 404);

        $validated = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $accepted = Auth::attemptWhen(
            ['email' => Str::lower(trim($validated['email'])), 'password' => $validated['password']],
            fn (User $user): bool => $user->deactivated_at === null && ! $user->isBot(),
        );

        if (! $accepted) {
            throw ValidationException::withMessages(['email' => __('That email and password do not match an account.')]);
        }

        /** @var User $user */
        $user = Auth::user();

        return $signIn->start($request, $user);
    }
}
