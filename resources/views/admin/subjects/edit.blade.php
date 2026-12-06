<x-layouts.app title="Edit subject — CollabSpace"
               :heading="$subject->name"
               :back="route('admin.subjects')" back-label="Subjects">

    <x-slot:meta>
        <x-subject-chip :subject="$subject" />
        @foreach ($subject->sections as $section)
            <x-section-chip :section="$section" :code="$subject->code" />
        @endforeach
    </x-slot:meta>

    {{-- The same form as the buttons at its end: nothing to scroll to. --}}
    <x-slot:actions>
        <x-button type="submit" form="subject-form" data-save-header>Save changes</x-button>
        <x-button variant="secondary" :href="route('admin.subjects.import', $subject)" icon="users" data-import-students>Import students</x-button>
        <x-button variant="secondary" :href="route('admin.subjects')">Cancel</x-button>
    </x-slot:actions>

    <div class="flex flex-col gap-[18px]">

        <x-flash />

        {{-- Sign-in emails: never sent by an import, only from here, after the preview screen. --}}
        <section class="flex flex-wrap items-center gap-4 rounded-panel border border-surface-line bg-surface p-5 shadow-subtle"
                 aria-label="Sign-in emails" data-signin-emails>
            <span class="flex size-11 shrink-0 items-center justify-center rounded-[14px] bg-surface-muted text-ink-600">
                <x-icon name="mail" size="20" />
            </span>
            <div class="flex min-w-[220px] flex-1 flex-col gap-1">
                <h2 class="text-nav font-bold">Sign-in emails for students who have not signed in</h2>
                <p class="text-meta leading-[1.5] text-ink-400">
                    For students who have never signed in to CollabSpace, such as a class you have just imported. Each one
                    gets an email with their sign-in address and a temporary password, which they change the first time
                    they sign in. Students who have already signed in are never emailed.
                </p>
                <p class="text-meta font-semibold text-ink-600" data-signin-count>
                    @if ((int) $subject->enrolments_count === 0)
                        No students are enrolled in {{ $subject->code }} yet. Import the class list first.
                    @elseif ($waitingForSignIn > 0)
                        {{ $waitingForSignIn }} of {{ $subject->enrolments_count }} enrolled {{ Str::plural('student', (int) $subject->enrolments_count) }} {{ $waitingForSignIn === 1 ? 'has' : 'have' }} not signed in yet.
                        You see who gets one, and the email itself, before anything is sent.
                    @else
                        Every student enrolled in {{ $subject->code }} has signed in. There is nobody to send to.
                    @endif
                </p>
            </div>
            @if ($waitingForSignIn > 0)
                <x-button variant="secondary" icon="mail" data-send-signin
                          :href="route('admin.subjects.signin-emails.preview', $subject)">
                    Send sign-in emails
                </x-button>
            @endif
        </section>

        <form id="subject-form" method="POST" action="{{ route('admin.subjects.update', $subject) }}" class="flex flex-col gap-[18px]">
            @csrf
            @method('PUT')

            @include('admin.subjects._form')

            <div class="flex flex-wrap items-center gap-3">
                <x-button type="submit">Save changes</x-button>
                <x-button variant="secondary" :href="route('admin.subjects')">Cancel</x-button>
            </div>
        </form>
    </div>

</x-layouts.app>
