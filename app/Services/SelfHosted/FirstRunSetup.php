<?php

namespace App\Services\SelfHosted;

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Support\SelfHosted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates the first admin and organization of a self-hosted deployment, once.
 * The operator proves who they are with `ARTFCT_SETUP_TOKEN`, so reaching the
 * page before they do is not enough to take the deployment over.
 */
final class FirstRunSetup
{
    private const MINIMUM_TOKEN_LENGTH = 16;

    public function __construct(private readonly CreateTeam $createTeam) {}

    public function isPending(): bool
    {
        return SelfHosted::usesLocalSignIn() && ! DB::table('self_hosted_setups')->exists();
    }

    public function hasUsableToken(): bool
    {
        return strlen($this->token()) >= self::MINIMUM_TOKEN_LENGTH;
    }

    public function accepts(string $token): bool
    {
        return $this->hasUsableToken() && hash_equals($this->token(), $token);
    }

    /**
     * Returns null when another request finished setup first.
     */
    public function complete(string $name, string $email, #[\SensitiveParameter] string $password, string $organization): ?User
    {
        try {
            return DB::transaction(function () use ($name, $email, $password, $organization): User {
                // Claimed first, so a second request waits here and then fails
                // before it creates anything.
                DB::table('self_hosted_setups')->insert(['id' => 1, 'completed_at' => now()]);

                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'email_verified_at' => now(),
                    'password' => $password,
                ]);

                $this->createTeam->handle($user, $organization);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->isPending()) {
                throw $exception;
            }

            return null;
        }
    }

    private function token(): string
    {
        return trim((string) config('artfct.setup_token', ''));
    }
}
