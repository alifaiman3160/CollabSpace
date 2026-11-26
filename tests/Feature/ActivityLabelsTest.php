<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\Group;
use App\Models\Submission;
use App\Models\User;
use App\Support\ActivityLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsMarkingFixture;
use Tests\TestCase;

/** No raw snake_case activity key is ever printed to a user. */
class ActivityLabelsTest extends TestCase
{
    use BuildsMarkingFixture;
    use RefreshDatabase;

    public function test_every_type_in_the_contribution_config_has_a_sentence_and_an_icon(): void
    {
        foreach (array_keys(config('contribution.weights')) as $type) {
            $this->assertArrayHasKey($type, ActivityLabels::LABELS, "No sentence for the activity type {$type}.");
            $this->assertArrayHasKey($type, ActivityLabels::ICONS, "No icon for the activity type {$type}.");
            $this->assertStringNotContainsString('_', ActivityLabels::label($type));
        }
    }

    public function test_every_type_the_recorder_writes_is_labelled(): void
    {
        $source = file_get_contents(app_path('Support/ActivityRecorder.php')).file_get_contents(app_path('Support/GroupLeader/GroupLeader.php')).file_get_contents(app_path('Support/Submissions/Submissions.php'));

        preg_match_all("/'((?:task|document|message|file|leader|submission)_[a-z_]+)'/", $source, $found);

        foreach (array_unique($found[1]) as $type) {
            if (in_array($type, ['task_id', 'document_id', 'message_id', 'file_id', 'document_edits', 'leader_id'], true)) {
                continue;
            }

            $this->assertArrayHasKey($type, ActivityLabels::LABELS, "The code records {$type} but it has no sentence.");
        }
    }

    public function test_an_unknown_type_is_humanised_and_gets_a_default_icon(): void
    {
        $this->assertSame('rubric approved', ActivityLabels::label('rubric_approved'));
        $this->assertSame('circle', ActivityLabels::icon('rubric_approved'));
        $this->assertSame('thing happened', ActivityLabels::label('Thing-Happened'));
    }

    public function test_details_are_added_to_leader_and_submission_sentences(): void
    {
        $this->buildMarkingFixture(false);
        $new = $this->students['s2'];

        $leader = new ActivityLog(['activity_type' => 'leader_changed', 'reference_id' => $new->id]);
        $this->assertSame('changed the group leader to '.$new->name, ActivityLabels::describe($leader));

        $submission = Submission::create([
            'group_id' => $this->group->id, 'assessment_id' => $this->assessment->id, 'submitted_by' => $this->students['s1']->id,
            'submitted_at' => now(), 'is_late' => false, 'pdf_path' => 'x.pdf', 'pdf_size' => 1, 'page_count' => 1,
        ]);

        foreach (['submission_submitted' => 'submitted the report', 'submission_resubmitted' => 'submitted the report again', 'submission_withdrawn' => 'withdrew the submission'] as $type => $sentence) {
            $entry = new ActivityLog(['activity_type' => $type, 'reference_id' => $submission->id]);
            $this->assertSame($sentence.' for '.$this->assessment->title, ActivityLabels::describe($entry));
        }

        $this->assertSame('withdrew the submission', ActivityLabels::describe(new ActivityLog(['activity_type' => 'submission_withdrawn', 'reference_id' => 999999])));
    }

    public function test_the_lecturer_dashboard_and_the_student_workspace_print_sentences_not_keys(): void
    {
        $this->buildMarkingFixture(false);
        $member = $this->students['s1'];
        $this->group->update(['leader_id' => $member->id]);
        $member->update(['must_change_password' => false]);

        foreach (['submission_submitted', 'leader_changed', 'rubric_approved'] as $type) {
            $entry = new ActivityLog(['user_id' => $member->id, 'group_id' => $this->group->id, 'activity_type' => $type, 'reference_id' => null, 'weight' => 0]);
            $entry->created_at = now()->addMinutes(5); // newer than the fixture's own activity, so it is on the first screen
            $entry->save();
        }

        $dashboard = $this->actingAs($this->lecturer)->get(route('lecturer.dashboard'))->assertOk();
        $workspace = $this->actingAs($member)->get(route('student.workspace.show', $this->group))->assertOk();

        foreach ([$dashboard, $workspace] as $page) {
            $page->assertSee('submitted the report')->assertSee('changed the group leader')->assertSee('rubric approved');

            foreach (['submission_submitted', 'leader_changed', 'rubric_approved'] as $key) {
                $page->assertDontSee($key);
            }
        }
    }
}
