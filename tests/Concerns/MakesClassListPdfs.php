<?php

namespace Tests\Concerns;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Class list PDFs made from invented names, in the same shape as the university's list: a subject code line, a
 * "Lab Group" heading over each table, the same column headings. No real list is kept in the repo.
 *
 * The test using this must delete $this->files in tearDown().
 */
trait MakesClassListPdfs
{
    /** @var list<string> */
    protected array $files = [];

    /**
     * @param  array<string, list<array{0: string, 1: string, 2?: string}>>  $groups  lab group => [matric, name, withdraw date]
     */
    protected function classListPdf(array $groups, string $code = 'DRC1123', bool $pageBreakInSecondGroup = false): string
    {
        $tables = '';
        $n = 0;

        foreach ($groups as $lab => $rows) {
            $body = '';
            foreach ($rows as $i => $row) {
                $break = $pageBreakInSecondGroup && $n === 1 && $i === 2 ? ' style="page-break-before: always"' : '';
                $body .= '<tr'.$break.'><td class="no">'.($i + 1).'</td><td class="id">'.e($row[0]).'</td><td class="nm">'.e($row[1]).'</td>'
                    .'<td class="adv">DR ADVISOR NAME</td><td class="wd">'.e($row[2] ?? '').'</td>'
                    .'<td class="em">someone'.$i.'@example.test</td><td class="hp">0123456789</td></tr>';
            }

            $tables .= '<div class="lab"><span class="l1">Lect Group</span> <span class="v1">03</span>'
                .' <span class="l2">Tut Group</span> <span class="l3">Lab Group</span> <span class="v3">'.e($lab).'</span></div>'
                .'<table><thead><tr><th class="no"></th><th class="id">Student Id</th><th class="nm">Student Name</th>'
                .'<th class="adv">Advisor Name</th><th class="wd">Withdraw Date</th><th class="em">email</th><th class="hp">HP No</th></tr></thead>'
                .'<tbody>'.$body.'</tbody></table>';
            $n++;
        }

        $html = '<html><head><style>
            body { font-family: Helvetica; font-size: 8px; }
            table { border-collapse: collapse; table-layout: fixed; margin-bottom: 14px; }
            td, th { text-align: left; padding: 1px 3px; vertical-align: top; }
            .no { width: 20px } .id { width: 60px } .nm { width: 150px } .adv { width: 150px }
            .wd { width: 70px } .em { width: 140px } .hp { width: 70px }
            .lab span { display: inline-block; } .l1 { width: 60px } .v1 { width: 80px } .l2 { width: 160px } .l3 { width: 50px }
        </style></head><body>
            <div>Universiti Malaysia Pahang Al-Sultan Abdullah</div>
            <div><span style="display:inline-block;width:70px">Subject Code</span> <span style="display:inline-block;width:60px">'.e($code).'</span> DATABASE SYSTEMS</div>
            '.$tables.'
        </body></html>';

        // tempnam() makes an empty file of its own: it is deleted too.
        $this->files[] = $base = tempnam(sys_get_temp_dir(), 'classlist');
        $path = $base.'.pdf';
        file_put_contents($path, Pdf::loadHTML($html)->setPaper('a4', 'landscape')->output());

        return $this->files[] = $path;
    }

    protected function deleteClassListPdfs(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }
}
