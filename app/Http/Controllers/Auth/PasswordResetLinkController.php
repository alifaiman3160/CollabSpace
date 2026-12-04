<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * What everyone is told after asking for a link, whether the address has an account, a deactivated account or
     * none: the same words, so the form cannot be used to find out which addresses exist.
     */
    public const SENT = 'If that address belongs to a CollabSpace account, a reset link is on its way. Check your inbox and spam folder.';

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        // A deactivated account must not be able to let itself back in through the side door: no token is issued and
        // nothing is sent. It is told the same as everyone else, because a different answer would say the address has
        // an account. (NewPasswordController checks again when a link is used.)
        if ($this->isDeactivated($request->string('email')->value())) {
            return back()->with('status', self::SENT);
        }

        // Wrapped, because Password::sendResetLink() lets a transport failure through: a wrong SMTP password would
        // otherwise be a 500 page. This one answer does differ, and only while the mail settings are broken: claiming
        // a link was sent when it was not would waste the person's time, and it is reported for whoever runs the system.
        try {
            Password::sendResetLink($request->only('email'));
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'The reset link could not be sent. Please tell your administrator, and try again shortly.']);
        }

        // Sent, no such account, or a link asked for again within the minute (the broker's own throttle): all alike.
        return back()->with('status', self::SENT);
    }

    /**
     * Whether this address belongs to an account that has been switched off. Such an account is sent nothing, but
     * is answered with the same words as any other address (see SENT).
     */
    protected function isDeactivated(string $email): bool
    {
        $user = User::where('email', $email)->first();

        return $user !== null && ! $user->is_active;
    }
}
