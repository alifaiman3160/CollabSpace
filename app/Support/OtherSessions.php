<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends a user's other sign-ins after their password changes: their own change, an administrator's reset, or a reset
 * from the emailed link.
 *
 * Two locks, because each covers what the other cannot:
 *
 *   1. AuthenticateSession (bootstrap/app.php, and a Livewire persistent middleware in AppServiceProvider) keeps a hash
 *      of the password in every session and signs the session out on its next request, page or Livewire, once the
 *      password no longer matches. It works whatever the session driver is. It cannot catch a session that was opened
 *      before it was deployed and has not been used since, because that session holds no hash yet: the first request
 *      would simply store the new one.
 *   2. So this also deletes the user's rows from the sessions table, when sessions live there (SESSION_DRIVER=database,
 *      as on the server), keeping only the session making this request if it is the user's own. And it replaces the
 *      remember_token, so no "Remember me" cookie issued before the change can sign anyone back in.
 *
 * The session that made the change stays signed in: AuthenticateSession stores the new hash in it as the request ends.
 */
class OtherSessions
{
    /** @return int how many stored sessions were removed */
    public static function end(User $user): int
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        if (config('session.driver') !== 'database') {
            return 0;
        }

        $request = request();
        $keep = $request->hasSession() && $request->user()?->is($user) ? $request->session()->getId() : null;

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($keep !== null, fn ($query) => $query->where('id', '!=', $keep))
            ->delete();
    }
}
