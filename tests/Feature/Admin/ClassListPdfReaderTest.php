<?php

namespace Tests\Feature\Admin;

use App\Support\ClassList\ClassListException;
use App\Support\ClassList\ClassListPdfReader;
use Barryvdh\DomPDF\Facade\Pdf;
use Tests\Concerns\MakesClassListPdfs;
use Tests\TestCase;

/**
 * The class list reader, against PDFs made here from invented names in the same shape as the university's list: a
 * subject code line, a "Lab Group" heading over each table, the same column headings, a long name that wraps onto
 * a second line, a withdrawn student, and a table that runs on to a second page. No real list is kept in the repo.
 */
class ClassListPdfReaderTest extends TestCase
{
    use MakesClassListPdfs;

    protected function tearDown(): void
    {
        $this->deleteClassListPdfs();

        parent::tearDown();
    }

    /** @return array<string, list<array{0: string, 1: string, 2?: string}>> */
    protected function twoGroups(): array
    {
        return [
            '03A' => [
                ['CB24011', 'AHMAD DANIAL BIN RAZAK'],
                ['CB24027', 'NUR AINA SOFEA BINTI HASSAN AL-HADDAD BINTI MOHD KAMARUL ZAMAN'],
                ['CB24035', 'LIM WEI JIE', '01-DEC-26'],
            ],
            '03B' => [
                ['CB24081', 'TAN JIA HUI'],
                ['CB24093', 'ARJUN A/L RAVICHANDRAN'],
            ],
        ];
    }

    public function test_it_reads_every_student_with_their_lab_group(): void
    {
        $result = (new ClassListPdfReader)->read($this->classListPdf($this->twoGroups()));

        $this->assertSame('DRC1123', $result['subject_code']);
        $this->assertSame(
            [['CB24011', '03A'], ['CB24027', '03A'], ['CB24035', '03A'], ['CB24081', '03B'], ['CB24093', '03B']],
            array_map(fn ($r) => [$r['matric'], $r['section']], $result['rows']),
        );
        $this->assertSame('AHMAD DANIAL BIN RAZAK', $result['rows'][0]['name']);
        $this->assertSame('ARJUN A/L RAVICHANDRAN', $result['rows'][4]['name']);
    }

    public function test_a_name_that_wraps_onto_a_second_line_is_joined_back(): void
    {
        $result = (new ClassListPdfReader)->read($this->classListPdf($this->twoGroups()));

        $this->assertSame('NUR AINA SOFEA BINTI HASSAN AL-HADDAD BINTI MOHD KAMARUL ZAMAN', $result['rows'][1]['name']);
        // The wrapped line did not leak into the next student.
        $this->assertSame('LIM WEI JIE', $result['rows'][2]['name']);
    }

    public function test_a_filled_withdraw_date_marks_the_student_withdrawn(): void
    {
        $rows = (new ClassListPdfReader)->read($this->classListPdf($this->twoGroups()))['rows'];

        $this->assertSame([false, false, true, false, false], array_column($rows, 'withdrawn'));
    }

    public function test_the_advisor_email_and_phone_are_never_returned(): void
    {
        $result = (new ClassListPdfReader)->read($this->classListPdf($this->twoGroups()));
        $flat = json_encode($result);

        $this->assertStringNotContainsString('ADVISOR', $flat);
        $this->assertStringNotContainsString('@example.test', $flat);
        $this->assertStringNotContainsString('0123456789', $flat);
        $this->assertSame(['matric', 'name', 'section', 'withdrawn'], array_keys($result['rows'][0]));
    }

    public function test_a_table_that_runs_onto_the_next_page_keeps_its_lab_group(): void
    {
        $groups = $this->twoGroups();
        $groups['03B'] = [
            ['CB24081', 'TAN JIA HUI'], ['CB24093', 'ARJUN A/L RAVICHANDRAN'],
            ['CB24104', 'SITI MARIAM BINTI ABDUL LATIF'], ['CB24115', 'FARAH NADIA BINTI OSMAN'],
        ];

        $rows = (new ClassListPdfReader)->read($this->classListPdf($groups, pageBreakInSecondGroup: true))['rows'];

        $this->assertCount(7, $rows);
        $this->assertSame(['03B', '03B'], [$rows[5]['section'], $rows[6]['section']]);
        $this->assertSame('FARAH NADIA BINTI OSMAN', $rows[6]['name']);
    }

    public function test_a_matric_number_in_the_wrong_shape_is_still_read_so_it_can_be_fixed(): void
    {
        $rows = (new ClassListPdfReader)->read($this->classListPdf(['03A' => [['CB2407', 'FARAH NADIA BINTI OSMAN']]]))['rows'];

        $this->assertSame('CB2407', $rows[0]['matric']);
    }

    public function test_a_pdf_that_is_not_a_class_list_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'notalist').'.pdf';
        file_put_contents($path, Pdf::loadHTML('<p>Meeting minutes, nothing else.</p>')->output());
        $this->files[] = $path;

        $this->expectException(ClassListException::class);
        $this->expectExceptionMessage('does not look like a class list');

        (new ClassListPdfReader)->read($path);
    }

    public function test_a_file_that_is_not_a_pdf_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'notpdf');
        file_put_contents($path, 'Student Id,Student Name');
        $this->files[] = $path;

        $this->expectException(ClassListException::class);
        $this->expectExceptionMessage('could not be opened as a PDF');

        (new ClassListPdfReader)->read($path);
    }
}
