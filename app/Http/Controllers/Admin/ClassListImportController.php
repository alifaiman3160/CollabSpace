<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\User;
use App\Support\ClassList\ClassListException;
use App\Support\ClassList\ClassListPdfReader;
use App\Support\ClassList\ClassListReview;
use App\Support\Formation\FormationSession;
use App\Support\Sections\EnrolmentException;
use App\Support\Sections\Enrolments;
use App\Support\StudentEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Bringing a whole class into a subject from the class list PDF the university prints.
 *
 *   upload   the PDF is read once and thrown away; only the rows are kept, in the session
 *   review   every row with what confirming would do to it; matric, name and section can be corrected and rows left out
 *   confirm  the one action that writes: accounts for new students, enrolments, and any missing section
 *
 * No email is sent from here. New accounts get a password nobody knows; the administrator sends the sign-in details
 * on purpose, as a separate step (SignInEmailController).
 */
class ClassListImportController extends Controller
{
    protected const KIND = 'classlist';

    public function __construct(
        protected ClassListPdfReader $reader,
        protected ClassListReview $review,
        protected FormationSession $held,
    ) {}

    public function create(Subject $subject): View
    {
        return view('admin.subjects.import-upload', ['subject' => $subject]);
    }

    public function store(Request $request, Subject $subject): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'extensions:pdf', 'mimetypes:application/pdf', 'max:5120'],
        ], [
            'file.required' => 'Choose the class list PDF.',
            'file.extensions' => 'That is not a PDF. Upload the class list exactly as you downloaded it.',
            'file.mimetypes' => 'That is not a PDF. Upload the class list exactly as you downloaded it.',
            'file.max' => 'That file is over 5 MB, which is far more than a class list.',
        ]);

        try {
            $read = $this->reader->read($validated['file']->getRealPath());
        } catch (ClassListException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        if (count($read['rows']) > ClassListReview::MAX_ROWS) {
            return back()->withErrors(['file' => 'This list has more than '.ClassListReview::MAX_ROWS.' students. Upload one class at a time.']);
        }

        $rows = [];
        foreach ($read['rows'] as $i => $row) {
            $rows['r'.$i] = [
                'matric' => $row['matric'],
                'name' => $row['name'],
                'section' => $row['section'] ?? '',
                // Blank: the address made from the matriculation number. The PDF's own email column is never used.
                'email' => '',
                'withdrawn' => $row['withdrawn'],
                'removed' => false,
            ];
        }

        $token = $this->held->put(self::KIND, $subject->getKey(), [
            'filename' => $this->safeName($validated['file']->getClientOriginalName()),
            'subject_code' => $read['subject_code'],
            'rows' => $rows,
        ]);

        return redirect()->route('admin.subjects.import.review', [$subject, $token]);
    }

    public function review(Subject $subject, string $token): View|RedirectResponse
    {
        $held = $this->held->get(self::KIND, $token, $subject->getKey());

        if ($held === null) {
            return $this->expired($subject);
        }

        return view('admin.subjects.import-review', [
            'subject' => $subject,
            'token' => $token,
            'held' => $held,
            'review' => $this->review->build($subject, $held['rows']),
            'codeMismatch' => $this->codeMismatch($subject, $held['subject_code']),
            // How many lab groups the list has, for the heading.
            'labGroups' => count(array_unique(array_filter(array_map(
                fn ($row) => mb_strtoupper(trim($row['section'])), $held['rows'],
            )))),
        ]);
    }

    /** Keeps the corrections and shows the review again. Nothing is written. */
    public function update(Request $request, Subject $subject, string $token): RedirectResponse
    {
        $held = $this->held->get(self::KIND, $token, $subject->getKey());

        if ($held === null) {
            return $this->expired($subject);
        }

        $this->keepEdits($request, $token, $held);

        return redirect()->route('admin.subjects.import.review', [$subject, $token])
            ->with('status', 'Your changes are kept. Nothing has been saved yet.');
    }

    public function confirm(Request $request, Subject $subject, string $token): RedirectResponse
    {
        $held = $this->held->get(self::KIND, $token, $subject->getKey());

        if ($held === null) {
            return $this->expired($subject);
        }

        $held = $this->keepEdits($request, $token, $held);
        $back = redirect()->route('admin.subjects.import.review', [$subject, $token]);

        if ($this->codeMismatch($subject, $held['subject_code']) && ! $request->boolean('confirm_subject')) {
            return $back->withErrors(['confirm_subject' => 'This list is for '.$held['subject_code'].'. Tick the box if it really belongs to '.$subject->code.'.']);
        }

        $review = $this->review->build($subject, $held['rows']);

        if (! $review['can_confirm']) {
            return $back->withErrors(['status' => $review['counts']['problem'] > 0
                ? 'Fix the rows marked in red, or remove them, before importing.'
                : 'There is nobody to import: every row is removed, skipped or already enrolled.']);
        }

        try {
            DB::transaction(function () use ($subject, $review) {
                foreach ($review['rows'] as $row) {
                    if ($row['status'] === 'new') {
                        $student = User::create([
                            'name' => $row['name'],
                            'email' => $row['email'],
                            'matric_no' => $row['matric'],
                            'role' => 'student',
                            // Nobody knows this password: the sign-in details are sent separately, on purpose.
                            'password' => Str::random(64),
                            'must_change_password' => true,
                            'is_active' => true,
                        ]);
                    } elseif ($row['status'] === 'account') {
                        $student = User::findOrFail($row['account_id']);
                    } else {
                        continue;
                    }

                    Enrolments::add($student, $subject, $row['section']);
                }
            });
        } catch (EnrolmentException $e) {
            // Nothing was written.
            return $back->withErrors(['status' => $e->getMessage()]);
        }

        $this->held->forget(self::KIND, $token);

        $counts = $review['counts'];
        $parts = [];
        if ($counts['new'] > 0) {
            $parts[] = $counts['new'].' new '.Str::plural('account', $counts['new']);
        }
        if ($counts['account'] > 0) {
            $parts[] = $counts['account'].' existing '.Str::plural('account', $counts['account']).' enrolled';
        }
        if ($review['new_sections'] !== []) {
            $parts[] = Str::plural('section', count($review['new_sections'])).' '.implode(', ', $review['new_sections']).' added';
        }

        return redirect()->route('admin.subjects.edit', $subject)
            ->with('status', "Imported into {$subject->code}: ".implode(', ', $parts).'. No email has been sent: send the sign-in details from this page when you are ready.');
    }

    public function discard(Subject $subject, string $token): RedirectResponse
    {
        $this->held->forget(self::KIND, $token);

        return redirect()->route('admin.subjects.edit', $subject)
            ->with('status', 'The import was discarded. Nothing was saved.');
    }

    /**
     * Applies the posted corrections to the held rows and keeps them. Only rows that came from the PDF can be
     * changed; whether a row was withdrawn always comes from the PDF.
     *
     * @param  array<string, mixed>  $held
     * @return array<string, mixed>
     */
    protected function keepEdits(Request $request, string $token, array $held): array
    {
        $posted = $request->input('rows');

        if (is_array($posted)) {
            foreach ($held['rows'] as $key => $row) {
                $edit = $posted[$key] ?? null;

                if (! is_array($edit) || $row['withdrawn']) {
                    continue;
                }

                $before = $row['matric'];

                foreach (['matric', 'name', 'section', 'email'] as $field) {
                    if (array_key_exists($field, $edit) && is_scalar($edit[$field])) {
                        $row[$field] = mb_substr((string) $edit[$field], 0, 300);
                    }
                }

                // The email box is shown filled in with the university address. Sent back unchanged (for the number
                // as it was, or as it is now), it is not another address: it stays tied to the number, so correcting
                // the number corrects the address too.
                $typed = strtolower(trim($row['email']));
                foreach ([$before, $row['matric']] as $matric) {
                    if ($typed !== '' && StudentEmail::isValid($matric) && $typed === StudentEmail::for($matric)) {
                        $row['email'] = '';
                    }
                }

                $row['removed'] = filter_var($edit['removed'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $held['rows'][$key] = $row;
            }
        }

        $payload = array_diff_key($held, array_flip(['_subject_id', '_lecturer_id']));
        $this->held->replace(self::KIND, $token, $payload);

        return $held;
    }

    protected function codeMismatch(Subject $subject, ?string $code): bool
    {
        $tidy = fn (?string $c) => strtoupper((string) preg_replace('/\s+/', '', (string) $c));

        return $code !== null && $tidy($code) !== $tidy($subject->code);
    }

    protected function expired(Subject $subject): RedirectResponse
    {
        return redirect()->route('admin.subjects.import', $subject)
            ->withErrors(['file' => 'That import is no longer open. Upload the class list again.']);
    }

    protected function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '', $name) ?? '';

        return mb_substr($name, 0, 100) ?: 'class-list.pdf';
    }
}
