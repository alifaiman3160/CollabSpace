<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * What a recorded activity reads as ("completed a task") and its icon, in one place for every page that lists them.
 *
 * Every type in config/contribution.php has a sentence and an icon here (a test fails when one is missing), and a type
 * nobody has labelled yet is humanised ("submission_x" reads "submission x"), so a raw key is never printed.
 */
class ActivityLabels
{
    public const LABELS = [
        'task_created' => 'created a task',
        'task_completed' => 'completed a task',
        'message_sent' => 'posted a message',
        'file_uploaded' => 'uploaded a file',
        'document_created' => 'created a document',
        'document_edited' => 'edited a document',
        'document_deleted' => 'removed a document',
        'leader_changed' => 'changed the group leader',
        'submission_submitted' => 'submitted the report',
        'submission_resubmitted' => 'submitted the report again',
        'submission_withdrawn' => 'withdrew the submission',
    ];

    public const ICONS = [
        'task_created' => 'plus',
        'task_completed' => 'check',
        'message_sent' => 'chat',
        'file_uploaded' => 'file',
        'document_created' => 'file',
        'document_edited' => 'edit',
        'document_deleted' => 'trash',
        'leader_changed' => 'users',
        'submission_submitted' => 'check',
        'submission_resubmitted' => 'check',
        'submission_withdrawn' => 'trash',
    ];

    /** @var array<int, string> */
    protected static array $userNames = [];

    /** @var array<int, string> */
    protected static array $assessmentTitles = [];

    /** The sentence for a type: known ones as written above, any other humanised, never the raw key. */
    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? Str::of($type)->replace(['_', '-'], ' ')->squish()->lower()->toString();
    }

    public static function icon(string $type): string
    {
        return self::ICONS[$type] ?? 'circle';
    }

    /**
     * The sentence for one entry, with its detail where it has one: "changed the group leader to Farah",
     * "submitted the report for Assignment 1". The detail is looked up once per entry and is left out if it is gone.
     */
    public static function describe(ActivityLog $entry): string
    {
        $sentence = self::label($entry->activity_type);
        $detail = null;

        if ($entry->activity_type === 'leader_changed' && $entry->reference_id) {
            $name = self::$userNames[$entry->reference_id] ??= (string) User::whereKey($entry->reference_id)->value('name');
            $detail = $name !== '' ? 'to '.$name : null;
        } elseif (str_starts_with($entry->activity_type, 'submission_') && $entry->reference_id) {
            $title = self::$assessmentTitles[$entry->reference_id] ??= (string) Submission::with('assessment:id,title')->find($entry->reference_id)?->assessment?->title;
            $detail = $title !== '' ? 'for '.$title : null;
        }

        return $detail ? $sentence.' '.$detail : $sentence;
    }
}
