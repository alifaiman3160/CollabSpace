<x-layouts.app title="Review the class list — CollabSpace"
               heading="Review the class list"
               :subtitle="$held['filename'].' · read '.count($review['rows']).' '.Str::plural('student', count($review['rows'])).' in '.$labGroups.' lab '.Str::plural('group', $labGroups)"
               :back="route('admin.subjects.import', $subject)" back-label="Upload another list">

    @php
        $counts = $review['counts'];
        $rows = $review['rows'];
        $problems = $counts['problem'];
        $willEnrol = $counts['new'] + $counts['account'];

        $pills = [
            'new' => ['success', 'New account'],
            'account' => ['info', 'Has an account · enrol only'],
            'enrolled' => ['neutral', 'Already enrolled'],
            'problem' => ['danger', 'Problem'],
            'removed' => ['neutral', 'Removed'],
            'skipped' => ['neutral', 'Skipped · withdrawn'],
        ];

        // Borderless until pointed at or focused, so the table reads as a list and still edits in place.
        $cell = 'w-full rounded-[10px] border bg-transparent px-2.5 py-1.5 text-[15px] font-medium text-ink
                 hover:border-surface-line focus:border-periwinkle-deep focus:bg-surface focus:outline-none
                 disabled:cursor-not-allowed disabled:hover:border-transparent';
    @endphp

    <div class="flex flex-col gap-[18px]"
         x-data="{ onlyProblems: false, dirty: false, sure: {{ old('confirm_subject') ? 'true' : 'false' }} }">

        <x-flash />

        @if ($codeMismatch)
            <div class="flex items-start gap-3 rounded-card bg-danger-bg px-5 py-4 text-danger-text" data-code-mismatch>
                <x-icon name="alert" size="18" class="mt-0.5 shrink-0" />
                <div class="flex min-w-0 flex-col gap-1.5 text-body">
                    <p><span class="font-bold">This PDF is for {{ $held['subject_code'] }}, not {{ $subject->code }}.</span>
                        Check that you chose the right subject.</p>
                    <label class="flex cursor-pointer items-center gap-2 font-bold">
                        <input type="checkbox" name="confirm_subject" value="1" form="import-form" x-model="sure"
                               class="size-[18px] rounded border-danger-line text-ink focus:ring-ink/20">
                        I am sure, import into {{ $subject->code }} anyway
                    </label>
                    <x-input-error :messages="$errors->get('confirm_subject')" />
                </div>
            </div>
        @endif

        @if ($review['new_sections'] !== [])
            <div class="flex items-start gap-3 rounded-card bg-warning-bg px-5 py-4 text-body text-warning-text" data-new-sections>
                <x-icon name="alert" size="18" class="mt-0.5 shrink-0" />
                <p>
                    {{ Str::plural('Section', count($review['new_sections'])) }}
                    <span class="font-bold">{{ implode(', ', $review['new_sections']) }}</span>
                    {{ count($review['new_sections']) === 1 ? 'does' : 'do' }} not exist in {{ $subject->code }} yet.
                    {{ count($review['new_sections']) === 1 ? 'It' : 'They' }} will be created when you import.
                </p>
            </div>
        @endif

        <p class="text-meta text-ink-400" data-nothing-saved>
            Nothing has been saved. Anything read wrongly can be fixed here: the matric no., the name, the section and the
            email. Press Check again to see your changes checked, or import straight away: they are checked once more then.
        </p>

        <div class="flex flex-wrap items-center gap-2" aria-label="Summary">
            <x-badge tone="success">{{ $counts['new'] }} new {{ Str::plural('account', $counts['new']) }}</x-badge>
            <x-badge tone="info">{{ $counts['account'] }} already {{ $counts['account'] === 1 ? 'has' : 'have' }} an account</x-badge>
            @if ($counts['enrolled'] > 0)
                <x-badge>{{ $counts['enrolled'] }} already enrolled</x-badge>
            @endif
            <x-badge>{{ $counts['skipped'] }} skipped</x-badge>
            <x-badge tone="danger">{{ $problems }} {{ Str::plural('problem', $problems) }}</x-badge>
            @if ($counts['removed'] > 0)
                <x-badge>{{ $counts['removed'] }} removed</x-badge>
            @endif

            @if ($problems > 0)
                <label class="ml-auto flex items-center gap-2 text-meta font-semibold text-ink-600">
                    <input type="checkbox" x-model="onlyProblems"
                           class="size-4 rounded border-surface-strong text-ink focus:ring-ink/20">
                    Show only the problems
                </label>
            @endif
        </div>

        <form id="import-form" method="POST" action="{{ route('admin.subjects.import.update', [$subject, $token]) }}"
              x-on:input="dirty = true" x-on:change="dirty = true">
            @csrf

            <x-data-table :headings="['#', 'Matric no.', 'Name', 'Section', 'Email it will use', 'What happens', '']" min-width="1080px">
                @foreach ($rows as $key => $row)
                    @php
                        [$tone, $label] = $pills[$row['status']];
                        $locked = $row['status'] === 'skipped';
                        $isProblem = $row['status'] === 'problem';
                    @endphp
                    <tr x-data="{ removed: {{ $row['removed'] ? 'true' : 'false' }} }"
                        x-show="! onlyProblems || {{ $isProblem ? 'true' : 'false' }}"
                        :class="removed && 'opacity-40 [&_input]:line-through'"
                        @class(['bg-danger-bg/40' => $isProblem])
                        data-row="{{ $key }}" data-status="{{ $row['status'] }}">
                        <td class="num text-meta text-ink-400">{{ $loop->iteration }}</td>

                        <td class="w-[132px]">
                            @unless ($locked)
                                <input type="hidden" name="rows[{{ $key }}][removed]" :value="removed ? 1 : 0">
                            @endunless
                            <input name="rows[{{ $key }}][matric]" value="{{ $row['matric'] }}" aria-label="Matric no. in row {{ $loop->iteration }}"
                                   maxlength="20" autocomplete="off" spellcheck="false" @disabled($locked)
                                   class="{{ $cell }} font-bold uppercase tabular-nums {{ $isProblem ? 'border-danger bg-surface' : 'border-transparent' }}">
                        </td>

                        <td class="min-w-[260px]">
                            <input name="rows[{{ $key }}][name]" value="{{ $row['name'] }}" aria-label="Name in row {{ $loop->iteration }}"
                                   maxlength="255" autocomplete="off" @disabled($locked)
                                   class="{{ $cell }} border-transparent">
                        </td>

                        <td class="w-[96px]">
                            <input name="rows[{{ $key }}][section]" value="{{ $row['section'] }}" aria-label="Section in row {{ $loop->iteration }}"
                                   maxlength="{{ \App\Support\Sections\Enrolments::NAME_MAX }}" autocomplete="off" @disabled($locked)
                                   class="{{ $cell }} border-transparent uppercase">
                        </td>

                        <td class="min-w-[250px]">
                            @if ($locked)
                                <span class="text-meta text-ink-300">—</span>
                            @elseif ($row['account_id'] === null)
                                {{-- Filled in with the address that will be used, so it can simply be edited. A new
                                     account only: an existing one keeps its own address. --}}
                                <input name="rows[{{ $key }}][email]" type="text" inputmode="email" value="{{ $row['email'] ?? $row['email_typed'] }}"
                                       aria-label="Email in row {{ $loop->iteration }}"
                                       maxlength="255" autocomplete="off" spellcheck="false" placeholder="name@example.com"
                                       class="{{ $cell }} border-transparent text-[14px] text-ink-600" data-row-email>
                            @else
                                <span class="px-2.5 text-meta text-ink-400" title="This account keeps its own address">{{ $row['account_email'] }}</span>
                            @endif
                        </td>

                        <td class="min-w-[220px]">
                            <div class="flex flex-col items-start gap-1">
                                <span x-show="! removed"><x-badge :tone="$tone">{{ $label }}</x-badge></span>
                                <span x-show="removed" x-cloak><x-badge>Removed</x-badge></span>
                                @if ($row['account_name'] && in_array($row['status'], ['account', 'enrolled'], true) && $row['account_name'] !== $row['name'])
                                    <span class="text-label text-ink-400">Account: {{ $row['account_name'] }}</span>
                                @endif
                                @foreach ($row['problems'] as $problem)
                                    <span class="max-w-[300px] whitespace-normal text-label font-semibold text-danger-text" data-problems>{{ $problem }}</span>
                                @endforeach
                            </div>
                        </td>

                        <td class="text-right">
                            @unless ($locked)
                                <button type="button" x-on:click="removed = ! removed; dirty = true"
                                        class="btn-motion inline-flex min-h-9 min-w-[72px] items-center justify-center rounded-pill bg-surface-muted px-3.5 text-meta font-bold text-ink hover:bg-surface-hover"
                                        x-text="removed ? 'Undo' : 'Remove'" data-remove-row>{{ $row['removed'] ? 'Undo' : 'Remove' }}</button>
                            @endunless
                        </td>
                    </tr>
                @endforeach
            </x-data-table>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p class="min-w-[240px] flex-1 text-meta text-ink-400" data-import-status>
                    @if ($problems > 0)
                        <span x-show="! dirty">Fix the rows marked Problem, or remove them, then press Check again.</span>
                        <span x-show="dirty" x-cloak>Changes made. Press Check again to see them checked, or import.</span>
                    @elseif ($willEnrol === 0)
                        Nobody to import: every row is removed, skipped or already enrolled.
                    @else
                        Ready. {{ $counts['new'] }} {{ Str::plural('account', $counts['new']) }} will be created and
                        {{ $willEnrol }} {{ Str::plural('student', $willEnrol) }} enrolled. No email is sent.
                    @endif
                    @if ($codeMismatch)
                        <span x-show="! sure" class="block font-semibold text-danger-text">Tick “I am sure” above to continue.</span>
                    @endif
                </p>

                <div class="flex flex-wrap items-center gap-3">
                    <x-button variant="secondary" type="submit" form="discard-form" data-discard>Discard</x-button>
                    <x-button variant="secondary" type="submit" data-check-again>Check again</x-button>
                    <x-button type="submit" icon="check" data-confirm-import
                              formaction="{{ route('admin.subjects.import.confirm', [$subject, $token]) }}"
                              x-bind:disabled="{{ $problems > 0 ? '! dirty' : 'false' }} || {{ $codeMismatch ? '! sure' : 'false' }}">
                        Confirm and import
                    </x-button>
                </div>
            </div>
        </form>

        <form id="discard-form" method="POST" action="{{ route('admin.subjects.import.discard', [$subject, $token]) }}" class="hidden">
            @csrf
            @method('DELETE')
        </form>
    </div>

</x-layouts.app>
