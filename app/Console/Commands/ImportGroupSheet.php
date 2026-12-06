<?php

namespace App\Console\Commands;

use App\Models\Group;
use App\Models\Section;
use App\Models\Subject;
use App\Support\Formation\FormationException;
use App\Support\Formation\GroupFormation;
use App\Support\Formation\GroupSheetReader;
use App\Support\Formation\ImportBuilder;
use App\Support\Formation\ImportReview;
use Illuminate\Console\Command;

/**
 * Creates a subject's groups from an Excel group list on the lecturer's behalf, when the lecturer asks the
 * administrator to: the same reading, matching and checks as the lecturer's own Import screen (GroupSheetReader,
 * ImportBuilder, ImportReview), shown in the terminal first.
 *
 * All or nothing: if any group in any section has a problem (a matric number with no account, a student of another
 * section or already in a group, two leaders), nothing is created and the problems are listed. Nothing is created
 * until "yes" is typed (or --force is given). Students get the usual in-app notification; no email is sent.
 *
 *     php artisan groups:import-sheet "/path/MP Group-Section 03.xlsx" DRC1123
 *     php artisan groups:import-sheet "/path/list.xlsx" DRC1123 --section=03A
 */
class ImportGroupSheet extends Command
{
    protected $signature = 'groups:import-sheet
        {file : The .xlsx group list}
        {subject : The subject code, for example DRC1123}
        {--section=* : Only these sections (default: every section of the subject)}
        {--force : Create the groups without asking}';

    protected $description = 'Create a subject\'s groups from an Excel group list, for its lecturer (checks first, asks before creating)';

    public function handle(GroupSheetReader $reader, ImportBuilder $builder, ImportReview $review, GroupFormation $formation): int
    {
        // Nothing here sends mail; this makes sure of it.
        config(['mail.default' => 'array']);

        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->error("No file at {$path}");

            return self::FAILURE;
        }

        $subject = Subject::with('lecturer')->firstWhere('code', mb_strtoupper((string) $this->argument('subject')));

        if ($subject === null || $subject->lecturer === null) {
            $this->error('No subject with that code, or it has no lecturer.');

            return self::FAILURE;
        }

        try {
            $read = $reader->read($path);
        } catch (FormationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $wanted = collect((array) $this->option('section'))->map(fn ($s) => mb_strtoupper(trim((string) $s)))->filter();
        $sections = Section::where('subject_id', $subject->id)->get()
            ->when($wanted->isNotEmpty(), fn ($all) => $all->filter(fn ($s) => $wanted->contains(mb_strtoupper($s->name))))
            ->sortBy('name', SORT_NATURAL)->values();

        if ($sections->isEmpty()) {
            $this->error('No such section in '.$subject->code.'.');

            return self::FAILURE;
        }

        $this->info("{$subject->code} {$subject->name}, lecturer {$subject->lecturer->name}. Read from: ".implode(', ', $read['sheets']));

        $batches = [];
        $problems = 0;
        $groupCount = 0;
        $studentCount = 0;
        $filename = basename($path);

        foreach ($sections as $section) {
            $forSection = $reader->forSection($read, $section);
            $draft = $builder->build($forSection['rows'], GroupSheetReader::ROLES, ImportBuilder::LAYOUT_STUDENT_ROWS);
            $result = $review->evaluate($draft, [], $subject, $section);

            $inSection = collect($result['groups'])->filter(fn ($g) => collect($g['members'])->contains(fn ($p) => $p['state'] === 'ok'));

            if ($inSection->isEmpty()) {
                $this->line("\nSection {$section->name}: no group in the file for this section.");

                continue;
            }

            $this->line("\nSection {$section->name}");
            $rows = [];

            foreach ($result['groups'] as $group) {
                foreach ($group['members'] as $i => $p) {
                    $isLeader = $p['user'] !== null && $p['user']->id === $group['leader_preview_id'];
                    $rows[] = [
                        $i === 0 ? $group['name'] : '',
                        $p['cells'][0] ?? $p['raw'],
                        $p['user']?->name ?? '—',
                        $isLeader ? (empty($p['leader']) ? 'leader (highest CGPA)' : 'leader') : '',
                        $p['state'] === 'ok' ? 'ok' : ($p['reason'] ?? $p['state']),
                    ];
                }

                if (! $group['clean']) {
                    $problems++;
                    $this->warn("  {$group['name']}: ".$this->describe($group['problems']));
                }
            }

            $this->table(['Group', 'Matric', 'Account', 'Leader', 'Check'], $rows);

            foreach ($forSection['notes'] as $note) {
                $this->line("  {$note}");
            }

            if ($result['unplaced']->isNotEmpty()) {
                $this->line('  Still without a group in '.$section->name.': '.$result['unplaced']->count().' '.str('student')->plural($result['unplaced']->count()).'.');
            }

            $batches[] = [$section, $review->plans($result, $filename, false)];
            $groupCount += $result['counts']['clean'];
            $studentCount += $result['counts']['students'];
        }

        if ($problems > 0) {
            $this->error("\n{$problems} ".str('group')->plural($problems).' with a problem. Nothing was created. Fix the file, or the accounts, and run this again.');

            return self::FAILURE;
        }

        if ($groupCount === 0) {
            $this->error("\nNo group to create.");

            return self::FAILURE;
        }

        $question = "Create {$groupCount} ".str('group')->plural($groupCount)." with {$studentCount} students in {$subject->code}, as {$subject->lecturer->name}?";

        if (! $this->option('force') && ! $this->confirm($question)) {
            $this->line('Nothing was created.');

            return self::SUCCESS;
        }

        $created = 0;

        foreach ($batches as [$section, $plans]) {
            try {
                $created += count($formation->create($subject, $subject->lecturer, Group::FORMED_IMPORTED, $plans, $section));
            } catch (FormationException $e) {
                $this->error("Section {$section->name}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        $this->info("Created {$created} ".str('group')->plural($created).'. The students were notified in CollabSpace; no email was sent.');

        return self::SUCCESS;
    }

    protected function describe(array $p): string
    {
        return collect([
            $p['multi_leader'] ? 'more than one leader highlighted' : null,
            $p['not_found'] ? 'a matric number with no account' : null,
            $p['ineligible'] ? 'a student who cannot join (see Check)' : null,
            $p['multi'] ? 'a student listed in two groups' : null,
            $p['over_size'] ? 'more members than the group size allows' : null,
            $p['name'],
            $p['empty'] ? 'no members' : null,
        ])->filter()->implode('; ');
    }
}
