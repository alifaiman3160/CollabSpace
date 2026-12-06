<?php

namespace App\Support\ClassList;

use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads the class list PDF that the university system prints for a subject: one table per lab group, under a
 * "Lab Group 03A" heading, with the columns Student Id, Student Name, Advisor Name, Withdraw Date, email and HP No.
 *
 * Plain text from such a PDF comes out a column at a time (every matric number, then every name), and a long name
 * wraps onto a second line, so the rows cannot be put back together from the text alone. This reader works from
 * where each piece of text sits on the page instead:
 *
 *  - the column headings give the columns: a piece of text belongs to the column whose heading is nearest to its
 *    left edge (half-way points between headings are the borders, because the values do not line up exactly with
 *    their headings);
 *  - a row is a piece of text in the Student Id column; the other columns are matched to it by height;
 *  - a line in the Student Name column with no row beside it, just under a row, is the end of that row's name;
 *  - every "Lab Group" heading starts a new section for the rows under it, carried on to the next page.
 *
 * Only the matric number, the name, the lab group and whether a withdraw date is filled in are kept. The advisor,
 * the email address and the phone number are never read into the result.
 */
class ClassListPdfReader
{
    /** Column headings as printed, lower case => the column they name. */
    protected const HEADINGS = [
        'student id' => 'id',
        'student name' => 'name',
        'advisor name' => 'advisor',
        'withdraw date' => 'withdraw',
        'email' => 'email',
        'hp no' => 'phone',
    ];

    /** Two pieces of text this close in height are on the same line. */
    protected const SAME_LINE = 4.0;

    /** A wrapped line of a name sits at most this far below its row (the next row is further than this). */
    protected const WRAP_GAP = 12.0;

    public function __construct(protected ?Parser $parser = null) {}

    /**
     * @return array{subject_code: ?string, rows: list<array{matric: string, name: string, section: ?string, withdrawn: bool}>}
     *
     * @throws ClassListException
     */
    public function read(string $path): array
    {
        try {
            $pages = ($this->parser ?? new Parser)->parseFile($path)->getPages();
        } catch (Throwable $e) {
            throw new ClassListException('This file could not be opened as a PDF. Download the class list again and upload that file.', 0, $e);
        }

        /** @var list<list<array{x: float, y: float, text: string}>> $items */
        $items = [];

        foreach ($pages as $page) {
            $onPage = [];

            foreach ($page->getDataTm() as [$matrix, $text]) {
                $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

                if ($text !== '') {
                    $onPage[] = ['x' => (float) $matrix[4], 'y' => (float) $matrix[5], 'text' => $text];
                }
            }

            $items[] = $onPage;
        }

        $columns = $this->columns($items);

        if (! isset($columns['id'], $columns['name'])) {
            throw new ClassListException('This PDF does not look like a class list: it has no Student Id and Student Name columns.');
        }

        $rows = [];
        $section = null;

        foreach ($items as $onPage) {
            [$pageRows, $section] = $this->rowsOnPage($onPage, $columns, $section);
            array_push($rows, ...$pageRows);
        }

        if ($rows === []) {
            throw new ClassListException('No students were found in this PDF.');
        }

        return ['subject_code' => $this->subjectCode($items), 'rows' => $rows];
    }

    /**
     * Where each column starts on the page, from the first time its heading appears.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $items
     * @return array<string, float> column => x of its heading
     */
    protected function columns(array $items): array
    {
        $columns = [];

        foreach ($items as $onPage) {
            foreach ($onPage as $item) {
                $column = self::HEADINGS[strtolower($item['text'])] ?? null;

                if ($column !== null && ! isset($columns[$column])) {
                    $columns[$column] = $item['x'];
                }
            }
        }

        asort($columns);

        return $columns;
    }

