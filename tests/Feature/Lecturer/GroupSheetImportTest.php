<?php

namespace Tests\Feature\Lecturer;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsFormationCohort;
use Tests\TestCase;

/**
 * Importing groups from an Excel group list laid out in blocks ("GROUP 1A1:" and the members below it, two sections
 * side by side, the leader highlighted), straight into the same review as a CSV. All data here is made up.
 */
class GroupSheetImportTest extends TestCase
{
    use BuildsFormationCohort;
    use RefreshDatabase;

    protected Section $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCohort();   // A21EC0001 … A21EC0013 in section 1A
        $this->other = Section::create(['subject_id' => $this->subject->id, 'name' => '1B']);
        foreach ($this->makeStudents([3.5, 3.1, 2.9], 'B') as $student) {
            $this->enrol($student, $this->other);   // B21EC0001 … B21EC0003 in section 1B
        }
    }

    protected function m(int $n, string $tag = 'A'): string
    {
        return sprintf('%s21EC%04d', $tag, $n);
    }

    /**
     * A workbook like the ones lecturers keep: a topics sheet, then the groups sheet with a key ("Group Leader" beside
     * a coloured cell) and blocks in columns A–C and E–G. Each block is [heading, [[matric, leader?], ...]].
     */
    protected function workbook(array $left, array $right = [], ?string $keyColour = 'FFFF00', string $leaderColour = 'FFFF00'): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Topic')->setCellValue('A1', 'LIST OF TOPICS')->setCellValue('A2', '1. Something');

        $sheet = $book->createSheet()->setTitle('Group 01');
        $sheet->setCellValue('A1', 'MINI PROJECT (SECJ3104)');
        $sheet->setCellValue('F3', 'Group No and Project:');

        if ($keyColour !== null) {
            $sheet->setCellValue('F4', 'Group Leader');
            $sheet->getStyle('E4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($keyColour);
        }

        foreach ([[1, $left], [5, $right]] as [$col, $blocks]) {
            $row = 6;
            foreach ($blocks as [$heading, $members]) {
                $sheet->setCellValue([$col, $row], $heading);
                foreach ($members as $i => [$matric, $leader]) {
                    $r = $row + 1 + $i;
                    $sheet->setCellValue([$col, $r], $matric.' ');
                    $sheet->setCellValue([$col + 1, $r], 'MADE UP NAME '.$matric);
                    $sheet->setCellValueExplicit([$col + 2, $r], '000-0000000', DataType::TYPE_STRING);
                    if ($leader) {
                        $sheet->getStyle([$col, $r, $col + 2, $r])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($leaderColour);
                    }
                }
                $row += count($members) + 2;
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'grp').'.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }

    protected function upload(string $path, ?Section $section = null)
    {
        return $this->actingAs($this->lecturer)->post(route('lecturer.formation.import.store', $this->subject), [
            'section' => ($section ?? $this->section)->id,
            'layout' => 'group_rows',
            'file' => new UploadedFile($path, 'MP Group-Section 01.xlsx', null, null, true),
        ]);
    }

    protected function token($response): string
    {
        $response->assertRedirect();

        return basename(parse_url($response->headers->get('Location'), PHP_URL_PATH));
    }

    protected function twoSections(): string
    {
        return $this->workbook(
            [
                ['GROUP 1A1:', [[$this->m(1), true], [$this->m(2), false], [$this->m(3), false], [$this->m(4), false]]],
                ['GROUP 1A2:', [[$this->m(5), false], [$this->m(6), true], [$this->m(7), false]]],
            ],
            [
                ['GROUP 1B1:', [[$this->m(1, 'B'), true], [$this->m(2, 'B'), false], [$this->m(3, 'B'), false]]],
            ],
        );
    }

    public function test_the_excel_list_goes_straight_to_the_review_with_leaders_and_nothing_is_created_yet(): void
    {
        $response = $this->upload($this->twoSections());
        $token = $this->token($response);
        $response->assertRedirect(route('lecturer.formation.import.review', [$this->subject, $token]));

        $this->actingAs($this->lecturer)->get(route('lecturer.formation.import.review', [$this->subject, $token]))
            ->assertOk()
            ->assertSee('Group 1A1')
            ->assertSee('Group 1A2')
            ->assertDontSee('Group 1B1:')
            ->assertSee('Left out 1 group with no student in section 1A: Group 1B1. Import them from that section.')
            ->assertSee('Create 2 groups');

        $this->assertSame(0, Group::count());
    }

    public function test_confirming_creates_the_groups_with_the_highlighted_leader(): void
    {
        $token = $this->token($this->upload($this->twoSections()));

        $this->actingAs($this->lecturer)
            ->post(route('lecturer.formation.import.confirm', [$this->subject, $token]), ['mode' => 'all'])
            ->assertRedirect(route('lecturer.formation', [$this->subject, 'section' => $this->section->id, 'after' => 'import']));

        $this->assertSame(2, Group::count());
        $this->assertSame(7, GroupMember::count());

        $first = Group::where('name', 'Group 1A1')->firstOrFail();
        $second = Group::where('name', 'Group 1A2')->firstOrFail();
        $this->assertSame($this->m(1), $first->leader->matric_no);
        $this->assertSame($this->m(6), $second->leader->matric_no);   // the highlighted one, not the highest CGPA
        $this->assertSame($this->section->id, $first->section_id);
    }

    public function test_the_other_section_imports_its_own_groups_from_the_same_file(): void
    {
        $token = $this->token($this->upload($this->twoSections(), $this->other));

        $this->actingAs($this->lecturer)
            ->post(route('lecturer.formation.import.confirm', [$this->subject, $token]), ['mode' => 'all'])
            ->assertRedirect();

        $this->assertSame(['Group 1B1'], Group::pluck('name')->all());
        $this->assertSame($this->m(1, 'B'), Group::first()->leader->matric_no);
    }

    public function test_the_leader_colour_comes_from_the_sheets_own_key(): void
    {
        $path = $this->workbook(
            [['GROUP 1A1:', [[$this->m(1), false], [$this->m(2), true], [$this->m(3), false]]]],
            keyColour: '92D050',
            leaderColour: '92D050',
        );

        $token = $this->token($this->upload($path));
        $this->actingAs($this->lecturer)->post(route('lecturer.formation.import.confirm', [$this->subject, $token]), ['mode' => 'all']);

        $this->assertSame($this->m(2), Group::firstOrFail()->leader->matric_no);
    }

    public function test_two_highlighted_students_in_one_group_must_be_resolved_first(): void
    {
        $path = $this->workbook([['GROUP 1A1:', [[$this->m(1), true], [$this->m(2), true], [$this->m(3), false]]]]);

        $token = $this->token($this->upload($path));

        $this->actingAs($this->lecturer)
            ->post(route('lecturer.formation.import.confirm', [$this->subject, $token]), ['mode' => 'all'])
            ->assertSessionHasErrors('status');

        $this->assertSame(0, Group::count());
    }

    public function test_a_student_who_is_not_registered_is_shown_and_blocks_a_full_import(): void
    {
        $path = $this->workbook([['GROUP 1A1:', [[$this->m(1), true], ['ZZ99001', false]]]]);

        $token = $this->token($this->upload($path));

        $this->actingAs($this->lecturer)->get(route('lecturer.formation.import.review', [$this->subject, $token]))
            ->assertOk()
            ->assertSee('ZZ99001');

        $this->actingAs($this->lecturer)
            ->post(route('lecturer.formation.import.confirm', [$this->subject, $token]), ['mode' => 'all'])
            ->assertSessionHasErrors('status');
        $this->assertSame(0, Group::count());
    }

    public function test_a_spreadsheet_without_group_headings_is_refused_plainly(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setCellValue('A1', 'Name')->setCellValue('A2', 'Somebody');
        $path = tempnam(sys_get_temp_dir(), 'grp').'.xlsx';
        (new Xlsx($book))->save($path);

        $this->upload($path)->assertSessionHasErrors(['file' => 'No groups were found in this spreadsheet. Each group needs a heading such as “GROUP 3A1:” with the members’ matric numbers in the rows below it.']);
    }

    public function test_the_upload_screen_accepts_an_excel_file(): void
    {
        $this->actingAs($this->lecturer)
            ->get(route('lecturer.formation.import', [$this->subject, 'section' => $this->section->id]))
            ->assertOk()
            ->assertSee('Already have the groups in Excel?')
            ->assertSee('accept=".csv,.txt,.xlsx,text/csv"', false);
    }

    /*
    | The administrator's command, for a lecturer who asked for the groups to be made for them.
    */

    public function test_the_command_shows_every_section_asks_and_creates_them_as_the_lecturer_without_email(): void
    {
        Mail::fake();

        $this->artisan('groups:import-sheet', ['file' => $this->twoSections(), 'subject' => 'secj3104'])
            ->expectsOutputToContain('Section 1A')
            ->expectsOutputToContain('Section 1B')
            ->expectsConfirmation('Create 3 groups with 10 students in SECJ3104, as '.$this->lecturer->name.'?', 'yes')
            ->expectsOutputToContain('Created 3 groups')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['Group 1A1', 'Group 1A2', 'Group 1B1'], Group::pluck('name')->all());
        $this->assertSame($this->m(6), Group::where('name', 'Group 1A2')->first()->leader->matric_no);
        $this->assertSame($this->other->id, Group::where('name', 'Group 1B1')->first()->section_id);
        $this->assertSame($this->lecturer->id, Group::first()->formed_by);
        Mail::assertNothingSent();
    }

    public function test_the_command_creates_nothing_when_the_answer_is_no(): void
    {
        $this->artisan('groups:import-sheet', ['file' => $this->twoSections(), 'subject' => 'SECJ3104'])
            ->expectsConfirmation('Create 3 groups with 10 students in SECJ3104, as '.$this->lecturer->name.'?', 'no')
            ->expectsOutput('Nothing was created.')
            ->assertSuccessful();

        $this->assertSame(0, Group::count());
    }

    public function test_the_command_creates_nothing_if_any_group_has_a_problem(): void
    {
        $path = $this->workbook(
            [['GROUP 1A1:', [[$this->m(1), true], [$this->m(2), false]]], ['GROUP 1A2:', [[$this->m(3), true], ['ZZ99001', false]]]],
            [['GROUP 1B1:', [[$this->m(1, 'B'), true]]]],
        );

        $this->artisan('groups:import-sheet', ['file' => $path, 'subject' => 'SECJ3104', '--force' => true])
            ->expectsOutputToContain('Group 1A2: a matric number with no account')
            ->expectsOutputToContain('Nothing was created')
            ->assertFailed();

        $this->assertSame(0, Group::count());
    }

    public function test_running_the_command_twice_does_not_make_the_groups_again(): void
    {
        $path = $this->twoSections();
        $this->artisan('groups:import-sheet', ['file' => $path, 'subject' => 'SECJ3104', '--force' => true])->assertSuccessful();
        $this->artisan('groups:import-sheet', ['file' => $path, 'subject' => 'SECJ3104', '--force' => true])->assertFailed();

        $this->assertSame(3, Group::count());
    }
}
