<?php

namespace App\Exports;

use App\Support\Employees\EmployeeImporter;
use App\Support\Employees\EmployeeSheets;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The last sheet of the template: how to fill the others in, from the same definition the import uses. */
class EmployeeGuideSheet implements FromArray, WithColumnWidths, WithStrictNullComparison, WithStyles, WithTitle
{
    /** @var list<int> Row numbers of each sheet's column-table heading, for styling. */
    private array $tableHeads = [];

    /** @var list<int> Row numbers of the section titles. */
    private array $titles = [];

    /** @var list<array{int, int}> First and last row of each column table. */
    private array $tables = [];

    public function title(): string
    {
        return 'Instructions';
    }

    public function array(): array
    {
        $limits = EmployeeImporter::limits();
        $rows = [
            ['How to fill in the employee import'],
            [],
            ['1. One file imports everything. The Employees sheet has one row per employee; Family, Education and Experience have one row per person / degree / employer, tied to the employee by the Employee Code.'],
            ['2. Only the Employees sheet is needed. Delete a sheet, or leave it empty, when the old system has nothing for it. Add it in a later upload when it does.'],
            ['3. Red headings are REQUIRED to add a new employee. Indigo headings are optional: leave the cell empty when you do not have the data.'],
            ['4. Departments, designations, units, sections, grades and the like are written as the NAME people use (Human Resources, Senior Executive, Head Office). Nothing needs a code. If a name does not match a record in the system exactly, the review screen lists it in red with the closest records, and you pick the right one or retype it; you can ask the system to remember the choice for next time.'],
            ['5. Rows 2-3 of every sheet are samples (yellow). Their Employee Code starts with '.EmployeeSheets::SAMPLE_PREFIX.' so the import skips them. Delete them or type over them.'],
            ['6. An existing Employee Code updates that employee: an empty cell keeps what is saved. A new code adds an employee. Uploading the same file twice is safe.'],
            ['7. If a Family / Education / Experience sheet has rows for an employee, they replace that employee\'s saved rows of that sheet. An employee with no rows there keeps what it has.'],
            ['8. An employee is imported as a whole. If any of their rows has a problem, none of their rows are saved and the problem is listed on the review screen; the other employees are imported anyway.'],
            ['9. Dates are day-month-year, e.g. 25-01-2025. Format phone and ID columns as Text so Excel keeps leading zeros (the template already does).'],
            ['10. Limits: '.number_format($limits['max_employees']).' employees and '.number_format($limits['max_child_rows']).' rows per child sheet per file, up to '.$limits['max_mb'].' MB. Split bigger lists into several files.'],
            ['11. Nothing is saved when you upload: you first see what would be added or updated and every problem. Then you confirm.'],
        ];

        foreach (EmployeeSheets::all() as $name => $sheet) {
            $rows[] = [];
            $this->titles[] = count($rows) + 1;
            $rows[] = ["{$name} sheet: {$sheet['description']}"];
            $this->tableHeads[] = count($rows) + 1;
            $rows[] = ['Column', 'Required?', 'What to enter', 'Example'];

            $first = count($rows) + 1;
            foreach ($sheet['columns'] as $column) {
                $rows[] = [$column['heading'], $column['required'] ? 'Yes' : 'No', $this->describe($column), $column['examples'][0] === 'SAMPLE-1' ? 'E125' : $column['examples'][0]];
            }
            $this->tables[] = [$first, count($rows)];
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $column */
    private function describe(array $column): string
    {
        $parts = match ($column['type']) {
            'code' => ['Letters, numbers and - _ . / only, no spaces. The code the employee has in the old system.'],
            'employee' => [$column['key'] === 'employee_code' ? 'The Employee Code of the employee this row belongs to (it must be in the Employees sheet, or saved already).' : 'The manager\'s Employee Code or full name.'],
            'date' => ['A date, day-month-year (e.g. 25-01-2025).'],
            'enum' => ['One of: '.implode(', ', $column['values']).'.'],
            'lookup' => ["The name of the {$column['lookup']['label']}, as in {$column['lookup']['page']}. A different spelling is fixed on the review screen; its code also works. Add a missing one there first."],
            'yesno' => ['Yes or No.'],
            'int' => ['A year, e.g. 2018.'],
            'decimal' => ['A number.'],
            default => [],
        };
        if ($column['help'] !== null) {
            $parts[] = $column['help'];
        }

        return implode(' ', $parts);
    }

    public function columnWidths(): array
    {
        return ['A' => 34, 'B' => 11, 'C' => 100, 'D' => 28];
    }

    public function styles(Worksheet $sheet): array
    {
        $styles = [1 => ['font' => ['bold' => true, 'size' => 14]]];

        foreach ($this->titles as $row) {
            $styles[$row] = ['font' => ['bold' => true, 'size' => 12]];
        }
        foreach ($this->tableHeads as $row) {
            $styles[$row] = [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4F46E5']],
            ];
        }
        foreach ($this->tables as [$first, $last]) {
            $sheet->getStyle("A{$first}:D{$last}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        }

        return $styles;
    }
}