    /**
     * The column a piece of text starting at $x belongs to, or null when it is left of the first column (the row
     * numbers) — borders are half-way between two headings.
     *
     * @param  array<string, float>  $columns  sorted by x
     */
    protected function columnAt(float $x, array $columns): ?string
    {
        $names = array_keys($columns);
        $xs = array_values($columns);
        $count = count($xs);

        // Left of the first heading by more than a little: the row numbers, or the page's own labels.
        $firstGap = $count > 1 ? ($xs[1] - $xs[0]) / 2 : 20.0;

        if ($x < $xs[0] - min(12.0, $firstGap)) {
            return null;
        }

        for ($i = $count - 1; $i >= 0; $i--) {
            $border = $i === 0 ? -INF : ($xs[$i - 1] + $xs[$i]) / 2;

            if ($x >= $border) {
                return $names[$i];
            }
        }

        return null;
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $onPage
     * @param  array<string, float>  $columns
     * @return array{0: list<array{matric: string, name: string, section: ?string, withdrawn: bool}>, 1: ?string}
     */
    protected function rowsOnPage(array $onPage, array $columns, ?string $carried): array
    {
        $headings = array_flip(array_map('strtolower', array_keys(self::HEADINGS)));

        // Lab group headings on this page, top first (PDF heights grow upwards).
        $labs = [];
        foreach ($onPage as $item) {
            if (strcasecmp($item['text'], 'Lab Group') === 0) {
                $labs[] = ['y' => $item['y'], 'name' => $this->valueBeside($item, $onPage)];
            }
        }
        usort($labs, fn ($a, $b) => $b['y'] <=> $a['y']);

        $byColumn = [];
        foreach ($onPage as $item) {
            if (isset($headings[strtolower($item['text'])])) {
                continue;
            }

            $column = $this->columnAt($item['x'], $columns);

            if ($column !== null) {
                $byColumn[$column][] = $item;
            }
        }

        // One row for each piece of text in the Student Id column, top first.
        $ids = $byColumn['id'] ?? [];
        usort($ids, fn ($a, $b) => $b['y'] <=> $a['y']);

        $rows = [];
        foreach ($ids as $id) {
            $section = $carried;
            foreach ($labs as $lab) {
                if ($lab['y'] > $id['y']) {
                    $section = $lab['name'];
                }
            }

            $rows[] = [
                'y' => $id['y'],
                // The lowest line of the row so far: a name can wrap more than once.
                'last' => $id['y'],
                'matric' => strtoupper($id['text']),
                'name' => [],
                'section' => $section,
                'withdrawn' => false,
            ];
        }

        // Names: on a row's own line, or a wrapped line just under it.
        $names = $byColumn['name'] ?? [];
        usort($names, fn ($a, $b) => [$b['y'], $a['x']] <=> [$a['y'], $b['x']]);

        foreach ($names as $piece) {
            $row = $this->rowFor($piece['y'], $rows, wrapped: true);

            if ($row !== null) {
                $rows[$row]['name'][] = $piece['text'];
                $rows[$row]['last'] = min($rows[$row]['last'], $piece['y']);
            }
        }

        foreach ($byColumn['withdraw'] ?? [] as $piece) {
            $row = $this->rowFor($piece['y'], $rows, wrapped: false);

            if ($row !== null) {
                $rows[$row]['withdrawn'] = true;
            }
        }

        $out = array_map(fn ($row) => [
            'matric' => $row['matric'],
            'name' => $this->joinLines($row['name']),
            'section' => $row['section'],
            'withdrawn' => $row['withdrawn'],
        ], $rows);

        // The section the last table on this page belongs to carries on to the next page.
        $last = $labs === [] ? $carried : end($labs)['name'];

        return [$out, $last];
    }

    /**
     * The lines of a name, top first, as one name. A line that ends in a hyphen was broken inside a word
     * ("AL-" / "HADDAD"), so it joins without a space.
     *
     * @param  list<string>  $lines
     */
    protected function joinLines(array $lines): string
    {
        $name = '';

        foreach ($lines as $line) {
            $name .= ($name === '' || str_ends_with($name, '-') ? '' : ' ').trim($line);
        }

        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * The row a piece of text at height $y belongs to: one on the same line, or (for a name) the row whose lowest
     * line is just above it, when the text is a wrapped line. Names are taken top first, so a name that wraps
     * twice follows its own second line down.
     *
     * @param  list<array{y: float, last: float}>  $rows
     */
    protected function rowFor(float $y, array $rows, bool $wrapped): ?int
    {
        foreach ($rows as $i => $row) {
            if (abs($row['y'] - $y) <= self::SAME_LINE) {
                return $i;
            }
        }

        if (! $wrapped) {
            return null;
        }

        $best = null;
        foreach ($rows as $i => $row) {
            $gap = $row['last'] - $y;

            if ($gap > 0 && $gap <= self::WRAP_GAP && ($best === null || $gap < $rows[$best]['last'] - $y)) {
                $best = $i;
            }
        }

        return $best;
    }

    /**
     * The value printed to the right of a label on the same line, such as "03A" after "Lab Group".
     *
     * @param  array{x: float, y: float, text: string}  $label
     * @param  list<array{x: float, y: float, text: string}>  $onPage
     */
    protected function valueBeside(array $label, array $onPage): ?string
    {
        $best = null;

        foreach ($onPage as $item) {
            if ($item['x'] > $label['x'] && abs($item['y'] - $label['y']) <= self::SAME_LINE && $item !== $label
                && ($best === null || $item['x'] < $best['x'])) {
                $best = $item;
            }
        }

        if ($best === null) {
            return null;
        }

        // A heading with no value prints the next label instead.
        $value = strtoupper(trim($best['text']));

        return preg_match('/^[A-Z0-9]{1,20}$/', $value) === 1 ? $value : null;
    }

    /**
     * The code after "Subject Code" at the top of the first page that has it.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $items
     */
    protected function subjectCode(array $items): ?string
    {
        foreach ($items as $onPage) {
            foreach ($onPage as $item) {
                if (strcasecmp($item['text'], 'Subject Code') === 0) {
                    $value = $this->valueBeside($item, $onPage);

                    if ($value !== null) {
                        return $value;
                    }
                }
            }
        }

        return null;
    }
}
