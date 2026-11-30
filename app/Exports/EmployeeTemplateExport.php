<?php

namespace App\Exports;

use App\Support\Employees\EmployeeSheets;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The employee import workbook: the Employees, Family, Education and Experience sheets (each with two
 * highlighted sample rows) and an Instructions sheet. Only the Employees sheet is needed; delete or
 * leave empty the others when the old system has nothing for them.
 */
class EmployeeTemplateExport implements WithMultipleSheets
{
    use Exportable;

    public function sheets(): array
    {
        return [
            ...array_map(fn (string $name) => new EmployeeDataSheet($name), EmployeeSheets::names()),
            new EmployeeGuideSheet,
        ];
    }
}
