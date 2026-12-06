{{--
    Shared fields for creating and editing an account.
    Expects $user (an existing User, or null when creating).
--}}
@php($user = $user ?? null)

{{-- Editing your own account: the role is shown but cannot be changed, the
     same way "Deactivate" is disabled on your own row. The controller refuses
     it as well — this only keeps the UI honest about what will be accepted. --}}
@php($lockRole = $user !== null && auth()->check() && $user->is(auth()->user()))

<div class="flex max-w-xl flex-col gap-5 rounded-panel border border-surface-line bg-surface p-6 shadow-subtle"
     x-data="{
         role: '{{ old('role', $user?->role ?? 'student') }}',
         matric: {{ Js::from((string) old('matric_no', $user?->matric_no)) }},
         emailChoice: {{ Js::from(old('email_choice', \App\Support\StudentEmail::choiceFor($user?->matric_no, $user?->role === 'student' ? $user->email : null))) }},
         domain: {{ Js::from(\App\Support\StudentEmail::domain()) }},
         get studentEmail() {
             const m = this.matric.trim().toUpperCase()
             return /^[A-Z]{2}[0-9]{5}$/.test(m) ? m.toLowerCase() + '@' + this.domain : ''
         },
     }">

    <div class="flex flex-col gap-2">
        <x-input-label for="name" value="Full name" />
        <x-text-input id="name" name="name" type="text" required autofocus
                      :value="old('name', $user?->name)"
                      placeholder="As it appears on the university record" />
        <x-input-error :messages="$errors->get('name')" />
    </div>

    {{-- Typed in for lecturers and administrators. A student's address is chosen further down, under the
         matriculation number it is normally made from (App\Support\StudentEmail). --}}
    <div class="flex flex-col gap-2" x-show="role !== 'student'" x-cloak data-email-field>
        <x-input-label for="email" value="Email address" />
        <x-text-input id="email" name="email" type="email"
                      x-bind:required="role !== 'student'" x-bind:disabled="role === 'student'"
                      :value="old('email', $user?->role === 'student' ? '' : $user?->email)"
                      placeholder="name@umpsa.edu.my" />
        @if (old('role', $user?->role ?? 'student') !== 'student')
            <x-input-error :messages="$errors->get('email')" />
        @endif
    </div>

    <div class="flex flex-col gap-2">
        <x-input-label value="Role" />

        @if ($lockRole)
            {{-- Carries the unchanged role through, so the rest of the form
                 still saves. --}}
            <input type="hidden" name="role" value="{{ $user->role }}">

            <div class="flex flex-wrap gap-2.5">
                @foreach (['student' => 'Student', 'lecturer' => 'Lecturer', 'admin' => 'Administrator'] as $value => $label)
                    <span @class([
                            'inline-flex h-11 items-center rounded-pill px-5 text-nav font-bold',
                            'bg-ink text-white' => $user->role === $value,
                            'bg-surface-muted text-ink-300' => $user->role !== $value,
                          ])
                          title="You cannot change your own role">
                        {{ $label }}
                    </span>
                @endforeach
            </div>

            <p class="text-meta text-ink-400">
                This is your own account. You cannot change your own role — another
                administrator can do it for you.
            </p>
        @else
            <div class="flex flex-wrap gap-2.5">
                @foreach (['student' => 'Student', 'lecturer' => 'Lecturer', 'admin' => 'Administrator'] as $value => $label)
                    <label class="cursor-pointer">
                        <input type="radio" name="role" value="{{ $value }}" x-model="role" class="peer sr-only">
                        <span class="inline-flex h-11 items-center rounded-pill bg-surface-muted px-5 text-nav font-bold
                                     text-ink-600 transition-colors peer-checked:bg-ink peer-checked:text-white
                                     hover:bg-surface-hover peer-checked:hover:bg-ink-hover">
                            {{ $label }}
                        </span>
                    </label>
                @endforeach
            </div>
        @endif

        <x-input-error :messages="$errors->get('role')" />
    </div>

    {{-- Only students carry a matriculation number. --}}
    <div class="flex flex-col gap-2" x-show="role === 'student'" x-cloak x-transition:enter="cs-t-enter" x-transition:enter-start="cs-t-from" x-transition:enter-end="cs-t-to" x-transition:leave="cs-t-leave" x-transition:leave-start="cs-t-to" x-transition:leave-end="cs-t-from">
        <x-input-label for="matric_no" value="Matriculation number" />
        <x-text-input id="matric_no" name="matric_no" type="text"
                      :value="old('matric_no', $user?->matric_no)"
                      x-model="matric"
                      placeholder="{{ \App\Support\StudentEmail::EXAMPLE }}"
                      class="uppercase" />
        <p class="text-meta leading-[1.5] text-ink-400">2 letters for the course, 2 digits for the year of intake, 3 digits for the number. For example {{ \App\Support\StudentEmail::EXAMPLE }}.</p>
        <x-input-error :messages="$errors->get('matric_no')" />
    </div>

    {{-- The student's address: the one made from the number above, unless the administrator gives another. --}}
    <fieldset class="flex flex-col gap-2" x-show="role === 'student'" x-cloak data-student-email>
        <legend class="mb-1 text-meta font-bold text-ink-700">Email address</legend>

        <label class="flex cursor-pointer items-start gap-3 rounded-[16px] border border-surface-line px-4 py-3 has-[:checked]:border-periwinkle-deep has-[:checked]:bg-periwinkle-soft">
            <input type="radio" name="email_choice" value="{{ \App\Support\StudentEmail::CHOICE_MATRIC }}" x-model="emailChoice"
                   x-bind:disabled="role !== 'student'"
                   class="mt-1 size-4 shrink-0 border-surface-strong text-ink focus:ring-ink/20">
            <span class="flex min-w-0 flex-col gap-0.5 text-[14px]">
                <span class="font-bold text-ink">University address</span>
                <span class="break-all font-semibold text-ink-600" x-show="studentEmail" x-text="studentEmail"></span>
                <span class="text-meta text-ink-400" x-show="! studentEmail">Type the matriculation number to see it.</span>
            </span>
        </label>

        <label class="flex cursor-pointer items-start gap-3 rounded-[16px] border border-surface-line px-4 py-3 has-[:checked]:border-periwinkle-deep has-[:checked]:bg-periwinkle-soft">
            <input type="radio" name="email_choice" value="{{ \App\Support\StudentEmail::CHOICE_OTHER }}" x-model="emailChoice"
                   x-bind:disabled="role !== 'student'"
                   class="mt-1 size-4 shrink-0 border-surface-strong text-ink focus:ring-ink/20" data-email-other>
            <span class="flex min-w-0 flex-1 flex-col gap-2 text-[14px]">
                <span class="font-bold text-ink">Another address</span>
                <x-text-input name="email" type="email" aria-label="The student's email address"
                              x-show="emailChoice === '{{ \App\Support\StudentEmail::CHOICE_OTHER }}'"
                              x-bind:required="role === 'student' && emailChoice === '{{ \App\Support\StudentEmail::CHOICE_OTHER }}'"
                              x-bind:disabled="role !== 'student' || emailChoice !== '{{ \App\Support\StudentEmail::CHOICE_OTHER }}'"
                              :value="old('email', $user?->role === 'student' ? $user->email : '')"
                              placeholder="name@example.com" data-student-email-input />
            </span>
        </label>

        <p class="text-meta text-ink-400">The sign-in details are sent to this address. Only an administrator can change it.</p>
        @if (old('role', $user?->role ?? 'student') === 'student')
            <x-input-error :messages="$errors->get('email')" />
        @endif
    </fieldset>

    {{-- Only students carry a CGPA. It is typed in here by hand: nothing in
         CollabSpace is connected to an academic system, so the figure is only
         as current as the last time somebody edited this account. It is shown
         to lecturers, for forming balanced groups, and to nobody else. --}}
    <div class="flex flex-col gap-2" x-show="role === 'student'" x-cloak x-transition:enter="cs-t-enter" x-transition:enter-start="cs-t-from" x-transition:enter-end="cs-t-to" x-transition:leave="cs-t-leave" x-transition:leave-start="cs-t-to" x-transition:leave-end="cs-t-from">
        <x-input-label for="cgpa" value="CGPA (optional)" />
        <x-text-input id="cgpa" name="cgpa" type="number" step="0.01" min="0" max="4" inputmode="decimal"
                      :value="old('cgpa', $user?->cgpa)"
                      placeholder="3.47"
                      class="max-w-[140px]" />
        <p class="text-meta leading-[1.5] text-ink-400">
            Entered by hand — CollabSpace does not read this from any academic system, so it is only
            as up to date as you keep it. Lecturers see it when forming balanced groups; students
            never do. Leave it blank if you do not have it.
        </p>
        <x-input-error :messages="$errors->get('cgpa')" />
    </div>

    {{-- Only students are enrolled. One row per subject: the subject (with its lecturer, so two lecturers' "BCS3323"
         can be told apart) and the section the student is in. Typing a section name that does not exist yet for
         that subject creates it. A group only ever holds students of one section. --}}
    @php($subjectChoices = $subjectChoices ?? collect())
    @php($sectionNames = $sectionNames ?? [])
    @php($enrolmentFormRows = collect(old('enrolments', $enrolmentRows ?? []))->map(fn ($row) => ['subject_id' => (string) ($row['subject_id'] ?? ''), 'section' => (string) ($row['section'] ?? '')])->values()->all())
    @php($enrolmentErrors = collect($errors->get('enrolments.*'))->flatten()->merge($errors->get('enrolments'))->unique()->all())
    <div class="flex flex-col gap-2" x-show="role === 'student'" x-cloak data-enrolments
         x-data="{ rows: {{ Js::from($enrolmentFormRows) }}, sections: {{ Js::from($sectionNames) }}, add() { this.rows.push({ subject_id: '', section: '' }) }, pick(row) { if (! (this.sections[row.subject_id] ?? []).includes(row.section)) { row.section = '' } } }"
         x-transition:enter="cs-t-enter" x-transition:enter-start="cs-t-from" x-transition:enter-end="cs-t-to" x-transition:leave="cs-t-leave" x-transition:leave-start="cs-t-to" x-transition:leave-end="cs-t-from">
        <x-input-label value="Subjects and sections" />
        <input type="hidden" name="enrolments_form" value="1">

        <p class="text-meta leading-[1.5] text-ink-400">
            Which subjects this student takes, and the section in each. Groups are formed
            within a section, and lecturers see the student only in the subjects listed here.
        </p>

        <div class="flex flex-col gap-2.5">
            <template x-for="(row, i) in rows" :key="i">
                <div class="flex flex-wrap items-center gap-2.5" data-enrolment-row>
                    <select x-bind:name="'enrolments[' + i + '][subject_id]'" x-model="row.subject_id" x-on:change="pick(row)"
                            aria-label="Subject"
                            class="h-[52px] min-w-0 flex-1 basis-60 rounded-[16px] border border-surface-line bg-surface px-[18px] text-[14px] font-medium text-ink focus:outline-none focus:ring-2 focus:ring-ink/10">
                        <option value="">Choose a subject…</option>
                        @foreach ($subjectChoices as $choice)
                            <option value="{{ $choice->id }}"
                                    x-bind:disabled="rows.some((other, j) => j !== i && other.subject_id === '{{ $choice->id }}')">{{ $choice->code }} - {{ $choice->name }} ({{ $choice->lecturer?->name ?? 'no lecturer' }})</option>
                        @endforeach
                    </select>

                    <select x-bind:name="'enrolments[' + i + '][section]'" x-model="row.section" aria-label="Section" data-section-select
                            class="h-[52px] w-44 rounded-[16px] border border-surface-line bg-surface px-[18px] text-[14px] font-medium text-ink focus:outline-none focus:ring-2 focus:ring-ink/10">
                        <option value="" x-text="! row.subject_id ? 'Choose a subject first' : ((sections[row.subject_id] ?? []).length ? 'Choose a section…' : 'No sections yet')"></option>
                        <template x-for="name in (sections[row.subject_id] ?? [])" :key="row.subject_id + name">
                            <option :value="name" x-text="'Section ' + name" :selected="row.section === name"></option>
                        </template>
                    </select>

                    <x-button type="button" variant="secondary" class="!px-4 !py-2 !text-meta"
                              x-on:click="rows.splice(i, 1)" x-bind:aria-label="'Remove subject row ' + (i + 1)">Remove</x-button>
                </div>
            </template>

            <p class="text-meta text-ink-300" x-show="rows.length === 0" data-enrolments-empty>Not enrolled in any subject yet.</p>
            <p class="text-meta text-ink-400" x-show="rows.length > 0" data-section-help><span class="font-bold text-ink-600">Section</span>: the class section the student registered for. <a href="{{ route('admin.subjects') }}" class="font-semibold text-periwinkle-link hover:underline" data-manage-sections>Manage sections in Subjects</a></p>
        </div>

        <div>
            <x-button type="button" variant="secondary" icon="plus" class="!px-4 !py-2 !text-meta" x-on:click="add()">Add subject</x-button>
        </div>

        @foreach ($enrolmentErrors as $message)
            <p class="text-meta font-semibold text-danger-text">{{ $message }}</p>
        @endforeach
    </div>
</div>
