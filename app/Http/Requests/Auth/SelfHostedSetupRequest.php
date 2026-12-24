<?php

namespace App\Http\Requests\Auth;

use App\Rules\TeamName;
use App\Support\SelfHosted;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class SelfHostedSetupRequest extends FormRequest
{
    /**
     * Runs before validation, so a deployment without local sign-in answers
     * 404 and never describes the form.
     */
    protected function prepareForValidation(): void
    {
        abort_unless(SelfHosted::usesLocalSignIn(), 404);

        $this->merge(['email' => Str::lower(trim($this->string('email')->value()))]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', SelfHosted::passwordRule()],
            'organization' => ['required', 'string', 'max:255', new TeamName],
        ];
    }
}
