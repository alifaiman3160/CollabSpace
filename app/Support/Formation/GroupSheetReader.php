<?php

namespace App\Support\Formation;

use App\Models\Enrolment;
use App\Models\Section;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads a group list a lecturer typed up in Excel, laid out in blocks rather than as a form export:
 *
 *     GROUP 3A1:                       GROUP 3B1:
 *     RC26001  NAME ONE   phone        RC26101  NAME FIVE  phone
 *     RC26002  NAME TWO   phone        ...
 *
 * A heading cell "GROUP <label>" (the label has a digit in it), then one row per member below it in the same column:
 * the matric number, with the name in the next column. The block ends at a blank cell or the next heading. Blocks
 * can sit side by side, and on any sheet; a sheet with no heading (a list of topics, say) is skipped.
 *
 * The leader is the member whose matric cell is filled with the colour the sheet itself uses for "Group Leader" in
 * its key (a coloured cell beside those words); yellow if the sheet has no key. Every other column (phone numbers,
 * notes) is ignored.
 *
 * The result has the shape of a one-row-per-student form export, so the rest of the import (matching by matric
 * number, the review, the leader checks) is the same as for a CSV.
 */
class GroupSheetReader
{
    public const MAX_ROWS = 1000;

    public const MAX_COLUMNS = 60;

    public const HEADERS = ['Group', 'Matric number', 'Name', 'Leader'];

    /** The roles of HEADERS, for ImportBuilder: the name is shown beside the number but never matched on its own. */
    public const ROLES = [ImportBuilder::ROLE_GROUP, ImportBuilder::ROLE_MEMBER, ImportBuilder::ROLE_IGNORE, ImportBuilder::ROLE_LEADER];

    protected const HEADING = '/^\s*(?:group|kumpulan)\s*(?:no\.?\s*)?([A-Za-z0-9][A-Za-z0-9\-_.\/]{0,15})\s*:?\s*$/iu';

    protected const MATRIC = '/^[A-Za-z]{1,5}\d[A-Za-z0-9]{2,15}$/';

    protected const DEFAULT_LEADER_COLOUR = 'FFFF00';

