<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    /**
     * Failed sign-ins allowed before a pause: [attempts, window in seconds], per key.
     *
     *   email and IP   the original Breeze limit: one person guessing one account.
     *   IP alone       one machine trying many addresses (password spraying). Only failures count, because a whole
     *                  campus can share one public address, and 20 wrong passwords a minute from it is still unusual.
     *   email alone    one account tried from many machines. There is no lockout: once the window passes, the owner
     *                  (or anyone) may try again, so nobody can lock a classmate out for good.
     *
     * Every window is one minute, so a student who mistypes ten times waits at most a minute, never longer.
     */
    public const LIMITS = [
        'email_ip' => [10, 60],
        'ip' => [20, 60],
        'email' => [10, 60],
    ];

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            $this->hitLimits();

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // A deactivated account is turned away here rather than deeper in, so
        // it cannot reach any screen regardless of which middleware guards it.
        if (! Auth::user()->is_active) {
            Auth::logout();
            $this->session()->invalidate();
            $this->session()->regenerateToken();

            $this->hitLimits();

            throw ValidationException::withMessages([
                'email' => 'This account has been deactivated. Contact your administrator.',
            ]);
        }

        // The IP count is left to run out on its own: clearing it on a success would let one account the sprayer
        // owns reset the count for all the others.
        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->keyFor('email'));
    }

    /** Counts one failed attempt against every limit. */
    protected function hitLimits(): void
    {
        foreach (self::LIMITS as $name => [, $window]) {
            RateLimiter::hit($this->keyFor($name), $window);
        }
    }

    /** The cache key for one of the LIMITS. */
    public function keyFor(string $name): string
    {
        return match ($name) {
            'email_ip' => $this->throttleKey(),
            'ip' => 'login-ip|'.$this->ip(),
            'email' => 'login-email|'.Str::transliterate(Str::lower($this->string('email'))),
        };
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $blocked = collect(self::LIMITS)
            ->filter(fn (array $limit, string $name) => RateLimiter::tooManyAttempts($this->keyFor($name), $limit[0]))
            ->keys();

        if ($blocked->isEmpty()) {
            return;
        }

        event(new Lockout($this));

        // The longest wait of the limits reached, so the message never promises a retry that would still be refused.
        $seconds = $blocked->map(fn (string $name) => RateLimiter::availableIn($this->keyFor($name)))->max();

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
