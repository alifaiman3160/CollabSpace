<x-layouts.app title="Send sign-in emails — CollabSpace"
               heading="Send sign-in emails"
               :subtitle="$subject->code.' · '.$subject->name.' · students who have not signed in yet'"
               :back="route('admin.subjects.edit', $subject)" back-label="Edit subject">

    {{--
        The preview before any sign-in email goes out: who would get one, at which address, and the email itself.
        Everyone is ticked to begin with; untick anyone who should not get it yet. Nothing is sent until Send.

        Send posts the ticked students a few at a time (BATCH) and shows each result as it comes back, so nothing
        waits on a queue worker or cron. A student who could not be sent stays listed and can be sent again.
    --}}
    <div class="flex flex-col gap-[18px]"
         x-data="{
             students: {{ Js::from($rows) }},
             ticked: {{ Js::from($rows->pluck('id')) }},
             section: 'All',
             previewing: {{ Js::from($rows->first()['id']) }},
             get shown() { return this.students.filter(s => this.section === 'All' || s.section === this.section) },
             get shownTicked() { return this.shown.filter(s => this.ticked.includes(s.id)).length },
             get allShownTicked() { return this.shown.length > 0 && this.shownTicked === this.shown.length },
             toggleShown() {
                 const ids = this.shown.map(s => s.id)
                 const rest = this.ticked.filter(id => ! ids.includes(id))
                 this.ticked = this.allShownTicked ? rest : rest.concat(ids)
             },
             get p() { return this.students.find(s => s.id === this.previewing) || this.students[0] },
             get count() { return this.ticked.length },
             phase: 'pick',
             queue: [],
             inFlight: [],
             results: {},
             statusOf(id) {
                 if (this.inFlight.includes(id)) return 'sending'
                 return this.results[id] ?? (this.queue.includes(id) ? 'waiting' : '')
             },
             countOf(status) { return this.queue.filter(id => this.results[id] === status).length },
             get handled() { return this.queue.filter(id => this.results[id]).length },
             get percent() { return this.queue.length ? Math.round(this.handled / this.queue.length * 100) : 0 },
             start() {
                 const ids = this.students.filter(s => this.ticked.includes(s.id)).map(s => s.id)
                 if (ids.length) this.run(ids)
             },
             retry() { this.run(this.queue.filter(id => this.results[id] === 'failed')) },
             async run(ids) {
                 this.phase = 'sending'
                 this.queue = ids
                 ids.forEach(id => delete this.results[id])
                 const size = {{ \App\Http\Controllers\Admin\SignInEmailController::BATCH }}
                 for (let i = 0; i < ids.length; i += size) {
                     const chunk = ids.slice(i, i + size)
                     this.inFlight = chunk
                     try {
                         const response = await fetch({{ Js::from(route('admin.subjects.signin-emails', $subject)) }}, {
                             method: 'POST',
                             headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }} },
                             body: JSON.stringify({ students: chunk }),
                         })
                         if (! response.ok) throw new Error(response.status)
                         const data = await response.json()
                         data.results.forEach(r => this.results[r.id] = r.status)
                     } catch (e) {}
                     chunk.forEach(id => { if (! this.results[id]) this.results[id] = 'failed' })
                 }
                 this.inFlight = []
                 this.phase = 'done'
             },
         }"
         x-on:beforeunload.window="if (phase === 'sending') { $event.preventDefault(); $event.returnValue = '' }">

        <x-flash />

        <div class="flex items-start gap-3 rounded-card bg-warning-bg px-5 py-4 text-body text-warning-text" data-signin-warning>
            <x-icon name="alert" size="18" class="mt-0.5 shrink-0" />
            <p>
                Each ticked student gets a <span class="font-bold">new temporary password</span> at the address shown. A
                password sent to them earlier stops working.
                {{ $signedIn > 0 ? "Students who have already signed in are not listed: {$signedIn} in this subject." : 'Students who have already signed in are not listed.' }}
            </p>
        </div>

        <div class="flex flex-wrap items-start gap-[18px]">

            {{-- Who gets one --}}
            <section class="flex min-w-0 flex-[999_1_520px] flex-col gap-3.5 rounded-panel border border-surface-line bg-surface p-5 shadow-subtle"
                     aria-labelledby="recipients-heading">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex min-w-0 flex-col">
                        <h2 id="recipients-heading" class="text-h3 font-extrabold tracking-title">Recipients</h2>
                        <p class="text-meta text-ink-400">
                            <span x-text="shownTicked">{{ $rows->count() }}</span> of <span x-text="shown.length">{{ $rows->count() }}</span>
                            ticked · untick anyone who should not get it yet
                        </p>
                    </div>

                    @if ($sectionNames->count() > 1)
                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Section">
                            @foreach (collect(['All'])->merge($sectionNames) as $name)
                                <button type="button" x-on:click="section = {{ Js::from($name) }}"
                                        :aria-pressed="section === {{ Js::from($name) }}"
                                        :class="section === {{ Js::from($name) }} ? 'bg-ink text-white' : 'bg-surface-muted text-ink hover:bg-surface-hover'"
                                        class="btn-motion inline-flex min-h-10 items-center rounded-pill px-3.5 text-meta font-bold">
                                    {{ $name === 'All' ? 'All sections' : 'Section '.$name }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>

                <label class="flex w-fit cursor-pointer items-center gap-2.5 text-meta font-semibold text-ink-600" x-show="phase === 'pick'">
                    <input type="checkbox" :checked="allShownTicked" x-on:change="toggleShown()"
                           class="size-[18px] rounded border-surface-strong text-ink focus:ring-ink/20" data-tick-all>
                    Tick everyone shown
                </label>

                <div class="flex flex-col gap-2.5 rounded-card border border-surface-line bg-surface-soft px-4 py-3.5" x-show="phase !== 'pick'" x-cloak data-send-progress>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-meta">
                        <span class="font-bold text-ink" x-text="phase === 'sending' ? 'Sending… keep this page open' : 'Finished'"></span>
                        <span class="text-ink-400"><span x-text="handled"></span> of <span x-text="queue.length"></span> done</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-pill bg-surface-muted" role="progressbar" aria-label="Sending progress"
                         aria-valuemin="0" :aria-valuemax="queue.length" :aria-valuenow="handled">
                        <div class="h-full rounded-pill bg-ink transition-[width] duration-motion" :style="'width:' + percent + '%'"></div>
                    </div>
                    <p class="text-meta text-ink-600">
                        <span class="font-semibold text-success-text"><span x-text="countOf('sent')"></span> sent</span>
                        <span x-show="countOf('failed') > 0"> · <span class="font-semibold text-danger-text"><span x-text="countOf('failed')"></span> not sent</span></span>
                        <span x-show="countOf('skipped') > 0"> · <span x-text="countOf('skipped')"></span> skipped, already signed in</span>
                    </p>
                </div>

                <form id="signin-form" method="POST" action="{{ route('admin.subjects.signin-emails', $subject) }}" x-on:submit.prevent="start()">
                    @csrf
                    <x-data-table :headings="['', 'Name', 'Matric no.', 'Section', 'Email', 'Status', '']" min-width="860px">
                        @foreach ($rows as $row)
                            <tr x-show="section === 'All' || section === {{ Js::from($row['section']) }}"
                                :class="previewing === {{ $row['id'] }} && '!bg-periwinkle-soft'"
                                data-recipient="{{ $row['id'] }}">
                                <td class="w-10">
                                    <input type="checkbox" name="students[]" value="{{ $row['id'] }}" x-model.number="ticked" checked :disabled="phase !== 'pick'"
                                           aria-label="Send to {{ $row['name'] }}"
                                           class="size-[18px] rounded border-surface-strong text-ink focus:ring-ink/20">
                                </td>
                                <td class="font-semibold" :class="! ticked.includes({{ $row['id'] }}) && 'text-ink-300'">{{ $row['name'] }}</td>
                                <td class="whitespace-nowrap font-bold tabular-nums">{{ $row['matric'] }}</td>
                                <td>{{ $row['section'] }}</td>
                                <td>
                                    <span class="block whitespace-nowrap text-meta text-ink-600">{{ $row['email'] }}</span>
                                    @if ($row['university'])
                                        <x-badge tone="info" class="mt-1 !py-0.5">University address</x-badge>
                                    @else
                                        <span class="mt-1 inline-flex items-center rounded-pill bg-warning-bg px-2.5 py-0.5 text-label font-bold text-warning-text">Another address</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap text-meta" data-status>
                                    <template x-if="statusOf({{ $row['id'] }}) === 'sent'"><span class="inline-flex items-center gap-1 rounded-pill bg-success-bg px-2.5 py-1 font-bold text-success-text"><x-icon name="check" size="13" class="[stroke-width:2.5]" />Sent</span></template>
                                    <template x-if="statusOf({{ $row['id'] }}) === 'failed'"><span class="inline-flex items-center rounded-pill bg-danger-bg px-2.5 py-1 font-bold text-danger-text">Not sent</span></template>
                                    <template x-if="statusOf({{ $row['id'] }}) === 'skipped'"><span class="inline-flex items-center rounded-pill bg-surface-muted px-2.5 py-1 font-bold text-ink-600">Already signed in</span></template>
                                    <template x-if="statusOf({{ $row['id'] }}) === 'sending'"><span class="font-semibold text-ink-600">Sending…</span></template>
                                    <template x-if="statusOf({{ $row['id'] }}) === 'waiting'"><span class="text-ink-400">Waiting</span></template>
                                    <template x-if="statusOf({{ $row['id'] }}) === ''"><span class="text-ink-300">—</span></template>
                                </td>
                                <td class="text-right">
                                    <button type="button" x-on:click="previewing = {{ $row['id'] }}"
                                            :aria-pressed="previewing === {{ $row['id'] }}"
                                            :class="previewing === {{ $row['id'] }} ? 'bg-ink text-white' : 'bg-surface-muted text-ink hover:bg-surface-hover'"
                                            class="btn-motion inline-flex min-h-9 items-center rounded-pill px-3.5 text-meta font-bold"
                                            x-text="previewing === {{ $row['id'] }} ? 'Previewing' : 'Preview'">Preview</button>
                                </td>
                            </tr>
                        @endforeach
                    </x-data-table>
                </form>

                <div class="flex flex-wrap items-center justify-between gap-3" x-show="phase === 'pick'">
                    <p class="min-w-[240px] flex-1 text-meta text-ink-400" data-signin-foot>
                        <span x-show="count === 0" x-cloak>Nobody is ticked, so nothing will be sent.</span>
                        <span x-show="count > 0">
                            <span x-text="count">{{ $rows->count() }}</span> <span x-text="count === 1 ? 'student' : 'students'">students</span>
                            will get a new temporary password, sent straight away while this page stays open.
                            Unticked students can be sent later from the subject page.
                        </span>
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <x-button variant="secondary" :href="route('admin.subjects.edit', $subject)">Cancel</x-button>
                        <x-button type="submit" form="signin-form" icon="mail" x-bind:disabled="count === 0" data-send>
                            <span x-text="count === 0 ? 'Tick at least one student' : 'Send to ' + count + ' ' + (count === 1 ? 'student' : 'students')">Send to {{ $rows->count() }} {{ Str::plural('student', $rows->count()) }}</span>
                        </x-button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3" x-show="phase === 'done'" x-cloak data-send-done>
                    <p class="min-w-[240px] flex-1 text-meta text-ink-400">
                        <span x-show="countOf('failed') === 0">Done. Each student can sign in with the password in their email.</span>
                        <span x-show="countOf('failed') > 0">Some emails were not sent. Check the mail settings, then send them again: they still have not signed in.</span>
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <x-button variant="secondary" type="button" icon="mail" x-show="countOf('failed') > 0" x-on:click="retry()" data-retry>
                            <span x-text="'Send the ' + countOf('failed') + ' again'">Send again</span>
                        </x-button>
                        <x-button :href="route('admin.subjects.edit', $subject)" data-back-to-subject>Back to the subject</x-button>
                    </div>
                </div>
            </section>

            {{-- The email itself, as the chosen student would get it. Mirrors emails/account-created; the password is
                 made only when the email is sent, so it is hidden here. --}}
            <section class="flex min-w-0 flex-[1_1_360px] flex-col gap-3 rounded-panel border border-surface-line bg-surface p-5 shadow-subtle"
                     aria-labelledby="preview-heading" data-email-preview>
                <div class="flex flex-col">
                    <h2 id="preview-heading" class="text-h3 font-extrabold tracking-title">Email preview</h2>
                    <p class="text-meta text-ink-400">
                        What <span class="font-semibold text-ink-600" x-text="p.name">{{ $rows->first()['name'] }}</span> will receive.
                        The password is made when the email is sent, so it is hidden here.
                    </p>
                </div>

                <dl class="grid grid-cols-[64px_minmax(0,1fr)] gap-x-2.5 gap-y-1 text-meta">
                    <dt class="font-semibold text-ink-400">From</dt><dd>{{ config('app.name') }}</dd>
                    <dt class="font-semibold text-ink-400">To</dt><dd class="break-all font-bold" x-text="p.email">{{ $rows->first()['email'] }}</dd>
                    <dt class="font-semibold text-ink-400">Subject</dt><dd class="font-bold">Your {{ config('app.name') }} account is ready</dd>
                </dl>

                <div class="flex flex-col gap-3 rounded-card border border-surface-line bg-surface-soft p-4 text-body">
                    <p class="text-label font-extrabold uppercase tracking-eyebrow text-periwinkle-link">Your account is ready</p>
                    <p>Hello <span x-text="p.name">{{ $rows->first()['name'] }}</span>,</p>
                    <p class="text-ink-600">
                        {{ $sentBy ?: 'An administrator' }} has created a {{ config('app.name') }} account for you.
                        {{ config('app.name') }} is where your group coursework lives, with the shared task board, documents,
                        group chat, and the contribution record your lecturer sees.
                    </p>
                    <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3.5 gap-y-1.5 rounded-[14px] bg-surface px-3.5 py-3 text-meta">
                        <span class="text-ink-400">Email</span><span class="break-all font-bold" x-text="p.email">{{ $rows->first()['email'] }}</span>
                        <span class="text-ink-400">Temporary password</span><span class="font-bold tracking-[.15em]">••••••••••••</span>
                        <span class="text-ink-400">Role</span><span class="font-bold">Student</span>
                        <span class="text-ink-400">Matriculation number</span><span class="font-bold" x-text="p.matric">{{ $rows->first()['matric'] }}</span>
                    </div>
                    <span class="w-fit rounded-pill bg-ink px-4 py-2.5 text-meta font-bold text-white">Sign in to {{ config('app.name') }}</span>
                    <p class="text-meta text-ink-600">
                        The password above is temporary. The first time you sign in, {{ config('app.name') }} will ask you to
                        replace it before you can reach anything else.
                    </p>
                </div>
            </section>
        </div>
    </div>

</x-layouts.app>
