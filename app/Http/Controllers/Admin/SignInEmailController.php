<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Enrolment;
use App\Models\Subject;
use App\Support\Sections\Enrolments;
use App\Support\SignInMail;
use App\Support\StudentEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Sends the sign-in details to the students of a subject who have not signed in yet, when the administrator asks.
 * Never as part of an import: that is a separate, deliberate step.
 *
 * The administrator first sees who would get one, at which address, and the email itself, and ticks who to send to
 * (everyone by default). Only students of this subject who still have not signed in can be sent to, whatever is
 * posted.
 *
 * The emails go out while the administrator watches, BATCH at a time (see store()): no queue worker, no cron entry.
 */
class SignInEmailController extends Controller
{
    /** Students sent to in one request from the preview screen: a few seconds of mail server, well inside any time limit. */
    public const BATCH = 5;

    /** Active students enrolled in the subject who have not set their own password yet. */
    public static function waiting(Subject $subject): Builder
    {
        return Enrolments::students($subject)->where('must_change_password', true);
    }

    /** The preview: who would be emailed, at which address, and what the email says. Nothing is sent from here. */
    public function create(Subject $subject): View|RedirectResponse
    {
        $students = self::waiting($subject)->orderBy('name')->get(['id', 'name', 'email', 'matric_no']);

        if ($students->isEmpty()) {
            return redirect()->route('admin.subjects.edit', $subject)
                ->withErrors(['status' => "Every student in {$subject->code} has already signed in. There is nobody to send to."]);
        }

        $sections = Enrolment::query()
            ->where('subject_id', $subject->getKey())
            ->whereIn('user_id', $students->pluck('id'))
            ->with('section:id,name')
            ->get()
            ->mapWithKeys(fn ($e) => [$e->user_id => (string) $e->section?->name]);

        $rows = $students->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'matric' => (string) $s->matric_no,
            'email' => $s->email,
            'section' => $sections[$s->id] ?? '',
            'university' => StudentEmail::choiceFor($s->matric_no, $s->email) === StudentEmail::CHOICE_MATRIC,
        ])->values();

        return view('admin.subjects.signin-emails', [
            'subject' => $subject,
            'rows' => $rows,
            'sectionNames' => $rows->pluck('section')->filter()->unique()->sort(SORT_NATURAL)->values(),
            'signedIn' => Enrolments::students($subject)->count() - $rows->count(),
            'sentBy' => auth()->user()?->name,
        ]);
    }

    /**
     * Sends to the ticked students, now. The preview screen posts BATCH students at a time and shows each result as
     * it comes back (JSON), so a class of any size goes out without a queue worker, and no request runs long enough
     * to time out. Without JavaScript the form posts everyone at once and the result comes back as a message.
     *
     * Only students of this subject who still have not signed in are sent to, whatever is posted; anyone else comes
     * back "skipped". A refused email comes back "failed" and can be sent again.
     */
    public function store(Request $request, Subject $subject): JsonResponse|RedirectResponse
    {
        $picked = collect((array) $request->input('students', []))
            ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($request->expectsJson() && $picked->count() > self::BATCH) {
            return response()->json(['message' => 'Send at most '.self::BATCH.' students at a time.'], 422);
        }

        $waiting = self::waiting($subject)->whereIn('users.id', $picked)->get()->keyBy('id');
        $sentBy = $request->user()?->name;
        $results = [];

        foreach ($picked as $id) {
            $student = $waiting->get($id);

            if ($student === null || ! SignInMail::canSend($student)) {
                $results[] = ['id' => $id, 'status' => 'skipped'];

                continue;
            }

            try {
                SignInMail::send($student, $sentBy);
                $results[] = ['id' => $id, 'status' => 'sent'];
            } catch (Throwable $e) {
                report($e);
                $results[] = ['id' => $id, 'status' => 'failed'];
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['results' => $results]);
        }

        $counts = collect($results)->countBy('status');
        $sent = (int) ($counts['sent'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);

        if ($sent === 0 && $failed === 0) {
            return back()->withErrors(['status' => 'Tick at least one student who has not signed in yet. Nothing was sent.']);
        }

        $message = "Sign-in details sent to {$sent} ".Str::plural('student', $sent)." of {$subject->code}.";

        return redirect()->route('admin.subjects.edit', $subject)->with('status', $failed > 0
            ? $message." {$failed} could not be sent: check the mail settings, then send them again."
            : $message);
    }
}
