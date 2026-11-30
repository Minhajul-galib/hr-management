<?php

namespace App\Exports;

use App\Support\Employees\EmployeeSheets;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * One sheet of the employee template: a heading row (required columns in red, optional in indigo)
 * and the two sample rows, which the import skips because their Employee Code starts with SAMPLE.
 */
class EmployeeDataSheet implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    private const REQUIRED_FILL = 'B91C1C';

    private const OPTIONAL_FILL = '4F46E5';

    /** How many rows get the text format and drop-downs. */
    private const FORMATTED_ROWS = 3000;

    /** @var list<array<string, mixed>> */
    private array $columns;

    public function __construct(private readonly string $sheet)
    {
        $this->columns = EmployeeSheets::sheet($sheet)['columns'];
    }

    public function title(): string
    {
        return $this->sheet;
    }

    public function headings(): array
    {
        return array_column($this->columns, 'heading');
    }

    public function array(): array
    {
        return array_map(
            fn (int $sample) => array_map(fn (array $column) => $column['examples'][$sample] ?? '', $this->columns),
            [0, 1],
        );
    }

    public function columnWidths(): array
    {
        $widths = [];
        foreach ($this->columns as $i => $column) {
            $widths[Coordinate::stringFromColumnIndex($i + 1)] = in_array($column['key'], ['full_name', 'name', 'organization', 'institution'], true)
                ? 30
                : max(15, mb_strlen($column['heading']) + 6);
        }

        return $widths;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $last = self::FORMATTED_ROWS + 1;
                $lastColumn = Coordinate::stringFromColumnIndex(count($this->columns));

                $sheet->getRowDimension(1)->setRowHeight(24);
                $sheet->freezePane('B2');

                foreach ($this->columns as $i => $column) {
                    $letter = Coordinate::stringFromColumnIndex($i + 1);
                    $range = "{$letter}2:{$letter}{$last}";

                    // Required columns are red, optional ones indigo.
                    $sheet->getStyle("{$letter}1")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $column['required'] ? self::REQUIRED_FILL : self::OPTIONAL_FILL]],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    ]);

                    // Codes, ID numbers, phone numbers and dates stay exactly as typed: Excel must not turn
                    // "001" into 1, or 05-06-2020 into the 6th of May.
                    if (in_array($column['type'], ['code', 'lookup', 'employee', 'date'], true) || $column['text']) {
                        $sheet->getStyle($range)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                    }

                    $choices = match ($column['type']) {
                        'enum' => array_map('ucfirst', $column['values']),
                        'yesno' => ['Yes', 'No'],
                        default => null,
                    };
                    if ($choices !== null) {
                        $validation = new DataValidation;
                        $validation->setType(DataValidation::TYPE_LIST)
                            ->setAllowBlank(true)
                            ->setShowDropDown(true)
                            ->setShowErrorMessage(true)
                            ->setErrorTitle($column['heading'])
                            ->setError('Pick a value from the list.')
                            ->setFormula1('"'.implode(',', $choices).'"');
                        $sheet->setDataValidation($range, $validation);
                    }
                }

                // The two sample rows.
                $sheet->getStyle("A2:{$lastColumn}3")->applyFromArray([
                    'font' => ['italic' => true, 'color' => ['rgb' => '78350F']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF3C7']],
                ]);

                $comment = $sheet->getComment('A2');
                $comment->setWidth('280pt')->setHeight('80pt');
                $comment->getText()->createTextRun('Sample rows')->getFont()->setBold(true);
                $comment->getText()->createTextRun("\nRows 2-3 show how to fill in this sheet. Their Employee Code starts with ".EmployeeSheets::SAMPLE_PREFIX.', so the import skips them. Delete them or type over them with real rows.');
            },
        ];
    }
}
