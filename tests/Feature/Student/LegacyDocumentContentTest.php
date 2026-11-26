<?php

namespace Tests\Feature\Student;

use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Submission;
use App\Models\Subject;
use App\Models\User;
use App\Support\DocumentPrintBody;
use App\Support\DocumentSanitizer;
use App\Support\GroupFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bodies written before the paged editor, and bodies of an odd shape, must still open, read and print.
 *
 * The editor's own loose-text handling is browser code (the pure part is tested in tests/js/document-pages.test.mjs);
 * here the server side is held to the same promise: the edit page renders for every shape, only ever reads the
 * stored body (opening never writes it), and the PDFs (a single document and a submission) do not fail on it.
 */
class LegacyDocumentContentTest extends TestCase
{
    use RefreshDatabase;

    protected User $me;

    protected Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(GroupFiles::DISK);
        Storage::fake('local');

        $lecturer = User::factory()->lecturer()->create();
        $subject = Subject::create(['lecturer_id' => $lecturer->id, 'code' => 'SECJ3104', 'name' => 'App Dev', 'group_size' => 4]);
        $this->group = Group::create(['subject_id' => $subject->id, 'name' => 'Team Alpha', 'group_size' => 4]);
        $this->me = User::factory()->student()->create(['must_change_password' => false]);
        GroupMember::create(['group_id' => $this->group->id, 'user_id' => $this->me->id, 'joined_at' => now()]);
        $this->group->update(['leader_id' => $this->me->id]);
    }

    /** @return array<string, array{0: ?string}> */
    public static function shapes(): array
    {
        return [
            'plain text with blank lines' => ["1.1 Background\n\nThe queue is long & slow.\n\n1.2 Scope\nOne line\nAnother line"],
            'newline separated, windows line ends' => ["First line\r\nSecond line\r\n\r\nThird <not a tag"],
            'newlines around inline tags only' => ["Some <b>bold</b> text\nand a second line"],
            'br only' => ['Line one<br>Line two<br><br>Line four'],
            'with page breaks' => ['<p>Page one</p><p data-page-break="1"><br></p><p>Page two</p>'],
            'page break marker only' => ['<p data-page-break="1"><br></p>'],
            'empty string' => [''],
            'only white space' => ["  \n\n  "],
            'null' => [null],
            'html the editor makes' => ['<h2>Heading</h2><p>Body text</p>'],
        ];
    }

    protected function legacy(?string $content): Document
    {
        $document = Document::create([
            'group_id' => $this->group->id, 'created_by' => $this->me->id, 'last_edited_by' => $this->me->id,
            'title' => 'Old report', 'content' => $content,
        ]);
        DocumentVersion::create(['document_id' => $document->id, 'edited_by' => $this->me->id, 'version_no' => 1, 'content' => (string) $content]);

        return $document;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shapes')]
    public function test_the_edit_page_renders_and_opening_never_writes_the_body(?string $content): void
    {
        $document = $this->legacy($content);
        $before = Document::find($document->id)->only(['content', 'updated_at']);

        $this->actingAs($this->me)->get(route('student.documents.edit', $document))
            ->assertOk()
            ->assertSee('documentEditor', false)
            ->assertSee('This document could not be opened in the editor', false);

        $after = Document::find($document->id);
        $this->assertSame($before['content'], $after->content);
        $this->assertEquals($before['updated_at'], $after->updated_at);
        $this->assertSame(1, DocumentVersion::where('document_id', $document->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shapes')]
    public function test_the_pdf_of_the_document_does_not_fail(?string $content): void
    {
        $document = $this->legacy($content);

        $response = $this->actingAs($this->me)->get(route('student.documents.pdf', $document))->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shapes')]
    public function test_the_print_body_and_a_submission_pdf_do_not_fail(?string $content): void
    {
        $document = $this->legacy($content);
        $assessment = Assessment::defaultFor($this->group->subject);
        $assessment->update(['due_on' => now()->addDays(5)->toDateString()]);

        $this->assertIsString(app(DocumentPrintBody::class)->render((string) $content, $document));

        $this->actingAs($this->me)->post(route('student.submissions.store', $this->group), [
            'assessment_id' => $assessment->id,
            'documents' => [$document->id],
        ])->assertSessionHasNoErrors();

        $submission = Submission::sole();
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($submission->pdf_path));
    }

    public function test_the_reader_keeps_the_lines_of_plain_text_and_of_text_with_inline_tags_only(): void
    {
        $sanitizer = app(DocumentSanitizer::class);

        $this->assertSame('a<br />'."\n".'b', $sanitizer->render("a\nb"));
        $this->assertStringContainsString('<br />', $sanitizer->render("Some <b>bold</b> text\nand more"));
        $this->assertSame('', $sanitizer->render(null));
        $this->assertSame('', $sanitizer->render("  \n "));
        $this->assertSame('<p>a</p>'."\n".'<p>b</p>', $sanitizer->render('<p>a</p>'."\n".'<p>b</p>'));
    }

    public function test_the_seeded_documents_have_the_shape_the_editor_makes(): void
    {
        $this->seed();

        $documents = Document::all();
        $this->assertNotEmpty($documents);

        foreach ($documents as $document) {
            $this->assertMatchesRegularExpression('/^<(h2|p)>/', (string) $document->content, "Document {$document->id} starts with a block.");
            $this->assertDoesNotMatchRegularExpression("/\n/", (string) $document->content, "Document {$document->id} has no raw new lines.");
        }

        foreach (DocumentVersion::all() as $version) {
            $this->assertMatchesRegularExpression('/^<(h2|p)>/', (string) $version->content);
        }
    }

    /**
     * Regression: a local variable in the editor's view once overwrote the component's name, so the hidden body field
     * was posted under a class string instead of "content" and a save from the editor sent no body at all.
     */
    public function test_the_editor_posts_its_body_under_the_name_content(): void
    {
        $document = $this->legacy('<p>Hello</p>');

        $html = $this->actingAs($this->me)->get(route('student.documents.edit', $document))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input type="hidden" name="content" :value="content">/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input type="hidden" name="[^"]*text-center/', $html);
    }

    /** Last save wins by design, but the other person's text is never lost: it stays in the version history. */
    public function test_two_saves_from_the_same_starting_point_both_stay_in_the_history(): void
    {
        $document = $this->legacy('<p>Start</p>');
        $other = User::factory()->student()->create(['must_change_password' => false]);
        GroupMember::create(['group_id' => $this->group->id, 'user_id' => $other->id, 'joined_at' => now()]);

        $this->actingAs($this->me)->put(route('student.documents.update', $document), ['title' => 'Old report', 'content' => '<p>Start plus my text</p>']);
        $this->actingAs($other)->put(route('student.documents.update', $document), ['title' => 'Old report', 'content' => '<p>Start plus their text</p>']);

        $contents = DocumentVersion::where('document_id', $document->id)->orderBy('version_no')->pluck('content')->all();

        $this->assertCount(3, $contents);
        $this->assertStringContainsString('my text', $contents[1]);
        $this->assertStringContainsString('their text', $contents[2]);
    }

    public function test_saving_a_changed_body_creates_a_version_and_the_edit_activity(): void
    {
        $document = $this->legacy('<p>Hello</p>');

        $this->actingAs($this->me)->put(route('student.documents.update', $document), ['title' => 'Old report', 'content' => '<p>Hello again</p>'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, DocumentVersion::where('document_id', $document->id)->count());
        $this->assertStringContainsString('Hello again', Document::find($document->id)->content);
        $this->assertSame(1, ActivityLog::where('activity_type', 'document_edited')->where('reference_id', $document->id)->count());
    }
}
