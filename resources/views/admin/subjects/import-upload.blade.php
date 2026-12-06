<x-layouts.app title="Import students — CollabSpace"
               heading="Import students"
               :subtitle="$subject->code.' — '.$subject->name"
               :back="route('admin.subjects.edit', $subject)" back-label="Edit subject">

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-[18px]">

        <x-flash />

        <form method="POST" action="{{ route('admin.subjects.import.store', $subject) }}"
              enctype="multipart/form-data"
              class="flex flex-col gap-6 rounded-panel border border-surface-line bg-surface p-6 shadow-subtle"
              data-classlist-upload>
            @csrf

            <div class="flex flex-col gap-1">
                <h2 class="text-h3 font-bold tracking-title">Upload the class list</h2>
                <p class="text-body leading-[1.55] text-ink-400">
                    The PDF the university system prints for {{ $subject->code }}, with a table for each lab group.
                    Nothing is saved from this screen: you will check every student first, and you can correct a
                    matriculation number, a name or a section there.
                </p>
            </div>

            <div class="flex flex-col gap-2">
                <x-input-label for="file" value="Class list (PDF)" />
                <input id="file" name="file" type="file" accept=".pdf,application/pdf" required
                       class="block w-full rounded-[16px] border border-surface-line bg-surface p-3 text-meta text-ink-600
                              file:mr-4 file:rounded-pill file:border-0 file:bg-surface-muted file:px-4 file:py-2
                              file:text-meta file:font-bold file:text-ink hover:file:bg-surface-hover">
                <x-input-error :messages="$errors->get('file')" />
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <x-button type="submit">Read the list</x-button>
                <x-button variant="secondary" :href="route('admin.subjects.edit', $subject)">Cancel</x-button>
            </div>
        </form>

        <div class="flex items-start gap-3 rounded-card border border-surface-line bg-surface-soft px-5 py-4">
            <x-icon name="shield" size="17" class="mt-0.5 shrink-0 text-ink-300" />
            <p class="text-meta leading-[1.55] text-ink-400">
                <span class="font-bold text-ink-600">What is taken from the list.</span>
                Only the matriculation number, the name and the lab group. The advisor, the email address and the phone
                number on the list are never read or stored. A new student's email is made from their matriculation
                number, at {{ \App\Support\StudentEmail::domain() }}, unless you give another address for them on the
                review screen. Students with a withdraw date are left out. The
                file itself is not kept. No email is sent by the import.
            </p>
        </div>
    </div>

</x-layouts.app>