    /**
     * @return array{headers: list<string>, rows: list<array{n: int, cells: list<string>}>, groups: list<array{name: string, matrics: list<string>}>, sheets: list<string>}
     *
     * @throws FormationException
     */
    public function read(string $path): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(false);   // the fill colours mark the leaders
            $book = $reader->load($path);
        } catch (Throwable) {
            throw new FormationException('This file could not be read as an .xlsx spreadsheet. Check that it opens in Excel and try again.');
        }

        $rows = [];
        $groups = [];
        $sheets = [];

        foreach ($book->getAllSheets() as $sheet) {
            if ($sheet->getHighestDataRow() > self::MAX_ROWS
                || Coordinate::columnIndexFromString($sheet->getHighestDataColumn()) > self::MAX_COLUMNS) {
                continue;
            }

            $found = $this->readSheet($sheet);

            if ($found === []) {
                continue;
            }

            $sheets[] = $sheet->getTitle();

            // 3A1, 3A2 … then 3B1 …, however the blocks sit on the page.
            usort($found, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

            foreach ($found as $group) {
                $groups[] = ['name' => $group['name'], 'matrics' => array_column($group['members'], 'matric')];

                foreach ($group['members'] as $m) {
                    $rows[] = ['n' => $m['row'], 'cells' => [$group['name'], $m['matric'], $m['name'], $m['leader'] ? 'yes' : '']];
                }
            }
        }

        if ($rows === []) {
            throw new FormationException('No groups were found in this spreadsheet. Each group needs a heading such as “GROUP 3A1:” with the members’ matric numbers in the rows below it.');
        }

        return ['headers' => self::HEADERS, 'rows' => $rows, 'groups' => $groups, 'sheets' => $sheets];
    }

    /**
     * Keeps the groups for one section, since groups are imported a section at a time and such a list often holds
     * every section side by side. A group none of whose students is enrolled in the section is left out, with a note
     * saying so; if no group matches the section at all, everything is kept and the review shows who is not in it.
     *
     * @param  array{headers: list<string>, rows: list<array{n: int, cells: list<string>}>, groups: list<array{name: string, matrics: list<string>}>, sheets: list<string>}  $read
     * @return array{headers: list<string>, rows: list<array{n: int, cells: list<string>}>, groups: list<array{name: string, matrics: list<string>}>, sheets: list<string>, notes: list<string>}
     */
    public function forSection(array $read, Section $section): array
    {
        $inSection = User::query()
            ->whereIn('matric_no', collect($read['groups'])->pluck('matrics')->flatten()->unique()->values())
            ->whereIn('id', Enrolment::query()->where('section_id', $section->getKey())->select('user_id'))
            ->pluck('matric_no')
            ->map(fn ($m) => mb_strtoupper((string) $m))
            ->flip();

        $keep = collect($read['groups'])
            ->filter(fn ($g) => collect($g['matrics'])->contains(fn ($m) => $inSection->has($m)))
            ->pluck('name');

        $read['notes'] = [];

        if ($keep->isNotEmpty() && $keep->count() < count($read['groups'])) {
            $left = collect($read['groups'])->pluck('name')->diff($keep)->values();
            $read['rows'] = array_values(array_filter($read['rows'], fn ($row) => $keep->contains($row['cells'][0])));
            $read['groups'] = array_values(array_filter($read['groups'], fn ($g) => $keep->contains($g['name'])));
            $read['notes'][] = 'Left out '.$left->count().' '.str('group')->plural($left->count()).' with no student in section '
                .$section->name.': '.$left->implode(', ').'. Import them from that section.';
        }

        return $read;
    }

    /** @return list<array{name: string, members: list<array{row: int, matric: string, name: string, leader: bool}>}> */
    protected function readSheet(Worksheet $sheet): array
    {
        $maxRow = $sheet->getHighestDataRow();
        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $text = fn (int $c, int $r): string => trim((string) preg_replace('/\s+/u', ' ',
            (string) $sheet->getCell([$c, $r])->getFormattedValue()));

        $leaderColour = $this->leaderColour($sheet, $maxRow, $maxCol, $text);
        $groups = [];

        for ($r = 1; $r <= $maxRow; $r++) {
            for ($c = 1; $c <= $maxCol; $c++) {
                if (! preg_match(self::HEADING, $text($c, $r), $m) || ! preg_match('/\d/', $m[1])) {
                    continue;
                }

                $members = [];

                for ($row = $r + 1; $row <= $maxRow; $row++) {
                    $matric = str_replace(' ', '', $text($c, $row));

                    if (! preg_match(self::MATRIC, $matric)) {
                        break;
                    }

                    $members[] = [
                        'row' => $row,
                        'matric' => mb_strtoupper($matric),
                        'name' => $c < $maxCol ? $text($c + 1, $row) : '',
                        'leader' => $this->fill($sheet, $c, $row) === $leaderColour,
                    ];
                }

                if ($members !== []) {
                    $groups[] = ['name' => 'Group '.mb_strtoupper($m[1]), 'members' => $members];
                }
            }
        }

        return $groups;
    }

    /** The colour beside the words "Group Leader" (or "Leader", "Ketua") in the sheet's key; yellow without one. */
    protected function leaderColour(Worksheet $sheet, int $maxRow, int $maxCol, callable $text): string
    {
        for ($r = 1; $r <= min($maxRow, 30); $r++) {
            for ($c = 1; $c <= $maxCol; $c++) {
                if (! preg_match('/^\s*(group\s+)?(leader|ketua)(\s+kumpulan)?\s*:?\s*$/iu', $text($c, $r))) {
                    continue;
                }

                foreach ([$c - 1, $c + 1, $c] as $cc) {
                    if ($cc >= 1 && ($colour = $this->fill($sheet, $cc, $r)) !== null) {
                        return $colour;
                    }
                }
            }
        }

        return self::DEFAULT_LEADER_COLOUR;
    }

    /** A solid fill other than white, as RRGGBB; null for none. */
    protected function fill(Worksheet $sheet, int $c, int $r): ?string
    {
        $fill = $sheet->getStyle([$c, $r])->getFill();

        if ($fill->getFillType() !== Fill::FILL_SOLID) {
            return null;
        }

        $rgb = mb_strtoupper($fill->getStartColor()->getRGB());

        return $rgb === 'FFFFFF' ? null : $rgb;
    }
}
