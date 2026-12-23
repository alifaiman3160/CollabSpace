<?php

namespace Tests\Feature\Student;

use App\Livewire\GroupChat;
use App\Models\ActivityLog;
use App\Models\AppNotification;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Message;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Deleting a chat message: for me, or for everyone. */
class DeleteMessageTest extends TestCase
{
    use RefreshDatabase;

    protected User $lecturer;

    protected User $me;

    protected User $mate;

    protected Group $group;

    protected Group $otherGroup;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->lecturer = User::factory()->lecturer()->create(['must_change_password' => false]);
        $subject = Subject::create(['lecturer_id' => $this->lecturer->id, 'code' => 'SECJ3104', 'name' => 'App Dev', 'group_size' => 4]);

        $this->group = Group::create(['subject_id' => $subject->id, 'name' => 'My Group', 'group_size' => 4]);
        $this->otherGroup = Group::create(['subject_id' => $subject->id, 'name' => 'Other Group', 'group_size' => 4]);

        $this->me = User::factory()->student()->create(['name' => 'Ana Lim', 'must_change_password' => false]);
        $this->mate = User::factory()->student()->create(['name' => 'Ben Lee', 'must_change_password' => false]);

        foreach ([$this->me, $this->mate] as $member) {
            GroupMember::create(['group_id' => $this->group->id, 'user_id' => $member->id, 'joined_at' => now()]);
        }
    }

    protected function chat(?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->me)->test(GroupChat::class, ['group' => $this->group]);
    }

    protected function message(User $from, string $body, ?Group $group = null): Message
    {
        return Message::create(['group_id' => ($group ?? $this->group)->id, 'user_id' => $from->id, 'body' => $body]);
    }

    public function test_delete_for_me_hides_it_from_me_and_from_nobody_else(): void
    {
        $message = $this->message($this->mate, 'Lunch at one');

        $this->chat()->call('deleteForMe', $message->id)->assertDontSee('Lunch at one')->assertDontSee('This message was deleted');
        $this->chat($this->mate)->assertSee('Lunch at one');

        // It stays gone on the other pages that quote the chat.
        $this->actingAs($this->me)->get(route('student.chat.show', $this->group))->assertDontSee('Lunch at one');
        $this->actingAs($this->me)->get(route('student.dashboard'))->assertDontSee('Lunch at one');
        $this->actingAs($this->mate)->get(route('student.dashboard'))->assertSee('Lunch at one');
    }

    public function test_delete_for_me_costs_no_points_and_can_be_repeated(): void
    {
        $chat = $this->chat()->set('body', 'Hello')->call('send');
        $id = Message::sole()->id;

        $chat->call('deleteForMe', $id)->call('deleteForMe', $id)->assertOk();

        $this->assertSame(1, ActivityLog::where('activity_type', 'message_sent')->count());
        $this->assertDatabaseCount('message_hides', 1);
    }

    public function test_delete_for_everyone_leaves_a_placeholder_and_keeps_none_of_the_text(): void
    {
        $message = $this->message($this->me, 'Wrong chat');

        $this->chat()->call('deleteForEveryone', $message->id)
            ->assertDontSee('Wrong chat')
            ->assertSee('You deleted this message');
        $this->chat($this->mate)->assertDontSee('Wrong chat')->assertSee('This message was deleted');

        $this->assertNull($message->fresh()->body);
        $this->assertTrue($message->fresh()->isDeleted());

        foreach ([[$this->mate, 'student.chat.show'], [$this->lecturer, 'lecturer.progress.show']] as [$who, $route]) {
            $this->actingAs($who)->get(route($route, $this->group))->assertOk()->assertDontSee('Wrong chat')->assertSee('This message was deleted');
        }
        $this->actingAs($this->mate)->get(route('student.dashboard'))->assertDontSee('Wrong chat')->assertSee('This message was deleted');
    }

    public function test_delete_for_everyone_takes_the_file_the_points_and_the_notifications(): void
    {
        $chat = $this->chat()
            ->set('body', 'Keep this one')->call('send')
            ->set('body', 'The draft')
            ->set('attachment', UploadedFile::fake()->create('draft.pdf', 90, 'application/pdf'))
            ->call('send');

        $message = Message::whereNotNull('file_path')->sole();
        $path = $message->file_path;
        $url = route('student.chat.file', ['message' => $message, 'token' => $message->fileToken()]);
        Storage::disk('local')->assertExists($path);
        $this->assertSame(2, AppNotification::where('user_id', $this->mate->id)->count());

        $chat->call('deleteForEveryone', $message->id);

        Storage::disk('local')->assertMissing($path);
        $this->actingAs($this->mate)->get($url)->assertNotFound();
        $this->assertSame(0, ActivityLog::where('reference_id', $message->id)->count());
        $this->assertSame(1, ActivityLog::where('activity_type', 'message_sent')->count(), 'The other message keeps its point.');
        $this->assertSame(['Ana Lim: Keep this one'], AppNotification::where('user_id', $this->mate->id)->pluck('message')->all());
    }

    public function test_a_notification_from_before_message_ids_were_recorded_goes_too(): void
    {
        $this->chat()->set('body', 'Old words')->call('send');
        AppNotification::query()->update(['reference_id' => null]);

        $this->chat()->call('deleteForEveryone', Message::sole()->id);

        $this->assertSame(0, AppNotification::count());
    }

    public function test_only_the_sender_can_delete_for_everyone(): void
    {
        $message = $this->message($this->mate, 'Mine to keep');

        $this->chat()->call('deleteForEveryone', $message->id)->assertForbidden();

        $this->assertSame('Mine to keep', $message->fresh()->body);
    }

    public function test_a_message_of_another_group_is_out_of_reach(): void
    {
        // My own message, but in a group that is not the one open.
        $message = $this->message($this->me, 'Elsewhere', $this->otherGroup);

        $this->chat()->call('deleteForEveryone', $message->id)->call('deleteForMe', $message->id);

        $this->assertSame('Elsewhere', $message->fresh()->body);
        $this->assertDatabaseCount('message_hides', 0);
    }

    public function test_someone_who_has_left_the_group_can_delete_nothing(): void
    {
        $message = $this->message($this->me, 'Before I left');
        $chat = $this->chat();
        GroupMember::where('user_id', $this->me->id)->delete();

        $chat->call('deleteForEveryone', $message->id)->assertNotFound();

        $this->assertSame('Before I left', $message->fresh()->body);
    }

    public function test_the_group_list_is_told_what_the_newest_message_is_now(): void
    {
        $this->message($this->mate, 'First');
        $second = $this->message($this->me, 'Second');

        $this->chat()->call('deleteForMe', $second->id)
            ->assertDispatched('chat-latest-changed', id: $this->group->id, text: 'Ben: First');
        $this->actingAs($this->me)->get(route('student.chat.show', $this->group))->assertDontSee('Second')->assertSee('First');
    }

    public function test_the_choice_offers_everyone_only_on_my_own_message(): void
    {
        $this->message($this->mate, 'Theirs');
        $this->assertStringContainsString('everyone: false', $this->chat()->html());
        $this->assertStringNotContainsString('everyone: true', $this->chat()->html());

        $mine = $this->message($this->me, 'Mine');
        $this->assertStringContainsString("removing = { id: {$mine->id}, everyone: true }", $this->chat()->html());

        // Once it is deleted for everyone, only the placeholder is left to clear away.
        $this->chat()->call('deleteForEveryone', $mine->id);
        $this->assertStringNotContainsString('everyone: true', $this->chat()->html());
        $this->chat()->call('deleteForMe', $mine->id)->assertDontSee('You deleted this message');
    }
}
